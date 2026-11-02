<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

use Kip\Cms\Document;
use Kip\Cms\FrontmatterException;
use Kip\Cms\Iso8601;
use Kip\Cms\Revisions;
use Kip\Cms\Site\Urls;
use Kip\Cms\ValidationReport;
use Kip\Cms\Validator;
use Kip\Database;
use Kip\Http\Request;
use Kip\Http\Response;

/**
 * The editor screens and actions shared by posts, pages and docs. Controllers pick the file
 * (an EditTarget) and hand over; every write goes through the Saver, so locking, revisions,
 * indexing and cache purging behave the same for all three kinds.
 */
final class EditFlow
{
    private const NOTICES = [
        'saved' => 'Saved.',
        'published' => 'Published. It is live.',
        'created' => 'Draft created.',
        'restored' => 'Restored. The earlier text is now the current version.',
        'scheduled' => 'Scheduled. It goes live at the time below.',
        'unpublished' => 'Unpublished. It is a draft again and no longer public.',
    ];

    public function __construct(
        private readonly Gate $gate,
        private readonly Screen $screen,
        private readonly Request $request,
        private readonly Database $db,
        private readonly Saver $saver,
        private readonly Validator $validator,
        private readonly Revisions $revisions,
        private readonly Urls $urls,
    ) {
    }

    public function edit(EditTarget $t): Response
    {
        if ($deny = $this->gate->guard()) {
            return $deny;
        }
        $doc = $this->saver->load($t->rel);
        if ($doc === null) {
            return new Response('Page not found', 404);
        }
        return $this->editor($t, $doc, $doc, null);
    }

    /** $intent is save, publish or schedule; $overwrite saves over a newer file after review. */
    public function persist(EditTarget $t, string $intent, bool $overwrite = false): Response
    {
        if ($deny = $this->gate->guard('POST')) {
            return $deny;
        }
        $current = $this->saver->load($t->rel);
        if ($current === null) {
            return new Response('Page not found', 404);
        }
        $now = $this->saver->now();
        $status = match ($intent) {
            'publish' => 'published',
            'schedule' => 'scheduled',
            default => (string) ($current->meta['status'] ?? 'draft'),
        };
        $candidate = PostForm::apply($current, $this->fields(), $status);
        $when = null;
        if ($intent === 'publish') {
            $candidate = $candidate->withMeta($this->withPublishedAt($candidate->meta));
        } elseif ($intent === 'schedule') {
            $when = $this->parseDue($this->request->postStr('scheduled_for'));
            $meta = $candidate->meta;
            if ($when !== null) {
                $meta['published_at'] = $when->format('Y-m-d\TH:i:sP');
            }
            $candidate = $candidate->withMeta($meta);
        }

        $violations = $intent === 'save' ? $this->validator->validate($candidate, $now) : $this->validator->forPublish($candidate, $now);
        if ($intent === 'save' && $this->isDueButUnflipped($current, $candidate)) {
            // The scheduler has not run yet. Editing the text must not demand a new date.
            $violations = array_values(array_filter($violations, static fn(\Kip\Cms\Violation $v): bool => $v->code !== 'KIP_E_PUBLISHED_AT_PAST'));
        }
        if ($intent === 'schedule' && $when === null) {
            $violations[] = new \Kip\Cms\Violation('KIP_E_PUBLISHED_AT_FORMAT', 'published_at', 'pick a date and time to schedule it, for example 2030-01-31 09:00', $candidate->path, null, 'published_at: ' . $now->format('Y-m-d\TH:i:sP'));
        }
        if ($violations !== []) {
            $report = (new ValidationReport())->add($violations);
            return $this->editor($t, $candidate, $current, $report, 422, $this->request->postStr('original_title'));
        }

        $expected = $this->request->postStr('file_hash');
        $reason = $overwrite ? 'overwrite' : ($intent === 'publish' ? 'publish' : 'save');
        try {
            $this->saver->write($t->rel, $candidate, $this->gate->email(), $reason, $expected !== '' ? $expected : $current->hash());
        } catch (ConflictException $c) {
            return $this->conflict($t, $candidate, $c, $intent);
        }
        $done = ['publish' => 'published', 'schedule' => 'scheduled'][$intent] ?? 'saved';
        return $this->gate->changed(Response::redirect($t->url('edit') . "?done=$done"));
    }

