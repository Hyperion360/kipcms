<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Admin\PostForm;
use Kip\Cms\Document;
use PHPUnit\Framework\TestCase;

final class PostFormTest extends TestCase
{
    private function apply(array $meta, array $in): Document
    {
        $in += ['title' => '', 'slug' => '', 'summary' => '', 'author' => '', 'tags' => '', 'body' => '', 'original_title' => ''];
        return PostForm::apply(new Document($meta, ''), $in, 'draft');
    }

    public function testSlugFollowsTheTitleUntilEditedByHand(): void
    {
        $meta = ['title' => 'Old Title', 'slug' => 'old-title'];
        $follows = $this->apply($meta, ['title' => 'New Title', 'slug' => 'old-title', 'original_title' => 'Old Title']);
        self::assertSame('new-title', $follows->meta['slug']);
        $manual = $this->apply($meta, ['title' => 'New Title', 'slug' => 'my-own', 'original_title' => 'Old Title']);
        self::assertSame('my-own', $manual->meta['slug']);
        $blank = $this->apply($meta, ['title' => 'Fresh Start', 'slug' => '', 'original_title' => 'Old Title']);
        self::assertSame('fresh-start', $blank->meta['slug']);
    }

    public function testTagsAreSlugifiedAndDeduplicated(): void
    {
        self::assertSame(['a-b', 'c'], PostForm::tags('A B, c, a-b, ,'));
    }

    public function testBodyLineEndingsAreNormalised(): void
    {
        self::assertSame("a\nb\n", PostForm::body("a\r\nb\r\n\r\n"));
    }

    public function testEmptyOptionalFieldsAreRemoved(): void
    {
        $doc = $this->apply(['title' => 'T', 'summary' => 's', 'author' => 'x', 'tags' => ['a']], ['title' => 'T']);
        foreach (['summary', 'author', 'tags'] as $k) {
            self::assertArrayNotHasKey($k, $doc->meta);
        }
    }
}
