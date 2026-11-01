<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

use Kip\Cms\Document;

/**
 * Turns submitted form fields into a Document. Fields the form does not carry (type, og_image,
 * aliases and any others) are kept from the current file. published_at and updated_at are never
 * read from the form: the write path owns them.
 */
final class PostForm
{
    /**
     * @param array{title: string, slug: string, summary: string, author: string, tags: string, body: string, original_title: string} $in
     */
    public static function apply(Document $current, array $in, string $status): Document
    {
        $title = trim($in['title']);
        $typed = trim($in['slug']);
        $original = trim($in['original_title']);
        // The slug follows the title only while it still looks auto-made: empty, or the slug the
        // old title would have produced. A slug someone typed by hand is left alone.
        $slug = ($typed === '' || ($title !== $original && $typed === Document::slugify($original)))
            ? Document::slugify($title)
            : $typed;

        $meta = $current->meta;
        $meta['title'] = $title;
        $meta['slug'] = $slug;
        $meta['status'] = $status;
        foreach (['summary' => trim($in['summary']), 'author' => trim($in['author'])] as $key => $value) {
            if ($value === '') {
                unset($meta[$key]);
            } else {
                $meta[$key] = $value;
            }
        }
        $tags = self::tags($in['tags']);
        if ($tags === []) {
            unset($meta['tags']);
        } else {
            $meta['tags'] = $tags;
        }
        return $current->withMeta($meta)->withBody(self::body($in['body']));
    }

    /** @return list<string> */
    public static function tags(string $csv): array
    {
        $tags = [];
        foreach (explode(',', $csv) as $part) {
            $tag = Document::slugify($part);
            if ($tag !== '' && !in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }
        return $tags;
    }

    /** Browsers send CRLF; files use LF and end with one newline. */
    public static function body(string $body): string
    {
        $body = rtrim(str_replace(["\r\n", "\r"], "\n", $body));
        return $body === '' ? '' : $body . "\n";
    }
}