    /** The file already says scheduled and the save leaves published_at as it was. */
    private function isDueButUnflipped(Document $current, Document $candidate): bool
    {
        return ($current->meta['status'] ?? null) === 'scheduled'
            && ($candidate->meta['status'] ?? null) === 'scheduled'
            && ($current->meta['published_at'] ?? null) === ($candidate->meta['published_at'] ?? null);
    }

    /** Back to a draft: no longer public, whatever it was. The date is kept for a later republish. */
    public function unpublish(EditTarget $t): Response
    {
        if ($deny = $this->gate->guard('POST')) {
            return $deny;
        }
        $current = $this->saver->load($t->rel);
        if ($current === null) {
            return new Response('Page not found', 404);
        }
        $this->saver->write($t->rel, $current->withMeta(array_merge($current->meta, ['status' => 'draft'])), $this->gate->email(), 'save', $current->hash());
        return $this->gate->changed(Response::redirect($t->url('edit') . '?done=unpublished'));
    }

    public function history(EditTarget $t): Response
    {
        return $this->gate->guard() ?? $this->historyScreen($t);
    }

    private function historyScreen(EditTarget $t, string $error = ''): Response
    {
        $doc = $this->saver->load($t->rel);
        if ($doc === null) {
            return new Response('Page not found', 404);
        }
        return $this->screen->render('history', 'History', [
            'nav' => $t->listNav(),
            'target' => $t,
            'title_value' => (string) ($doc->meta['title'] ?? $t->stem),
            'revisions' => $this->revisions->history($t->rel),
            'error' => $error,
        ], $error === '' ? 200 : 422);
    }

    /** Restore is a normal save of the old text, so it is itself a revision and can be undone. */
    public function restore(EditTarget $t): Response
    {
        if ($deny = $this->gate->guard('POST')) {
            return $deny;
        }
        $current = $this->saver->load($t->rel);
        if ($current === null) {
            return new Response('Page not found', 404);
        }
        $raw = $this->revisions->text($t->rel, (int) $this->request->postStr('revision'));
        if ($raw === null) {
            return $this->historyScreen($t, 'That version is not in the history.');
        }
        try {
            $old = Document::fromString($raw, $t->rel);
        } catch (FrontmatterException) {
            return $this->historyScreen($t, 'That version cannot be read as a document, so it was not restored.');
        }
        $now = $this->saver->now();
        $at = $old->meta['published_at'] ?? null;
        $when = is_string($at) && $at !== '' ? Iso8601::parse($at) : null;
        if (($old->meta['status'] ?? null) === 'scheduled' && $when !== null && $when <= $now) {
            // Same rule as the tick: a scheduled post whose time has passed is simply published.
            $old = $old->withMeta(array_merge($old->meta, ['status' => 'published']));
        }
        $violations = $this->validator->validate($old, $now);
        if ($violations !== []) {
            return $this->historyScreen($t, 'That version is no longer valid (' . $violations[0]->message . '), so it was not restored.');
        }
        $this->saver->write($t->rel, $old, $this->gate->email(), 'restore', $current->hash());
        return $this->gate->changed(Response::redirect($t->url('edit') . '?done=restored'));
    }

    /** @return array<string, string> */
    private function fields(): array
    {
        $out = [];
        foreach (['title', 'slug', 'summary', 'author', 'tags', 'body', 'original_title', 'docs_section', 'docs_order'] as $k) {
            $out[$k] = $this->request->postStr($k);
        }
        return $out;
    }

