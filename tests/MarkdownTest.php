<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Markdown;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownTest extends TestCase
{
    private function md(string $s): string
    {
        return (new Markdown())->render($s);
    }

    /** @return array<string, array{string, string}> */
    public static function rendering(): array
    {
        return [
            'paragraph' => ["Hello world\n", "<p>Hello world</p>\n"],
            'two paragraphs' => ["a\n\nb\n", "<p>a</p>\n<p>b</p>\n"],
            'soft line break' => ["a\nb\n", "<p>a\nb</p>\n"],
            'hard break spaces' => ["a  \nb\n", "<p>a<br>\nb</p>\n"],
            'hard break backslash' => ["a\\\nb\n", "<p>a<br>\nb</p>\n"],
            'h1' => ["# Title\n", "<h1>Title</h1>\n"],
            'h3 closing hashes' => ["### Sub ###\n", "<h3>Sub</h3>\n"],
            'h6' => ["###### Six\n", "<h6>Six</h6>\n"],
            'not a heading without space' => ["#nope\n", "<p>#nope</p>\n"],
            'setext h1' => ["Title\n=====\n", "<h1>Title</h1>\n"],
            'setext h2' => ["Title\n-----\n", "<h2>Title</h2>\n"],
            'hr dashes' => ["---\n", "<hr>\n"],
            'hr stars' => ["* * *\n", "<hr>\n"],
            'hr underscores' => ["___\n", "<hr>\n"],
            'strong' => ["**bold** and __bold__\n", "<p><strong>bold</strong> and <strong>bold</strong></p>\n"],
            'em' => ["*it* and _it_\n", "<p><em>it</em> and <em>it</em></p>\n"],
            'nested emphasis' => ["**a *b* c**\n", "<p><strong>a <em>b</em> c</strong></p>\n"],
            'intraword underscore stays' => ["snake_case_name\n", "<p>snake_case_name</p>\n"],
            'code span' => ["use `<b>` and `a*b*`\n", "<p>use <code>&lt;b&gt;</code> and <code>a*b*</code></p>\n"],
            'escapes' => ["\\*not em\\* \\# \\[x\\]\n", "<p>*not em* # [x]</p>\n"],
            'link' => ["[KipCMS](https://example.com/a?b=1&c=2)\n", "<p><a href=\"https://example.com/a?b=1&amp;c=2\">KipCMS</a></p>\n"],
            'link title' => ["[x](https://e.com \"Tip\")\n", "<p><a href=\"https://e.com\" title=\"Tip\">x</a></p>\n"],
            'relative link' => ["[about](/about) [frag](#top)\n", "<p><a href=\"/about\">about</a> <a href=\"#top\">frag</a></p>\n"],
            'mailto' => ["[mail](mailto:a@b.co)\n", "<p><a href=\"mailto:a@b.co\">mail</a></p>\n"],
            'autolink' => ["<https://example.com/x>\n", "<p><a href=\"https://example.com/x\">https://example.com/x</a></p>\n"],
            'emphasis in link text' => ["[**b**](/x)\n", "<p><a href=\"/x\"><strong>b</strong></a></p>\n"],
            'image in media' => ["![A cat](/media/2026/10/cat.jpg)\n", "<p><img src=\"/media/2026/10/cat.jpg\" alt=\"A cat\"></p>\n"],
            'image media relative form' => ["![A cat](media/2026/10/cat.jpg)\n", "<p><img src=\"/media/2026/10/cat.jpg\" alt=\"A cat\"></p>\n"],
            'image title' => ["![c](/media/c.png \"T\")\n", "<p><img src=\"/media/c.png\" alt=\"c\" title=\"T\"></p>\n"],
            'blockquote' => ["> quoted\n> more\n", "<blockquote>\n<p>quoted\nmore</p>\n</blockquote>\n"],
            'blockquote nested block' => ["> # H\n>\n> text\n", "<blockquote>\n<h1>H</h1>\n<p>text</p>\n</blockquote>\n"],
            'fenced code' => ["```php\n<?php echo 1;\n```\n", "<pre><code class=\"language-php\">&lt;?php echo 1;\n</code></pre>\n"],
            'fenced code no lang' => ["~~~\nx < y\n~~~\n", "<pre><code>x &lt; y\n</code></pre>\n"],
            'fenced code keeps markdown literal' => ["```\n# not heading\n*x*\n```\n", "<pre><code># not heading\n*x*\n</code></pre>\n"],
            'unclosed fence runs to end' => ["```\nabc\n", "<pre><code>abc\n</code></pre>\n"],
            'indented code' => ["    code <b>\n    more\n", "<pre><code>code &lt;b&gt;\nmore\n</code></pre>\n"],
            'ul tight' => ["- a\n- b\n", "<ul>\n<li>a</li>\n<li>b</li>\n</ul>\n"],
            'ul star and plus' => ["* a\n* b\n", "<ul>\n<li>a</li>\n<li>b</li>\n</ul>\n"],
            'ol' => ["1. a\n2. b\n", "<ol>\n<li>a</li>\n<li>b</li>\n</ol>\n"],
            'ol start' => ["3. a\n4. b\n", "<ol start=\"3\">\n<li>a</li>\n<li>b</li>\n</ol>\n"],
            'ul loose' => ["- a\n\n- b\n", "<ul>\n<li>\n<p>a</p>\n</li>\n<li>\n<p>b</p>\n</li>\n</ul>\n"],
            'ul nested' => ["- a\n  - b\n  - c\n- d\n", "<ul>\n<li>a\n<ul>\n<li>b</li>\n<li>c</li>\n</ul>\n</li>\n<li>d</li>\n</ul>\n"],
            'list ends at paragraph' => ["- a\n\npara\n", "<ul>\n<li>a</li>\n</ul>\n<p>para</p>\n"],
            'list item with inline' => ["- **b** [l](/x)\n", "<ul>\n<li><strong>b</strong> <a href=\"/x\">l</a></li>\n</ul>\n"],
            'text entities encoded' => ["a < b & c > d \"q\"\n", "<p>a &lt; b &amp; c &gt; d &quot;q&quot;</p>\n"],
            'empty input' => ['', ''],
            'only whitespace' => ["  \n\n", ''],
            'crlf input' => ["a\r\n\r\nb\r\n", "<p>a</p>\n<p>b</p>\n"],
        ];
    }

    #[DataProvider('rendering')]
    public function testRendersCommonMarkSubset(string $in, string $out): void
    {
        $this->assertSame($out, $this->md($in));
    }

    /** @return array<string, array{string, list<string>, list<string>}> */
    public static function xss(): array
    {
        return [
            'script tag' => ["<script>alert(1)</script>\n", ['&lt;script&gt;alert(1)&lt;/script&gt;'], ['<script']],
            'inline script' => ["hello <script>alert(1)</script> world\n", ['&lt;script&gt;'], ['<script']],
            'img onerror raw html' => ["<img src=x onerror=alert(1)>\n", ['&lt;img src=x onerror=alert(1)&gt;'], ['<img']],
            'onerror attribute injection via alt' => ["![\" onerror=\"alert(1)](/media/a.png)\n", ['alt="&quot; onerror=&quot;alert(1)"'], ['" onerror="']],
            'onerror via title' => ["[x](/a \"\\\" onmouseover=\\\"alert(1)\")\n", ['title="&quot;'], ['" onmouseover="']],
            'javascript link' => ["[x](javascript:alert(1))\n", ['<p>x</p>'], ['javascript:', '<a']],
            'javascript uppercase' => ["[x](JaVaScRiPt:alert(1))\n", ['<p>x</p>'], ['<a']],
            'javascript with tab' => ["[x](java\tscript:alert(1))\n", ['<p>'], ['<a']],
            'javascript with control chars' => ["[x](\x01javascript:alert(1))\n", ['<p>'], ['<a']],
            'javascript leading space via angle' => ["[x](< javascript:alert(1)>)\n", ['<p>'], ['<a']],
            'vbscript' => ["[x](vbscript:msgbox(1))\n", ['<p>x</p>'], ['<a']],
            'data html link' => ["[x](data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==)\n", ['<p>x</p>'], ['<a', 'data:']],
            'data svg image' => ["![x](data:image/svg+xml;base64,PHN2Zz4=)\n", ['<p>x</p>'], ['<img', 'data:']],
            'data image png allowed' => ["![x](data:image/png;base64,iVBORw0KGgo=)\n", ['<img src="data:image/png;base64,iVBORw0KGgo=" alt="x">'], []],
            'data image with junk after' => ["![x](data:image/png;base64,AAAA\"onerror=\"x)\n", ['<p>'], ['<img']],
            'javascript image' => ["![x](javascript:alert(1))\n", ['<p>x</p>'], ['<img', 'javascript:']],
            'external image blocked' => ["![x](https://evil.example/t.png)\n", ['<p>x</p>'], ['<img', 'evil.example']],
            'protocol relative image blocked' => ["![x](//evil.example/t.png)\n", ['<p>x</p>'], ['<img']],
            'media traversal blocked' => ["![x](/media/../../etc/passwd)\n", ['<p>x</p>'], ['<img']],
            'media backslash blocked' => ["![x](/media/..\\secret.png)\n", ['<p>x</p>'], ['<img']],
            'autolink javascript' => ["<javascript:alert(1)>\n", ['&lt;javascript:alert(1)&gt;'], ['<a']],
            'raw anchor html' => ["<a href=\"javascript:alert(1)\">x</a>\n", ['&lt;a href=&quot;javascript:alert(1)&quot;&gt;'], ['<a ']],
            'iframe' => ["<iframe src=//evil></iframe>\n", ['&lt;iframe'], ['<iframe']],
            'style attr' => ["<p style=\"x\" onclick=\"y\">t</p>\n", ['&lt;p style='], ['<p style']],
            'svg onload' => ["<svg onload=alert(1)>\n", ['&lt;svg onload=alert(1)&gt;'], ['<svg']],
            'html comment' => ["<!-- hidden --><b>x</b>\n", ['&lt;!-- hidden --&gt;'], ['<!--', '<b>']],
            'entity smuggling in url' => ["[x](&#106;avascript:alert(1))\n", ['href="&amp;#106;avascript'], ['href="javascript']],
            'script in code span' => ["`<script>alert(1)</script>`\n", ['<code>&lt;script&gt;alert(1)&lt;/script&gt;</code>'], ['<script']],
            'script in fence' => ["```\n<script>alert(1)</script>\n```\n", ['&lt;script&gt;'], ['<script']],
            'script in heading' => ["# <script>x</script>\n", ['<h1>&lt;script&gt;x&lt;/script&gt;</h1>'], ['<script']],
            'script in link text' => ["[<script>x</script>](/a)\n", ['&lt;script&gt;'], ['<script']],
            'fence info string injection' => ["```\"><script>alert(1)</script>\nx\n```\n", ['<pre><code>'], ['<script', 'class="language-"']],
            'nul bytes' => ["<scr\0ipt>alert(1)</scr\0ipt>\n", ['&lt;'], ['<script']],
            'blockquote script' => ["> <script>x</script>\n", ['&lt;script&gt;'], ['<script']],
            'list script' => ["- <script>x</script>\n", ['&lt;script&gt;'], ['<script']],
        ];
    }

    /**
     * @param list<string> $present
     * @param list<string> $absent
     */
    #[DataProvider('xss')]
    public function testXssVectorsAreEncodedOrDropped(string $in, array $present, array $absent): void
    {
        $out = $this->md($in);
        foreach ($present as $p) {
            $this->assertStringContainsString($p, $out);
        }
        foreach ($absent as $a) {
            $this->assertStringNotContainsStringIgnoringCase($a, $out);
        }
    }

    public function testOutputOnlyContainsAllowlistedTags(): void
    {
        $nasty = "# H\n\n<div onclick=x>t</div> **b** *i* [a](https://e.com) ![i](/media/a.png)\n\n> q\n\n- l\n\n1. o\n\n`c`\n\n```\nf\n```\n\n---\n\na  \nb\n";
        $out = $this->md($nasty);
        preg_match_all('/<\/?([a-z0-9]+)/i', $out, $m);
        $allowed = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'a', 'strong', 'em', 'blockquote', 'code', 'pre', 'img', 'hr', 'br'];
        $this->assertSame([], array_values(array_diff(array_unique($m[1]), $allowed)));
    }

    public function testSiteOriginMediaUrlsAreAllowed(): void
    {
        $r = new Markdown('/media/', 'https://example.com');
        $this->assertStringContainsString('<img src="https://example.com/media/a.png"', $r->render("![x](https://example.com/media/a.png)\n"));
        $this->assertStringNotContainsString('<img', $r->render("![x](https://example.org/media/a.png)\n"));
    }

    public function testPlainTextForSearchIsDerivedFromRenderedOutput(): void
    {
        $t = (new Markdown())->plainText("# Title\n\nSome **bold** text with [a link](/x) and `code`.\n\n- one\n- two\n\n<script>alert(1)</script>\n");
        $this->assertStringContainsString('Title', $t);
        $this->assertStringContainsString('Some bold text with a link and code.', $t);
        $this->assertStringContainsString('one', $t);
        $this->assertStringNotContainsString('**', $t);
        $this->assertStringNotContainsString('<b', $t);
        $this->assertStringContainsString('alert(1)', $t);
    }
}
