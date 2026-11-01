<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Feed;
use Kip\Cms\Query;
use Kip\Cms\Tests\Support\Fixture;
use Kip\Database;
use PHPUnit\Framework\TestCase;

final class FeedTest extends TestCase
{
    private Fixture $fx;

    protected function setUp(): void
    {
        $this->fx = new Fixture();
        $this->fx->seed();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function feed(string $tz = 'UTC'): \SimpleXMLElement
    {
        $rows = (new Query(new Database('sqlite:' . $this->fx->data . '/cms.sqlite')))->rssPosts();
        $xml = simplexml_load_string(Feed::rss($rows, 'https://x.test/', 'Demo Site', 'A demo.', $tz));
        self::assertNotFalse($xml);
        return $xml;
    }

    public function testRssParsesAsVersion2WithChannelBasics(): void
    {
        $this->fx->reindex();
        $rss = $this->feed();
        self::assertSame('rss', $rss->getName());
        self::assertSame('2.0', (string) $rss['version']);
        self::assertSame('Demo Site', (string) $rss->channel->title);
        self::assertSame('https://x.test/', (string) $rss->channel->link);
        self::assertSame('A demo.', (string) $rss->channel->description);
    }

    public function testItemsAreNewestFirstWithAbsoluteLinksAndOnlyPublishedPosts(): void
    {
        $this->fx->reindex();
        $items = $this->feed()->channel->item;
        $links = [];
        foreach ($items as $i) {
            $links[] = (string) $i->link;
            self::assertSame((string) $i->link, (string) $i->guid);
            self::assertMatchesRegularExpression('#^https://x\.test/blog/[a-z0-9-]+$#', (string) $i->link);
        }
        self::assertSame(['https://x.test/blog/gamma', 'https://x.test/blog/beta', 'https://x.test/blog/alpha'], $links);
        self::assertSame('Tue, 27 Oct 2026 09:00:00 +0000', (string) $items[2]->pubDate);
    }

    public function testOnlyTheTwentyNewestPostsAreIncluded(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->fx->write(sprintf('posts/2026-09-%02d-p%d.md', $i, $i), $this->fx->post("P$i", sprintf('2026-09-%02dT09:00:00Z', $i)));
        }
        $this->fx->reindex();
        $items = $this->feed()->channel->item;
        self::assertCount(20, $items);
        $titles = [];
        foreach ($items as $i) {
            $titles[] = (string) $i->title;
        }
        self::assertSame(['Gamma', 'Beta', 'Alpha'], array_slice($titles, 0, 3));
        self::assertSame('P25', $titles[3]);
        self::assertSame('P9', $titles[19]);
    }

    public function testNoindexPostsAndDraftsStayOutOfTheFeed(): void
    {
        $this->fx->write('posts/2026-10-31-hush.md', $this->fx->post('Hush', '2026-10-31T09:00:00Z', "noindex: true\n"));
        $this->fx->reindex();
        $xml = $this->feed()->asXML();
        self::assertIsString($xml);
        self::assertStringNotContainsString('hush', $xml);
        self::assertStringNotContainsString('secret-draft', $xml);
    }

    public function testFullBodyHtmlTravelsEscapedInContentEncoded(): void
    {
        $this->fx->reindex();
        $item = $this->feed()->channel->item[2];
        $encoded = (string) $item->children('http://purl.org/rss/1.0/modules/content/')->encoded;
        self::assertStringContainsString('<strong>world</strong>', $encoded);
        self::assertSame('About Alpha', (string) $item->description);
        self::assertSame('Danilo', (string) $item->children('http://purl.org/dc/elements/1.1/')->creator);
    }

    public function testHostileTitleAndInvalidXmlCharactersStillParse(): void
    {
        $this->fx->write('posts/2026-10-31-bad.md', $this->fx->post('Bad ]]> <b>&amp; "q"', '2026-10-31T09:00:00Z'));
        $this->fx->reindex();
        $first = $this->feed()->channel->item[0];
        self::assertSame('Bad ]]> <b>&amp; "q"', (string) $first->title);
        $xml = Feed::rss([['slug' => 's', 'title' => "ctl\x01char \xC3\x28", 'summary' => '', 'author_name' => '', 'published_at_utc' => '2026-10-31T09:00:00Z', 'html' => "<p>x\x0B</p>"]], 'https://x.test', 'T', '');
        self::assertNotFalse(simplexml_load_string($xml));
    }

    public function testEmptyFeedIsStillValid(): void
    {
        $xml = simplexml_load_string(Feed::rss([], 'https://x.test', 'T', ''));
        self::assertNotFalse($xml);
        self::assertCount(0, $xml->channel->item);
    }
}
