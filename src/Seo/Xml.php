<?php
declare(strict_types=1);

namespace Kip\Cms\Seo;

/** XML 1.0 text escaping shared by the sitemap and the feed. */
final class Xml
{
    /** Escape for element text or attribute values; drops characters XML 1.0 forbids. */
    public static function text(string $s): string
    {
        $s = mb_scrub($s, 'UTF-8');
        $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s) ?? '';
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
