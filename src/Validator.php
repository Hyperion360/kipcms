<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * The publish gate. One implementation, three entrances (admin save, CLI
 * validate, reindex reporting). Returns every violation at once, each with a
 * stable code, the file and frontmatter line, and a teaching hint. Reads the
 * index for references (authors, media) and slug uniqueness.
 */
final class Validator
{
    public const TYPES = ['post', 'page', 'docs'];
    public const STATUSES = ['draft', 'scheduled', 'published'];
    public const RESERVED_PAGE_SLUGS = ['blog', 'page', 'tag', 'author', 'docs', 'search', 'admin', 'sitemap.xml', 'rss.xml', 'robots.txt'];
    public const MAX_TITLE = 160;
    public const MAX_SUMMARY = 160;
    public const MAX_TAGS = 8;

    /**
     * The one URL-segment grammar, shared by the Validator (docs.section), the Saver (editable
     * file paths) and the admin (new docs section). Lowercase letters and digits, words joined
     * by a single hyphen or underscore, no leading or trailing joiner, no slash, no space. It is
     * a strict subset of what the router's path whitelist (Router::PATH) can serve as one segment.
     */
    public const SEGMENT = '[a-z0-9]+(?:[-_][a-z0-9]+)*';
    public const SEGMENT_RE = '/^' . self::SEGMENT . '$/D';

    private const SLUG = '/^[a-z0-9-]+$/D';

    public function __construct(private readonly \PDO $db)
    {
    }

    /**
     * Lenient save validation: drafts skip title, summary, author, og_image
     * and slug-uniqueness rules; scheduled and published get the full gate.
     *
     * @return list<Violation>
     */
    public function validate(Document $d, ?\DateTimeImmutable $now = null): array
    {
        $status = $d->meta['status'] ?? 'draft';
        return $this->run($d, in_array($status, ['scheduled', 'published'], true), $now ?? new \DateTimeImmutable('now'));
    }

    /**
     * The full gate, as if the document were being published right now.
     *
     * @return list<Violation>
     */
    public function forPublish(Document $d, ?\DateTimeImmutable $now = null): array
    {
        return $this->run($d, true, $now ?? new \DateTimeImmutable('now'));
    }

    /**
     * @param iterable<Document> $docs
     */
    public function validateAll(iterable $docs, ?\DateTimeImmutable $now = null, int $collect = 50, int $show = 10): ValidationReport
    {
        $report = new ValidationReport($collect, $show);
        foreach ($docs as $d) {
            $report->add($this->validate($d, $now));
        }
        return $report;
    }

    /**
     * @return list<Violation>
     */
    private function run(Document $d, bool $full, \DateTimeImmutable $now): array
    {
        $m = $d->meta;
        $out = [];
        $add = static function (string $code, string $field, string $msg, ?string $hint = null) use (&$out, $d): void {
            $out[] = new Violation($code, $field, $msg, $d->path, $d->lineOf($field), $hint);
        };

        // Rule 3: type and status enums (always).
        $type = $m['type'] ?? 'post';
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            $add('KIP_E_TYPE_INVALID', 'type', 'type must be one of post, page, docs', 'type: post');
            $type = 'post';
        }
        $status = $m['status'] ?? 'draft';
        $statusValid = is_string($status) && in_array($status, self::STATUSES, true);
        if (!$statusValid) {
            $add('KIP_E_STATUS_INVALID', 'status', 'status must be one of draft, scheduled, published', 'status: draft');
            $status = 'draft';
        }
        // Rule 1: title (skipped for drafts).
        $title = $m['title'] ?? null;
        if ($full) {
            if (!is_string($title) || trim($title) === '') {
                $add('KIP_E_TITLE_REQUIRED', 'title', 'title is required to publish', 'title: "A Clear Title"');
            } elseif (mb_strlen($title) > self::MAX_TITLE) {
                $add('KIP_E_TITLE_LENGTH', 'title', 'title is ' . mb_strlen($title) . ' characters, the limit is ' . self::MAX_TITLE, 'shorten the title to at most ' . self::MAX_TITLE . ' characters');
            }
        } elseif ($title !== null && !is_string($title)) {
            $add('KIP_E_FIELD_TYPE', 'title', 'title must be a string', 'title: "Text"');
        }

