<?php
declare(strict_types=1);

namespace Kip\Cms\Site;

/**
 * The public site's one stylesheet. It ships inside the package (assets/kipcms.css) and is served
 * at the address Urls::stylesheet() names, and written there by the static export. The link the
 * default layout prints carries a version query, so a changed file is fetched again even though
 * the file itself is cached for a day.
 */
final class Stylesheet
{
    public static function file(): string
    {
        return __DIR__ . '/assets/kipcms.css';
    }

    public static function css(): string
    {
        $css = file_get_contents(self::file());
        if ($css === false) {
            throw new \RuntimeException('The package stylesheet is missing: ' . self::file());
        }
        return $css;
    }

    /** Eight hex characters that change whenever the file does. */
    public static function version(): string
    {
        return substr(hash('sha256', self::css()), 0, 8);
    }

    /** The address the layout links, or '' when the stylesheet route is off. */
    public static function href(Urls $urls): string
    {
        $path = $urls->stylesheet();
        return $path === null ? '' : $path . '?v=' . self::version();
    }
}
