<?php
declare(strict_types=1);

namespace Kip\Cms;

use Kip\Storage;
use Kip\UploadException;

/**
 * The media library: files under media/YYYY/MM/ and one media_index row each.
 *
 * The framework's Storage battery does the dangerous part (extension allowlist,
 * a hard deny list that includes svg and html, a content-type check against the
 * file's real bytes, a random file name, a size cap). This class adds the CMS
 * rules on top: alt text is required and checked before anything touches the
 * disk, images must really decode, and every stored file gets an index row.
 *
 * media_index is persistent: a reindex never touches it, because the files on
 * disk carry no alt text to rebuild it from.
 */
final class Media
{
    /** What the library accepts. Everything else, svg and html included, is refused. */
    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'];
    public const MAX_ALT = 300;

    private readonly string $dir;
    /** @var \Closure(): int */
    private readonly \Closure $clock;
    /** @var (\Closure(string, string): bool)|null */
    private readonly ?\Closure $mover;

    /**
     * @param string $dir the directory that URL path media/ maps to
     * @param (\Closure(): int)|null $clock unix seconds; injectable for tests
     * @param (\Closure(string, string): bool)|null $mover replaces move_uploaded_file(), which refuses files PHP did not receive over HTTP
     */
    public function __construct(
        private readonly \PDO $db,
        string $dir,
        private readonly int $maxBytes = Storage::DEFAULT_MAX_BYTES,
        ?\Closure $clock = null,
        ?\Closure $mover = null,
    ) {
        $this->dir = rtrim($dir, '/');
        $this->clock = $clock ?? static fn(): int => time();
        $this->mover = $mover;
    }

    /**
     * Stores one uploaded file and returns its media path (media/2026/10/<random>.jpg).
     *
     * @param array<array-key, mixed>|null $file one $_FILES entry, null when none arrived
     * @throws MediaException with a message for the form when anything is wrong
     */
    public function add(?array $file, string $alt, string $by): string
    {
        $alt = self::cleanAlt($alt);
        if ($file === null) {
            throw new MediaException('Choose a file to upload.');
        }
        $now = ($this->clock)();
        $folder = gmdate('Y/m', $now);
        try {
            $stored = (new Storage($this->dir . '/' . $folder, $this->maxBytes, self::EXTENSIONS, $this->mover))->put($file);
        } catch (UploadException $e) {
            throw new MediaException($e->getMessage(), 0, $e);
        }
        $abs = $this->dir . '/' . $folder . '/' . basename($stored);
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($abs);
        $width = null;
        $height = null;
        if (str_starts_with($mime, 'image/')) {
            $size = @getimagesize($abs);
            if ($size === false) {
                @unlink($abs);
                throw new MediaException('That image could not be read. Try saving it again from an image editor.');
            }
            [$width, $height] = $size;
        }
        $path = 'media/' . $folder . '/' . basename($stored);
        $this->db->prepare('INSERT INTO media_index (path, mime, bytes, width, height, alt, uploaded_by, uploaded_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$path, $mime, (int) filesize($abs), $width, $height, $alt, $by, gmdate(Iso8601::UTC_FORMAT, $now)]);
        return $path;
    }

    /** @throws MediaException when the alt text is blank or the path is not in the index */
    public function setAlt(string $path, string $alt): void
    {
        $alt = self::cleanAlt($alt);
        $st = $this->db->prepare('UPDATE media_index SET alt = ? WHERE path = ?');
        $st->execute([$alt, $path]);
        if ($st->rowCount() === 0) {
            throw new MediaException('No such file in the media library.');
        }
    }

    public function exists(string $path): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM media_index WHERE path = ?');
        $st->execute([$path]);
        return $st->fetchColumn() !== false;
    }

    /** @return list<array<string, mixed>> newest first */
    public function all(int $limit = 200): array
    {
        return $this->db->query('SELECT path, mime, bytes, width, height, alt, uploaded_by, uploaded_at FROM media_index ORDER BY uploaded_at DESC, path LIMIT ' . $limit)->fetchAll();
    }

    public function count(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM media_index')->fetchColumn();
    }

    private static function cleanAlt(string $alt): string
    {
        $alt = trim(preg_replace('/\s+/u', ' ', $alt) ?? '');
        if ($alt === '') {
            throw new MediaException('Alt text is required: describe the image for people who cannot see it.');
        }
        if (mb_strlen($alt) > self::MAX_ALT) {
            throw new MediaException('Alt text is too long: keep it under ' . self::MAX_ALT . ' characters.');
        }
        return $alt;
    }
}
