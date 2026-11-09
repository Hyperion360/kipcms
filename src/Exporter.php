<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\App;
use Kip\Cms\Export\BuildException;
use Kip\Cms\Export\BuildReport;
use Kip\Cms\Export\Delivery;
use Kip\Cms\Export\Destination;
use Kip\Cms\Export\Fallbacks;
use Kip\Cms\Export\File;
use Kip\Cms\Export\Page;
use Kip\Cms\Export\Workers;
use Kip\Cms\Site\Urls;
use Kip\Http\Request;
use Kip\Session;

/**
 * Static export. Three phases, never interleaved: enumerate (decide every route and its file,
 * and refuse duplicates before anything renders), render (run each route through the same kernel
 * the dynamic site uses and capture the bytes), publish (hand the files to a destination, which
 * skips what it already holds). targetPath() is the only place a route becomes a file path.
 *
 * The parity contract: each exported HTML file is byte-identical to what the dynamic route
 * answers for the same content state. The one deliberate difference is the origin option, which
 * points the form actions that need PHP at the PHP origin. Pagination needs no rewriting: the
 * views emit /page/N paths, and those are the directories the files live in.
 */
final class Exporter
{
    public const FORMAT_HTML = 'html';
    public const FORMAT_FILE = 'file';
    public const FORMAT_STATUS = 'status';

    /** Files the exporter generates itself rather than rendering through the kernel. */
    private const GENERATED = ['search-index.json', '_redirects', '_headers'];
    private const TEXT_LIMIT = 1000;

    /** @var \Closure(string, array<string, string>): array{status: int, body: string} */
    private readonly \Closure $render;
    private readonly string $origin;
    private readonly Urls $urls;
    /** @var list<string> */
    private array $warnings = [];
    private ?Workers $workers = null;

    /**
     * @param \Closure(string, array<string, string>): array{status: int, body: string} $render one GET through the kernel
     * @param string $origin the PHP origin (https://origin.example.com) that members and search forms post to; '' leaves them relative
     * @param string $assetsDir a public directory whose files ship beside the pages; '' ships none
     * @param bool $aliasPages write a meta-refresh page for each redirect, for hosts that ignore _redirects
     * @param bool $clientSearch add the opt-in search script to the static search page
     * @param string $membersAction the path the members form posts to on the origin (the cross-site route when the owner enabled it); '' means the members route of $urls
     * @param Urls|null $urls where the site's surfaces are mounted; null means the defaults
     */
    public function __construct(
        private readonly \PDO $db,
        private readonly Redirects $redirects,
        \Closure $render,
        string $origin = '',
        private readonly string $assetsDir = '',
        private readonly bool $aliasPages = false,
        private readonly bool $clientSearch = false,
        private readonly string $membersAction = '',
        ?Urls $urls = null,
    ) {
        $this->urls = $urls ?? new Urls();
        $this->render = $render;
        $origin = rtrim($origin, '/');
        if ($origin !== '' && preg_match('#^https?://[^/\s]+$#D', $origin) !== 1) {
            throw new BuildException("KIP_E_BUILD_ORIGIN: the origin '$origin' must be a scheme and host with no path, such as https://origin.example.com.");
        }
        $this->origin = $origin;
    }

    /** An exporter wired to a booted app: its index, its redirects and its kernel. */
    public static function fromApp(App $app, string $origin = '', string $assetsDir = '', bool $aliasPages = false, bool $clientSearch = false): self
    {
        $urls = $app->container->make(Urls::class);
        $cross = $app->config('members_cross_site', false) === true;
        return new self(
            $app->container->make(\PDO::class),
            $app->container->make(Redirects::class),
            self::kernelRenderer($app),
            $origin,
            $assetsDir,
            $aliasPages,
            $clientSearch,
            $cross ? $urls->membersFromStatic() ?? '' : '',
            $urls,
        );
    }

    /** The renderer for a booted app: one GET in-process, no HTTP loop. */
    public static function kernelRenderer(App $app): \Closure
    {
        return static function (string $path, array $query) use ($app): array {
            $store = [];
            $r = $app->handle(new Request('GET', $path, $query, [], [], '127.0.0.1'), new Session($store));
            $app->runDeferred();
            return ['status' => $r->status, 'body' => $r->body];
        };
    }

