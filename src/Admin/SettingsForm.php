<?php
declare(strict_types=1);

namespace Kip\Cms\Admin;

/**
 * Checks and normalizes the settings form. Pure: it takes the posted text and the current
 * settings and returns either the new settings map or a list of messages. Keys the form does
 * not carry stay as they are.
 */
final class SettingsForm
{
    public const FIELDS = ['name', 'description', 'base_url', 'org_type', 'org_name', 'timezone', 'logo', 'same_as', 'analytics'];
    public const MAX_LINKS = 20;

    /**
     * @param array<string, mixed> $current the settings map as stored
     * @param array<string, string> $in posted values keyed by FIELDS
     * @return array{0: array<string, mixed>, 1: list<string>} the new map, and the problems (empty when valid)
     */
    public static function apply(array $current, array $in): array
    {
        $in = array_map('trim', $in + array_fill_keys(self::FIELDS, ''));
        $errors = [];

        if ($in['name'] === '' || mb_strlen($in['name']) > 120) {
            $errors[] = 'Give the site a name of up to 120 characters.';
        }
        if (mb_strlen($in['description']) > 300) {
            $errors[] = 'The description can be at most 300 characters.';
        }
        if (!self::absoluteUrl($in['base_url'])) {
            $errors[] = 'The base URL must be a full address starting with http:// or https://, for example https://example.com';
        }
        if (!in_array($in['org_type'], ['Organization', 'Person'], true)) {
            $errors[] = 'The publisher type must be Organization or Person.';
        }
        if (mb_strlen($in['org_name']) > 120) {
            $errors[] = 'The publisher name can be at most 120 characters.';
        }
        if (!in_array($in['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            $errors[] = 'Pick a timezone from the list, for example UTC or America/New_York.';
        }
        if ($in['logo'] !== '' && !self::absoluteUrl($in['logo'])) {
            $errors[] = 'The logo must be a full address starting with http:// or https://.';
        }
        if (!in_array($in['analytics'], ['', '0', '1'], true)) {
            $errors[] = 'Analytics must be switched on or off.';
        }
        $links = array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $in['same_as']) ?: []), static fn(string $l): bool => $l !== '')));
        if (count($links) > self::MAX_LINKS) {
            $errors[] = 'Add at most ' . self::MAX_LINKS . ' profile links.';
        }
        foreach ($links as $link) {
            if (!self::absoluteUrl($link)) {
                $errors[] = "Profile link \"$link\" must be a full address starting with http:// or https://.";
            }
        }
        if ($errors !== []) {
            return [$current, $errors];
        }

        $out = $current;
        $out['name'] = $in['name'];
        $out['base_url'] = rtrim($in['base_url'], '/');
        $out['org_type'] = $in['org_type'];
        $out['timezone'] = $in['timezone'];
        foreach (['description' => $in['description'], 'org_name' => $in['org_name'], 'logo' => $in['logo']] as $k => $v) {
            if ($v === '') {
                unset($out[$k]);
            } else {
                $out[$k] = $v;
            }
        }
        if ($in['analytics'] === '1') {
            $out['analytics'] = true;
        } else {
            unset($out['analytics']);
        }
        if ($links === []) {
            unset($out['same_as']);
        } else {
            $out['same_as'] = $links;
        }
        return [$out, []];
    }

    public static function absoluteUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\s<>"\x00-\x1f]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        return $parts !== false && in_array($parts['scheme'] ?? '', ['http', 'https'], true) && ($parts['host'] ?? '') !== '';
    }
}
