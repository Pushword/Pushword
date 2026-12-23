<?php

declare(strict_types=1);

namespace Pushword\Search\Tests;

use DateTime;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Entity\Page;
use Pushword\Search\Service\ExtractedTextCache;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;

final class ExtractedTextCacheTest extends TestCase
{
    private string $dir;

    private int $extractions = 0;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/pw-search-text-'.uniqid();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testAnUntouchedPageIsExtractedOnceAcrossProcesses(): void
    {
        self::assertSame('text 1', $this->text($this->page()));
        self::assertSame('text 2', $this->text($this->page(8)));
        self::assertSame('text 1', $this->text($this->page()));
    }

    public function testAFullBuildExtractsAgainAndLeavesItsTextToTheNextOne(): void
    {
        $this->text($this->page());

        self::assertSame('text 2', $this->text($this->page(), reuse: false));
        self::assertSame('text 2', $this->text($this->page()));
    }

    #[TestWith(['slug', 'other'])]
    #[TestWith(['host', 'other.test'])]
    #[TestWith(['mainContent', 'Other'])]
    public function testAnEditedPageIsExtractedAgain(string $property, string $value): void
    {
        $this->text($this->page());
        $page = $this->page();
        $page->{$property} = $value; // @phpstan-ignore property.dynamicName

        self::assertSame('text 2', $this->text($page));
    }

    public function testAMetadataEditOrANewEpochExtractsAgain(): void
    {
        $this->text($this->page());
        $page = $this->page();
        $page->updatedAt = new DateTime('2026-01-02');
        self::assertSame('text 2', $this->text($page));
        self::assertSame('text 3', $this->text($page, 'epoch-2'));
    }

    public function testAPageWithoutIdentifierIsNeverCached(): void
    {
        $page = $this->page();
        new ReflectionProperty(Page::class, 'id')->setValue($page, null);
        $this->cache()->remember('example.test', $page, 'epoch-1', 'rendered');

        self::assertSame('text 1', $this->text($page));
        self::assertSame('text 2', $this->text($page));
    }

    public function testTheTextOfARenderedPageSparesItsExtraction(): void
    {
        $this->cache()->remember('example.test', $this->page(), 'epoch-1', 'rendered');

        self::assertSame('rendered', $this->text($this->page()));
        self::assertSame('text 1', $this->text($this->page(), 'epoch-2'));
        self::assertSame('text 2', $this->text($this->page(8)));
    }

    /** A page set on several hosts is rendered once for each, with a text of its own. */
    public function testHostsAreKeptApart(): void
    {
        $cache = $this->cache();
        $cache->remember('example.test', $this->page(), 'epoch-1', 'one');
        $cache->remember('other.test', $this->page(), 'epoch-1', 'other');

        $cache->clear('example.test');

        self::assertSame('text 1', $this->text($this->page()));
        self::assertSame('other', $this->cache()->get('other.test', $this->page(), 'epoch-1', static fn (): string => 'extracted'));
    }

    private function page(int $id = 7): Page
    {
        $page = new Page();
        new ReflectionProperty(Page::class, 'id')->setValue($page, $id);
        $page->host = 'example.test';
        $page->slug = 'page';
        $page->mainContent = 'Content';
        $page->updatedAt = new DateTime('2026-01-01');

        return $page;
    }

    /** A new instance each time, as every process of a build has its own. */
    private function cache(): ExtractedTextCache
    {
        return new ExtractedTextCache($this->dir);
    }

    private function text(Page $page, string $renderEpoch = 'epoch-1', bool $reuse = true): string
    {
        return $this->cache()->get('example.test', $page, $renderEpoch, fn (): string => 'text '.++$this->extractions, $reuse);
    }
}