        // Rule 2: slug.
        $slugRaw = $m['slug'] ?? null;
        $slug = $d->slug();
        if ($slugRaw !== null && !is_string($slugRaw)) {
            $add('KIP_E_FIELD_TYPE', 'slug', 'slug must be a string', 'slug: my-slug');
            $slug = '';
        } elseif (is_string($slugRaw) && $slugRaw !== '' && preg_match(self::SLUG, $slugRaw) !== 1) {
            $fix = Document::slugify($slugRaw);
            $add('KIP_E_SLUG_FORMAT', 'slug', "slug '$slugRaw' may only contain a-z, 0-9 and hyphens", $fix !== '' ? "slug: $fix" : null);
        } elseif ($full && $slug === '') {
            $add('KIP_E_SLUG_REQUIRED', 'slug', 'slug is missing and cannot be derived from the title', 'slug: my-post-slug');
        } elseif (($slugRaw === null || $slugRaw === '') && $slug !== '' && preg_match(self::SLUG, $slug) !== 1) {
            $add('KIP_E_SLUG_FORMAT', 'slug', 'derived slug is invalid', 'set an explicit slug: a-z, 0-9 and hyphens');
        }

        // Rule 4: published_at.
        $pub = $m['published_at'] ?? null;
        $needsDate = $full; // forPublish on a draft means "as if publishing"
        if ($pub === null || $pub === '') {
            if ($needsDate) {
                $add('KIP_E_PUBLISHED_AT_REQUIRED', 'published_at', 'published_at is required when status is scheduled or published', 'published_at: ' . $now->format('Y-m-d\TH:i:sP'));
            }
        } elseif (!is_string($pub) || ($when = Iso8601::parse($pub)) === null) {
            $add('KIP_E_PUBLISHED_AT_FORMAT', 'published_at', 'published_at is not ISO 8601', 'published_at: ' . $now->format('Y-m-d\TH:i:sP'));
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?$/D', $pub) === 1) {
            // A bare date is UTC midnight and unambiguous enough. A clock time with no offset
            // would be read as UTC, which is rarely what the author in another timezone meant.
            $add('KIP_E_PUBLISHED_AT_TIMEZONE', 'published_at', 'published_at has a time but no timezone offset, so it would be read as UTC', "add the offset: {$pub}Z for UTC, or for example {$pub}-05:00 for a site five hours behind UTC");
        } elseif ($status === 'scheduled' && $when <= $now) {
            $add('KIP_E_PUBLISHED_AT_PAST', 'published_at', 'a scheduled post needs a future published_at', 'pick a time after ' . $now->format('Y-m-d\TH:i:sP') . ' or set status: published');
        }

        // Rule 5: summary (skipped for drafts).
        $summary = $m['summary'] ?? null;
        if ($full) {
            if (!is_string($summary) || trim($summary) === '') {
                $add('KIP_E_SUMMARY_REQUIRED', 'summary', 'summary is required to publish (it becomes the meta description)', 'summary: "One sentence, up to 160 characters."');
            } elseif (mb_strlen($summary) > self::MAX_SUMMARY) {
                $add('KIP_E_SUMMARY_LENGTH', 'summary', 'summary is ' . mb_strlen($summary) . ' characters, the limit is ' . self::MAX_SUMMARY, 'cut ' . (mb_strlen($summary) - self::MAX_SUMMARY) . ' characters; start from: "' . mb_substr($summary, 0, self::MAX_SUMMARY - 3) . '..."');
            }
        } elseif ($summary !== null && !is_string($summary)) {
            $add('KIP_E_FIELD_TYPE', 'summary', 'summary must be a string', 'summary: "Text"');
        }

        // Rule 6: author resolves through the authors index (skipped for drafts).
        if ($full) {
            $author = $m['author'] ?? null;
            if (!is_string($author) || $author === '') {
                $add('KIP_E_AUTHOR_REQUIRED', 'author', 'author is required to publish', $this->authorHint());
            } else {
                $st = $this->db->prepare('SELECT name FROM authors WHERE id = ?');
                $st->execute([$author]);
                $name = $st->fetchColumn();
                if (!is_string($name) || trim($name) === '') {
                    $add('KIP_E_AUTHOR_UNKNOWN', 'author', $name === false ? "author '$author' has no file content/authors/$author.md in the index" : "author '$author' has an empty name", $this->authorHint());
                }
            }
        }

        // Rule 7: tags.
        if (array_key_exists('tags', $m) && $m['tags'] !== null) {
            $tags = $m['tags'];
            if (!is_array($tags) || !array_is_list($tags)) {
                $add('KIP_E_FIELD_TYPE', 'tags', 'tags must be a list', 'tags: [one, two]');
            } else {
                foreach ($tags as $t) {
                    if (!is_string($t) || preg_match(self::SLUG, $t) !== 1) {
                        $label = is_scalar($t) ? (string) $t : gettype($t);
                        $fix = is_string($t) ? Document::slugify($t) : '';
                        $add('KIP_E_TAG_FORMAT', 'tags', "tag '$label' may only contain a-z, 0-9 and hyphens", $fix !== '' ? "use '$fix'" : null);
                    }
                }
                $strings = array_values(array_filter($tags, 'is_string'));
                if (count(array_unique($strings)) !== count($strings)) {
                    $add('KIP_E_TAG_DUPLICATE', 'tags', 'tags contain duplicates', 'tags: [' . implode(', ', array_unique($strings)) . ']');
                }
                if (count($tags) > self::MAX_TAGS) {
                    $add('KIP_E_TAGS_MAX', 'tags', 'at most ' . self::MAX_TAGS . ' tags are allowed, found ' . count($tags), 'keep the ' . self::MAX_TAGS . ' most important tags');
                }
            }
        }

