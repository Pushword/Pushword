<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Tests\Entity;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Repurpose\Entity\SocialPost;
use ReflectionProperty;

final class SocialPostTest extends TestCase
{
    public function testNewPostHasTimestampsBeforeItIsPersisted(): void
    {
        $post = new SocialPost();

        self::assertNotNull($post->getCreatedAtNullable());
        self::assertNotNull($post->getUpdatedAtNullable());
    }

    public function testRevisionIsAQuotedEntityTagWithTheIdAndVersion(): void
    {
        $post = new SocialPost();
        new ReflectionProperty(SocialPost::class, 'id')->setValue($post, 42);
        new ReflectionProperty(SocialPost::class, 'version')->setValue($post, 7);

        self::assertSame('"42-7"', $post->revision());
    }

    public function testStringLabelIdentifiesThePageAndNetwork(): void
    {
        $post = new SocialPost();
        $post->spec = ['page' => 'blog/x', 'network' => 'linkedin'];

        self::assertSame('blog/x · linkedin', (string) $post);
    }

    public function testSetSpecDerivesQueryableColumns(): void
    {
        $post = new SocialPost();
        $post->spec = [
            'page' => 'blog/x',
            'network' => 'linkedin',
            'format' => 'linkedin-4-5',
            'status' => 'planned',
            'plannedAt' => '2026-07-20T10:00:00+00:00',
            'slides' => [['title' => 'Hi']],
        ];

        self::assertSame('blog/x', $post->page);
        self::assertSame('linkedin', $post->network);
        self::assertSame('linkedin-4-5', $post->format);
        self::assertSame('planned', $post->status);

        $plannedAt = $post->plannedAt;
        self::assertInstanceOf(DateTimeImmutable::class, $plannedAt);
        self::assertSame('2026-07-20 10:00', $plannedAt->format('Y-m-d H:i'));
    }

    public function testSetSpecKeepsColumnDefaultsAndNullsPlannedAtWhenAbsent(): void
    {
        $post = new SocialPost();
        $post->spec = ['page' => 'x', 'network' => 'instagram', 'format' => 'instagram-4-5'];

        self::assertSame('draft', $post->status);
        self::assertNull($post->plannedAt);
    }

    public function testSetSpecKeepsExistingColumnWhenSpecOmitsIt(): void
    {
        $post = new SocialPost();
        $post->page = 'blog/original';
        $post->spec = ['network' => 'linkedin'];

        self::assertSame('blog/original', $post->page);
        self::assertSame('linkedin', $post->network);
    }

    public function testGetSpecReturnsWhatWasStored(): void
    {
        $spec = ['page' => 'x', 'network' => 'linkedin', 'slides' => [['title' => 'A']]];

        $post = new SocialPost();
        $post->spec = $spec;

        self::assertSame($spec, $post->spec);
    }

    #[DataProvider('coverTitles')]
    public function testCoverTitleUsesTheFirstSlide(string $expected, mixed $slides): void
    {
        $post = new SocialPost();
        $post->spec = ['slides' => $slides];

        self::assertSame($expected, $post->getCoverTitle());
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function coverTitles(): iterable
    {
        yield 'first slide' => ['Cover', [['title' => ' Cover '], ['title' => 'Second slide']]];
        yield 'no slides' => ['', null];
        yield 'empty slides' => ['', []];
        yield 'empty cover' => ['', [null, ['title' => 'Second slide']]];
        yield 'invalid title' => ['', [['title' => []]]];
    }
}
