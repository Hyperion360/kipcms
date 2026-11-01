<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

use Kip\Cms\S3;
use Kip\Cms\S3Exception;

/**
 * An S3-compatible bucket. One HEAD per file: when the stored ETag (the MD5 of a single-part
 * upload), content type and cache control all match, the PUT is skipped. A store that rewrites
 * those values just gets the file again, which is slow but correct.
 */
final class S3Destination implements Destination
{
    public function __construct(private readonly S3 $s3)
    {
    }

    public function put(File $file): bool
    {
        $bytes = $file->bytes();
        try {
            $have = $this->s3->head($file->target);
            if ($have !== null
                && $have['etag'] === md5($bytes)
                && $have['content_type'] === $file->contentType
                && $have['cache_control'] === $file->cacheControl
            ) {
                return false;
            }
            $this->s3->put($file->target, $bytes, $file->contentType, $file->cacheControl);
        } catch (S3Exception $e) {
            throw new BuildException($e->getMessage(), 0, $e);
        }
        return true;
    }

    public function prune(array $keep, bool $dryRun): array
    {
        if ($keep === []) {
            throw new BuildException('KIP_E_BUILD_PRUNE: this build produced no files, so nothing was pruned.');
        }
        try {
            $keepSet = array_flip($keep);
            $gone = array_values(array_filter($this->s3->listKeys(), static fn(string $k): bool => !isset($keepSet[$k])));
            sort($gone, SORT_STRING);
            if (!$dryRun && $gone !== []) {
                $this->s3->deleteKeys($gone);
            }
        } catch (S3Exception $e) {
            throw new BuildException($e->getMessage(), 0, $e);
        }
        return $gone;
    }
}