    /**
     * Publishing means live now: a missing or future date becomes the current time in the site
     * timezone. A past date (an older draft being released, an import) is kept.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function withPublishedAt(array $meta): array
    {
        $now = $this->saver->now();
        $at = $meta['published_at'] ?? null;
        $when = is_string($at) && $at !== '' ? Iso8601::parse($at) : null;
        if ($when === null || $when > $now) {
            $meta['published_at'] = $now->format('Y-m-d\TH:i:sP');
        }
        return $meta;
    }

    /** "2030-01-31T09:00" or "2030-01-31 09:00", read in the site timezone; an ISO 8601 value with an offset is taken as given. */
    private function parseDue(string $raw): ?\DateTimeImmutable
    {
        $raw = trim($raw);
        $tz = $this->saver->now()->getTimezone();
        foreach (['!Y-m-d\TH:i', '!Y-m-d H:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat($format, $raw, $tz);
            if ($d !== false && $d->format(substr($format, 1)) === $raw) {
                return $d;
            }
        }
        return preg_match('/\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/D', $raw) === 1 ? Iso8601::parse($raw) : null;
    }

    private function conflict(EditTarget $t, Document $mine, ConflictException $c, string $intent): Response
    {
        try {
            $theirs = Document::fromString($c->currentRaw, $t->rel);
        } catch (FrontmatterException) {
            $theirs = new Document(['title' => '(the newer file cannot be read as a document)'], $c->currentRaw);
        }
        return $this->screen->render('posts/conflict', 'Edit conflict', [
            'nav' => $t->listNav(),
            'target' => $t,
            'mine' => $mine,
            'theirs' => $theirs,
            'theirHash' => $c->currentHash(),
            'originalTitle' => $this->request->postStr('original_title'),
            'intent' => $intent,
            'scheduledFor' => $this->request->postStr('scheduled_for'),
        ], 409);
    }

    private function editor(EditTarget $t, Document $shown, Document $onDisk, ?ValidationReport $report, int $status = 200, ?string $originalTitle = null): Response
    {
        $authors = $this->db->all('SELECT id, name FROM authors ORDER BY name, id');
        $author = $shown->meta['author'] ?? '';
        $tags = $shown->meta['tags'] ?? [];
        $docs = is_array($shown->meta['docs'] ?? null) ? $shown->meta['docs'] : [];
        $type = is_string($onDisk->meta['type'] ?? null) ? $onDisk->meta['type'] : 'post';
        $slug = is_string($shown->meta['slug'] ?? null) ? $shown->meta['slug'] : $shown->slug();
        $tz = $this->saver->now()->getTimezone();
        $due = is_string($shown->meta['published_at'] ?? null) ? Iso8601::parse($shown->meta['published_at']) : null;
        return $this->screen->render('posts/edit', 'Edit ' . ($type === 'docs' ? 'docs page' : $type), [
            'nav' => $t->listNav(),
            'target' => $t,
            'type' => $type,
            'doc' => $shown,
            'slug' => $slug,
            'live' => $this->liveUrl($type, $slug, $docs),
            'slugExample' => $this->urls->post('your-slug') ?? '/your-slug',
            'status' => (string) ($onDisk->meta['status'] ?? 'draft'),
            'author' => is_string($author) ? $author : '',
            'authors' => $authors,
            'tags' => is_array($tags) ? implode(', ', array_map('strval', $tags)) : '',
            'docsSection' => is_scalar($docs['section'] ?? null) ? (string) $docs['section'] : '',
            'docsOrder' => is_scalar($docs['order'] ?? null) ? (string) $docs['order'] : '',
            'scheduledFor' => $this->request->postStr('scheduled_for') !== '' ? $this->request->postStr('scheduled_for') : ($due !== null ? $due->setTimezone($tz)->format('Y-m-d\TH:i') : ''),
            'timezone' => $tz->getName(),
            'fileHash' => $onDisk->hash(),
            'originalTitle' => $originalTitle ?? (string) ($onDisk->meta['title'] ?? ''),
            'report' => $report,
            'notice' => self::NOTICES[$this->request->str('done')] ?? '',
        ], $status);
    }

    /** @param array<array-key, mixed> $docs */
    private function liveUrl(string $type, string $slug, array $docs): string
    {
        if ($slug === '') {
            return '';
        }
        return match ($type) {
            'page' => $this->urls->page($slug) ?? '',
            'docs' => is_string($docs['section'] ?? null) && $docs['section'] !== '' ? $this->urls->doc($docs['section'], $slug) ?? '' : '',
            default => $this->urls->post($slug) ?? '',
        };
    }
}