        // Rule 8: og_image exists in media_index (skipped for drafts).
        $og = $m['og_image'] ?? null;
        if ($og !== null && $og !== '') {
            if (!is_string($og)) {
                $add('KIP_E_FIELD_TYPE', 'og_image', 'og_image must be a string path', 'og_image: media/2026/10/banner.jpg');
            } elseif ($full) {
                $st = $this->db->prepare('SELECT 1 FROM media_index WHERE path = ?');
                $st->execute([$og]);
                if ($st->fetchColumn() === false) {
                    $add('KIP_E_OG_IMAGE_MISSING', 'og_image', "og_image '$og' is not in the media index", 'upload the image first, then reference its media/ path');
                }
            }
        }

        // Rule 9: docs section and order.
        if ($type === 'docs') {
            $docs = $m['docs'] ?? null;
            if (!is_array($docs) || !isset($docs['section']) || !is_string($docs['section']) || $docs['section'] === '') {
                $add('KIP_E_DOCS_SECTION_REQUIRED', is_array($docs) ? 'docs.section' : 'docs', 'docs pages need docs.section', "docs:\n  section: guide\n  order: 1");
            } elseif (preg_match(self::SEGMENT_RE, $docs['section']) !== 1) {
                $fix = trim(Document::slugify($docs['section']), '-');
                $add('KIP_E_DOCS_SECTION_FORMAT', 'docs.section', "docs.section '{$docs['section']}' cannot be served as one URL segment: use lowercase a-z, 0-9, hyphens and underscores, no spaces or slashes", $fix !== '' ? "section: $fix" : null);
            }
            if (!is_array($docs) || !isset($docs['order']) || !is_int($docs['order'])) {
                $add('KIP_E_DOCS_ORDER_REQUIRED', is_array($docs) ? 'docs.order' : 'docs', 'docs pages need an integer docs.order', "docs:\n  section: guide\n  order: 1");
            }
        }

        // Rule 10: slug unique within type among non-drafts; reserved page prefixes (skipped for drafts).
        if ($full && $slug !== '') {
            if ($type === 'page' && preg_match(self::SLUG, $slug) === 1 && in_array($slug, self::RESERVED_PAGE_SLUGS, true)) {
                $add('KIP_E_SLUG_RESERVED', 'slug', "'$slug' is a reserved route prefix and cannot be a page slug", "slug: $slug-page");
            }
            $st = $this->db->prepare("SELECT path FROM content_index WHERE type = ? AND slug = ? AND status != 'draft' AND path != ? LIMIT 1");
            $st->execute([$type, $slug, $d->path]);
            $other = $st->fetchColumn();
            if (is_string($other)) {
                $add('KIP_E_SLUG_COLLISION', 'slug', "slug '$slug' is already used by $other (same type)", "slug: $slug-2");
            }
        }

        // Rule 11: canonical and noindex.
        $canonical = $m['canonical'] ?? null;
        if ($canonical !== null && $canonical !== '') {
            $parts = is_string($canonical) ? parse_url($canonical) : false;
            if (!is_string($canonical) || $parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === '' || preg_match('/\s/', $canonical) === 1) {
                $add('KIP_E_CANONICAL_URL', 'canonical', 'canonical must be an absolute http(s) URL', 'canonical: "https://example.com/blog/my-post"');
            }
        }
        if (array_key_exists('noindex', $m) && $m['noindex'] !== null && !is_bool($m['noindex'])) {
            $add('KIP_E_NOINDEX_TYPE', 'noindex', 'noindex must be true or false (unquoted)', 'noindex: true');
        }

        return $out;
    }

    private function authorHint(): string
    {
        $ids = $this->db->query('SELECT id FROM authors ORDER BY id LIMIT 5')->fetchAll(\PDO::FETCH_COLUMN);
        return $ids === []
            ? 'no authors exist yet: create content/authors/<id>.md with a name, then set author: <id>'
            : 'available authors: ' . implode(', ', array_map('strval', $ids));
    }
}
