<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

/**
 * Opt-in extras for static hosts: a meta-refresh page standing in for a redirect on hosts that
 * ignore the _redirects file, and the one small search script with its no-JavaScript note.
 * Everything that reaches HTML goes through e(), and the script writes with textContent only.
 */
final class Fallbacks
{
    public const SEARCH_SCRIPT = 'kip-search.js';
    public const SEARCH_NOTE = 'search-without-javascript.html';

    /** The file an alias page for a site path is written to, or null when the path is not safe to write. */
    public static function aliasTarget(string $from): ?string
    {
        $segments = explode('/', substr($from, 1));
        foreach ($segments as $s) {
            if ($s === '' || $s === '.' || $s === '..' || preg_match('/[^A-Za-z0-9._~-]/', $s) === 1) {
                return null;
            }
        }
        // Only a page-like name is a bare file. Any other dotted name (/old.js, /feed.xml) becomes a directory index,
        // so an alias can never take the place of a script, a feed or a generated file.
        $bare = preg_match('/\.html?$/iD', (string) end($segments)) === 1;
        return $bare ? implode('/', $segments) : implode('/', $segments) . '/index.html';
    }

    public static function aliasHtml(string $to): string
    {
        $u = self::e($to);
        return "<!doctype html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<title>Redirecting</title>\n"
            . "<meta http-equiv=\"refresh\" content=\"0; url=$u\">\n"
            . "<link rel=\"canonical\" href=\"$u\">\n"
            . "<meta name=\"robots\" content=\"noindex\">\n"
            . "</head>\n<body>\n<p>This page has moved. <a href=\"$u\">Continue to the new address</a>.</p>\n</body>\n</html>\n";
    }

    /** The markup added to the static search page: a results slot, the no-JavaScript link, and the script tag. */
    public static function searchBlock(): string
    {
        return '<div id="kip-search" data-index="/search-index.json">'
            . '<p><a href="/' . self::SEARCH_NOTE . '">Search on this copy of the site needs JavaScript. See what to do instead.</a></p>'
            . '</div>' . "\n" . '<script src="/' . self::SEARCH_SCRIPT . '" defer></script>' . "\n";
    }

    public static function noteHtml(): string
    {
        return "<!doctype html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n<title>Search Without JavaScript</title>\n"
            . "<meta name=\"robots\" content=\"noindex\">\n</head>\n<body>\n<h1>Search Without JavaScript</h1>\n"
            . "<p>Search on this copy of the site runs in your browser and needs JavaScript. Without it, use the search form on the search page, which sends your query to the live site when one is set up, or browse the <a href=\"/blog\">blog</a>.</p>\n"
            . "</body>\n</html>\n";
    }

    /** Reads search-index.json and lists matching pages for ?q=. Builds nodes with textContent, never markup. */
    public static function searchScript(): string
    {
        return <<<'JS'
(function () {
  var box = document.getElementById('kip-search');
  if (!box || !window.fetch) { return; }
  var q = (new URLSearchParams(location.search).get('q') || '').trim().toLowerCase();
  if (!q) { return; }
  fetch(box.getAttribute('data-index')).then(function (r) { return r.json(); }).then(function (idx) {
    var terms = q.split(/\s+/), list = document.createElement('ul'), n = 0;
    idx.docs.forEach(function (d) {
      var hay = (d.t + ' ' + d.s + ' ' + d.x).toLowerCase();
      if (!terms.every(function (t) { return hay.indexOf(t) !== -1; })) { return; }
      var a = document.createElement('a'), li = document.createElement('li');
      a.href = d.u; a.textContent = d.t; li.appendChild(a);
      list.appendChild(li); n++;
    });
    var msg = document.createElement('p');
    msg.textContent = n + (n === 1 ? ' result' : ' results');
    box.textContent = '';
    box.appendChild(msg); box.appendChild(list);
  }).catch(function () {});
})();

JS;
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
