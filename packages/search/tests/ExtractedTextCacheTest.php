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

    public function testAMetadataEditOrACorpusChangeExtractsAgain(): void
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

        self::assertSame('text 1', $this->text($page));
        self::assertSame('text 2', $this->text($page));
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

    private function text(Page $page, string $corpus = 'epoch-1', bool $reuse = true): string
    {
        return new ExtractedTextCache($this->dir)->get($page, $corpus, fn (): string => 'text '.++$this->extractions, $reuse);
    }
}