    /**
     * The file a page lands in, relative to the output root. Pure.
     * html: pretty URLs as a directory index (listing page N is the path /.../page/N, so it needs no special case).
     * file: the path itself (sitemap.xml). status: a flat NAME.html (404.html), never a directory.
     */
    public static function targetPath(Page $page): string
    {
        $segments = $page->urlPath === '/' ? [] : explode('/', substr($page->urlPath, 1));
        foreach ($segments as $s) {
            if ($s === '' || $s === '.' || $s === '..' || preg_match('#[\\\\\x00-\x1f]#', $s) === 1) {
                throw new BuildException("KIP_E_BUILD_PATH: '{$page->urlPath}' is not a path that can be written as a file.");
            }
        }
        return match ($page->format) {
            self::FORMAT_HTML => implode('/', [...$segments, 'index.html']),
            self::FORMAT_FILE => implode('/', $segments),
            self::FORMAT_STATUS => implode('/', $segments) . '.html',
            default => throw new BuildException("KIP_E_BUILD_FORMAT: unknown output format '{$page->format}'."),
        };
    }

    /**
     * Phase one: every route to render, in a fixed order. Duplicate targets are an error.
     *
     * @return list<Page>
     * @throws BuildException when two routes would write the same file
     */
    public function enumerate(): array
    {
        $pages = [];
        $listing = function (string $path, int $count) use (&$pages): void {
            $last = max(1, (int) ceil($count / Query::PER_PAGE));
            for ($n = 1; $n <= $last; $n++) {
                $pages[] = new Page(Pagination::url($path, $n), self::FORMAT_HTML);
            }
        };
        $u = $this->urls;
        $posts = (int) $this->scalar("SELECT COUNT(*) FROM content_index WHERE type = 'post' AND status = 'published'");
        if ($u->home() !== null) {
            $listing($u->home(), $posts);
        }
        if ($u->blog() !== null && $u->blog() !== $u->home()) {
            $listing($u->blog(), $posts);
        }
        foreach ($this->rows("SELECT slug FROM content_index WHERE type = 'post' AND status = 'published' ORDER BY slug") as $r) {
            $path = $u->post((string) $r['slug']);
            if ($path !== null) {
                $pages[] = new Page($path, self::FORMAT_HTML);
            }
        }
        foreach ($this->rows("SELECT slug FROM content_index WHERE type = 'page' AND status = 'published' ORDER BY slug") as $r) {
            $path = $u->page((string) $r['slug']);
            if ($path !== null) {
                $pages[] = new Page($path, self::FORMAT_HTML);
            }
        }
        if ($u->docs() !== null) {
            $pages[] = new Page($u->docs(), self::FORMAT_HTML);
            foreach ($this->rows("SELECT docs_section, slug FROM content_index WHERE type = 'docs' AND status = 'published' ORDER BY docs_section, slug") as $r) {
                $pages[] = new Page((string) $u->doc((string) $r['docs_section'], (string) $r['slug']), self::FORMAT_HTML);
            }
            $pages[] = new Page((string) $u->docsSearch(), self::FORMAT_HTML);
        }
        if ($u->search() !== null) {
            $pages[] = new Page($u->search(), self::FORMAT_HTML);
        }
        if ($u->tag('x') !== null) {
            $tags = $this->rows("SELECT t.tag, COUNT(*) AS n FROM content_tags t CROSS JOIN content_index ci ON ci.path = t.path
                                  WHERE ci.type = 'post' AND ci.status = 'published' GROUP BY t.tag ORDER BY t.tag");
            foreach ($tags as $r) {
                $listing((string) $u->tag((string) $r['tag']), (int) $r['n']);
            }
        }
        // An author with no published post has nothing to list, so no page is exported for them.
        if ($u->author('x') !== null) {
            $authors = $this->rows("SELECT a.id, COUNT(*) AS n FROM authors a JOIN content_index c ON c.author = a.id
                                     WHERE c.type = 'post' AND c.status = 'published' GROUP BY a.id ORDER BY a.id");
            foreach ($authors as $r) {
                $listing((string) $u->author((string) $r['id']), (int) $r['n']);
            }
        }
        foreach ([$u->sitemap(), $u->feed(), $u->robots(), $u->stylesheet()] as $fixed) {
            if ($fixed !== null) {
                $pages[] = new Page($fixed, self::FORMAT_FILE);
            }
        }
        $pages[] = new Page('/404', self::FORMAT_STATUS, [], 404, $this->missingPath());
        $this->assertNoDuplicates($pages);
        return $pages;
    }

    /**
     * Fails when two routes, or a route and a generated file, share a target. Runs before any render.
     *
     * @param list<Page> $pages
     */
    public function assertNoDuplicates(array $pages): void
    {
        $seen = array_fill_keys(self::GENERATED, 'generated file');
        $clashes = [];
        foreach ($pages as $p) {
            $t = self::targetPath($p);
            $label = $p->urlPath;
            if (isset($seen[$t])) {
                $clashes[] = "$t ({$seen[$t]} and $label)";
            } else {
                $seen[$t] = $label;
            }
        }
        if ($clashes !== []) {
            throw new BuildException("KIP_E_BUILD_DUPLICATE: two routes would write the same file, so nothing was rendered. Rename or remove one: " . implode('; ', $clashes) . '.');
        }
    }

    /**
     * Phase two: render every page and build the generated files. Nothing is written yet.
     *
     * Anything skipped or shadowed is kept for the report.
     *
     * @param list<Page> $pages
     * @return list<File> sorted by target
     * @throws BuildException when a route fails with anything but "not found"
     */
    public function render(array $pages): array
    {
        $this->warnings = [];
        $files = [];
        $parts = $this->workers === null
            ? [$this->renderShard($pages, 0, 1)]
            : $this->workers->run();
        $rendered = [];
        $warned = [];
        $digest = self::digest($pages);
        foreach ($parts as $part) {
            if ($part['digest'] !== $digest) {
                throw new BuildException('KIP_E_BUILD_WORKERS: a worker saw different content than this build did (the site changed while it was building). Run the build again.');
            }
            $rendered += $part['files'];
            $warned += $part['warnings'];
        }
        ksort($warned);
        array_push($this->warnings, ...array_values($warned));
        foreach ($pages as $i => $p) {
            if (isset($rendered[$i])) {
                $files[$rendered[$i]->target] = $rendered[$i];
            }
        }
        foreach ($this->generated() as $f) {
            $files[$f->target] = $f;
        }
        foreach ($this->aliasFiles($files) as $f) {
            $files[$f->target] = $f;
        }
        foreach ($this->assets() as $f) {
            if (isset($files[$f->target]) && $f->target !== '_redirects' && $f->target !== '_headers') {
                $this->warnings[] = "{$f->target} exists as a static asset and as a generated route; the asset wins.";
            }
            $files[$f->target] = $f;
        }
        ksort($files, SORT_STRING);
        return array_values($files);
    }

    /**
     * Renders the pages whose position in the list is $shard modulo $of, in the same process and
     * through the same kernel a single-process build uses. A page the router does not serve comes
     * back as a warning instead of a file. Keys are positions in $pages, so shards merge back into
     * the order a single process would have produced. Striping (not chunking) keeps deep listing
     * pages, which cost the most, spread evenly across shards.
     *
     * @param list<Page> $pages
     * @return array{files: array<int, File>, warnings: array<int, string>, digest: string} digest fingerprints the page list this shard saw
     * @throws BuildException when a route fails with anything but "not found"
     */
    public function renderShard(array $pages, int $shard, int $of): array
    {
        $files = [];
        $warnings = [];
        foreach ($pages as $i => $p) {
            if ($i % $of !== $shard) {
                continue;
            }
            $r = ($this->render)($p->request(), $p->query);
            if ($r['status'] !== $p->expect) {
                if ($r['status'] === 404 && $p->expect === 200) {
                    $warnings[$i] = $p->urlPath . ' answers 404 in the dynamic site too (the router does not serve it, or base_url is unset for a sitemap or feed), so it is not exported.';
                    continue;
                }
                throw new BuildException(sprintf('KIP_E_BUILD_RENDER: %s answered %d, expected %d.', $p->urlPath, $r['status'], $p->expect));
            }
            $t = self::targetPath($p);
            $body = $p->format === self::FORMAT_HTML ? $this->pointFormsAtOrigin($r['body']) : $r['body'];
            if ($this->clientSearch && $p->urlPath === $this->urls->search()) {
                $body = $this->withSearchBlock($body);
            }
            $files[$i] = new File($t, Delivery::contentType($t), Delivery::cacheControl($t), $body);
        }
        return ['files' => $files, 'warnings' => $warnings, 'digest' => self::digest($pages)];
    }

    /** @param list<Page> $pages */
    private static function digest(array $pages): string
    {
        return md5(implode("\n", array_map(static fn(Page $p): string => $p->format . ' ' . $p->urlPath, $pages)));
    }

    /** Render pages in worker processes instead of this one. Output is byte-identical; only the time changes. */
    public function useWorkers(Workers $workers): void
    {
        $this->workers = $workers;
    }

    /**
     * Phase three: send every file to the destination.
     *
     * @param list<File> $files
     */
    public function publish(array $files, Destination $to): BuildReport
    {
        $written = [];
        $skipped = 0;
        foreach ($files as $f) {
            if ($to->put($f)) {
                $written[] = $f->target;
            } else {
                $skipped++;
            }
        }
        return new BuildReport($written, $skipped, $this->warnings);
    }

    /**
     * Enumerate, render, publish. With $prune the destination then drops every file this build
     * does not produce; with $dryRun nothing is written or deleted and the report lists what a
     * prune would remove.
     */
    public function build(Destination $to, bool $prune = false, bool $dryRun = false): BuildReport
    {
        if ($prune || $dryRun) {
            $to->assertPrunable(); // before rendering or writing: a refused prune changes nothing
        }
        $files = $this->render($this->enumerate());
        $keep = array_map(static fn(File $f): string => $f->target, $files);
        if ($dryRun) {
            return new BuildReport([], 0, $this->warnings, $to->prune($keep, true), true, $to->kept());
        }
        $report = $this->publish($files, $to);
        $to->markBuilt();
        if (!$prune) {
            return $report;
        }
        return new BuildReport($report->written, $report->skipped, $report->warnings, $to->prune($keep, false), false, $to->kept());
    }

    /** The _redirects text: one "from to status" line per stored redirect, minus rows a live page shadows. */
    public function redirectsFile(): string
    {
        $lines = [];
        foreach ($this->redirects->all() as $r) {
            if ($this->redirects->shadowedByLivePage($r['from_path'])) {
                $this->warnings[] = "Redirect {$r['from_path']} is shadowed by a live page, so it is left out of _redirects.";
                continue;
            }
            if (strpbrk($r['from_path'], '*:') !== false) {
                $this->warnings[] = "Redirect {$r['from_path']} contains '*' or ':', which _redirects reads as a wildcard or placeholder, so it is left out of _redirects.";
                continue;
            }
            $lines[] = $r['from_path'] . ' ' . $r['to_path'] . ' ' . $r['status'];
        }
        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    /** The _headers text: nosniff everywhere, and immutable caching for each fingerprinted asset. */
    public function headersFile(): string
    {
        $out = "/*\n  X-Content-Type-Options: nosniff\n";
        foreach ($this->assets() as $f) {
            if (Delivery::isHashed($f->target)) {
                $out .= '/' . $f->target . "\n  Cache-Control: " . Delivery::IMMUTABLE . "\n";
            }
        }
        return $out;
    }

    /** @return list<File> */
    private function generated(): array
    {
        $index = json_encode(['v' => 1, 'docs' => $this->searchDocs()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $out = [
            new File('search-index.json', Delivery::contentType('search-index.json'), Delivery::cacheControl('search-index.json'), $index . "\n"),
            new File('_redirects', Delivery::contentType('_redirects'), Delivery::SHORT, $this->redirectsFile()),
            new File('_headers', Delivery::contentType('_headers'), Delivery::SHORT, $this->headersFile()),
        ];
        return $out;
    }

    private function withSearchBlock(string $html): string
    {
        $at = strpos($html, '</form>');
        return $at === false ? $html : substr_replace($html, "</form>\n" . rtrim(Fallbacks::searchBlock(), "\n"), $at, strlen('</form>'));
    }

    /**
     * The opt-in extras as files: one meta-refresh page per redirect, and the search script with its note.
     * A path a live page or asset already owns is skipped, as are paths that are not safe to write.
     *
     * @param array<string, File> $taken files already planned, keyed by target
     * @return list<File>
     */
    private function aliasFiles(array $taken): array
    {
        $out = [];
        if ($this->clientSearch) {
            foreach ([Fallbacks::SEARCH_SCRIPT => Fallbacks::searchScript(), Fallbacks::SEARCH_NOTE => Fallbacks::noteHtml()] as $t => $body) {
                if (isset($taken[$t])) {
                    $this->warnings[] = "$t is taken by another file, so the client-side search extra is incomplete.";
                    continue;
                }
                $out[] = new File($t, Delivery::contentType($t), Delivery::cacheControl($t), $body);
                $taken[$t] = $out[array_key_last($out)];
            }
        }
        if (!$this->aliasPages) {
            return $out;
        }
        foreach ($this->redirects->all() as $r) {
            $from = $r['from_path'];
            $t = Fallbacks::aliasTarget($from);
            if ($t === null) {
                $this->warnings[] = "Redirect $from cannot be written as an alias page (its path is not a plain file path).";
            } elseif (self::clashes($t, $taken) || $this->redirects->shadowedByLivePage($from)) {
                $this->warnings[] = "Redirect $from has no alias page: a live page or file already uses that path.";
            } else {
                $out[] = $taken[$t] = new File($t, Delivery::contentType($t), Delivery::SHORT, Fallbacks::aliasHtml($r['to_path']));
            }
        }
        return $out;
    }

    /**
     * True when writing $target would replace a planned file, sit inside one (a file where a directory is
     * needed), or turn one into a directory.
     *
     * @param array<string, File> $taken
     */
    private static function clashes(string $target, array $taken): bool
    {
        if (isset($taken[$target])) {
            return true;
        }
        $parts = explode('/', $target);
        array_pop($parts);
        $dir = '';
        foreach ($parts as $p) {
            $dir .= ($dir === '' ? '' : '/') . $p;
            if (isset($taken[$dir])) {
                return true;
            }
        }
        foreach (array_keys($taken) as $k) {
            if (str_starts_with((string) $k, $target . '/')) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array{u: string, t: string, s: string, k: string, x: string}> */
    private function searchDocs(): array
    {
        $rows = $this->rows("SELECT ci.type, ci.slug, ci.docs_section, ci.title, ci.summary, h.html
                               FROM content_index ci JOIN content_html h ON h.path = ci.path
                              WHERE ci.type IN ('post', 'page', 'docs') AND ci.status = 'published' AND ci.noindex = 0
                              ORDER BY ci.type, ci.docs_section, ci.slug");
        $docs = [];
        foreach ($rows as $r) {
            // The index is disposable data: a URL that is not a plain site path never reaches the search file.
            $url = Redirects::normalize(Redirects::urlFor((string) $r['type'], (string) $r['slug'], (string) $r['docs_section'], $this->urls));
            if ($url === null) {
                continue;
            }
            $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $r['html']), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $docs[] = [
                'u' => $url,
                't' => (string) $r['title'],
                's' => (string) $r['summary'],
                'k' => (string) $r['type'],
                'x' => mb_substr($text, 0, self::TEXT_LIMIT),
            ];
        }
        return $docs;
    }

    /** @return list<File> */
    private function assets(): array
    {
        if ($this->assetsDir === '' || !is_dir($this->assetsDir)) {
            return [];
        }
        $root = rtrim((string) realpath($this->assetsDir), '/');
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $info) {
            if (!$info instanceof \SplFileInfo || !$info->isFile()) {
                continue;
            }
            $rel = substr($info->getPathname(), strlen($root) + 1);
            $parts = explode('/', $rel);
            $hidden = array_filter($parts, static fn(string $p): bool => str_starts_with($p, '.')) !== [];
            if ($hidden || strtolower($info->getExtension()) === 'php') {
                continue;
            }
            $files[$rel] = new File($rel, Delivery::contentType($rel), Delivery::cacheControl($rel), null, $info->getPathname());
        }
        ksort($files, SORT_STRING);
        return array_values($files);
    }

    private function pointFormsAtOrigin(string $html): string
    {
        if ($this->origin === '') {
            return $html;
        }
        $pairs = [];
        $members = $this->urls->members();
        $search = $this->urls->search();
        $membersTo = $this->membersAction !== '' ? $this->membersAction : $members;
        if ($members !== null && $membersTo !== null) {
            $pairs['action="' . $members . '"'] = 'action="' . $this->origin . $membersTo . '"';
        }
        // The static search page answers ?q= itself under client search, so its form stays on this host.
        if ($search !== null && !$this->clientSearch) {
            $pairs['action="' . $search . '"'] = 'action="' . $this->origin . $search . '"';
        }
        if ($this->urls->docsSearch() !== null) {
            $pairs['action="' . $this->urls->docsSearch() . '"'] = 'action="' . $this->origin . $this->urls->docsSearch() . '"';
        }
        return strtr($html, $pairs);
    }

    /** A path no page, redirect or route owns, so the kernel answers with its 404 page. */
    private function missingPath(): string
    {
        for ($i = 0; ; $i++) {
            $path = '/page-not-found' . ($i === 0 ? '' : "-$i");
            $slug = substr($path, 1);
            $taken = (int) $this->scalar('SELECT COUNT(*) FROM content_index WHERE slug = ' . $this->db->quote($slug)) > 0
                || $this->redirects->lookup($path) !== null;
            if (!$taken) {
                return $path;
            }
        }
    }

    private function scalar(string $sql): mixed
    {
        $st = $this->db->query($sql);
        return $st === false ? null : $st->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $st = $this->db->query($sql);
        /** @var list<array<string, mixed>> */
        return $st === false ? [] : $st->fetchAll(\PDO::FETCH_ASSOC);
    }
}
