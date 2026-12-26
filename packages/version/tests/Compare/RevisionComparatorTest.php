<?php

declare(strict_types=1);

namespace Pushword\Version\Tests\Compare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Page;
use Pushword\Core\Site\RequestContext;
use Pushword\Version\Compare\RevisionComparator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * @phpstan-import-type ComparedBlock from RevisionComparator
 * @phpstan-import-type RevisionChanges from RevisionComparator
 */
#[Group('integration')]
final class RevisionComparatorTest extends KernelTestCase
{
    private const array LABELS = ['mainContent' => 'Body', 'h1' => 'H1', 'slug' => 'Slug', 'properties' => 'Properties'];

    public function testOnlyTheFieldsThatDifferAreCompared(): void
    {
        $changes = $this->compare(
            ['h1' => 'A <em>small</em> hut', 'slug' => 'hut', 'properties' => 'a: <b>'],
            ['h1' => 'A <em>big</em> hut', 'slug' => 'hut', 'properties' => 'a: <i>'],
        );

        self::assertSame(1 + 1, $changes['count']);
        self::assertSame(['h1', 'properties'], array_keys($changes['fields']));
        self::assertSame(['slug' => 'Slug'], $changes['sameFields']);
        self::assertSame([], $changes['sections']);
        self::assertSame('H1', $changes['fields']['h1']['label']);
        self::assertSame('A <del><em>small</em></del><ins><em>big</em></ins> hut', $changes['fields']['h1']['html']);
        self::assertFalse($changes['fields']['h1']['source']);
        self::assertSame('<pre>a: &lt;<del>b</del><ins>i</ins>&gt;</pre>', $changes['fields']['properties']['html']);
        self::assertTrue($changes['fields']['properties']['source']);
    }

    public function testBlocksAreComparedAsThePageShowsThem(): void
    {
        $changes = $this->compare(
            ['mainContent' => "## Huts\n\nBook the **old** hut, see [the map](/a)."],
            ['mainContent' => "## Huts\n\nBook the **new** hut, see [the map](/b).\n\n- Water"],
        );

        self::assertSame(2, $changes['count']);
        self::assertSame([], $changes['fields']);
        [$heading, $paragraph, $list] = $this->blocks($changes);
        self::assertSame(['unchanged', 'header', 0], [$heading['type'], $heading['kind'], $heading['index']]);
        self::assertStringContainsString('Huts</h2>', $heading['html']);
        self::assertSame(['changed', 'paragraph', 1], [$paragraph['type'], $paragraph['kind'], $paragraph['index']]);
        self::assertStringContainsString('<del><strong>old</strong></del><ins><strong>new</strong></ins>', $paragraph['html']);
        self::assertSame([['text' => 'the map', 'before' => '/a', 'after' => '/b']], $paragraph['links']);
        self::assertSame(['added', 'list', 2], [$list['type'], $list['kind'], $list['index']]);
        self::assertStringContainsString('<ins>Water</ins>', $list['html']);
    }

    public function testARemovedBlockIsShownStruckThroughAndCounted(): void
    {
        $changes = $this->compare(['mainContent' => "one\n\ngone"], ['mainContent' => 'one']);

        self::assertSame(1, $changes['count']);
        $removed = $this->blocks($changes)[1];
        self::assertSame(['removed', 'paragraph', 1], [$removed['type'], $removed['kind'], $removed['index']]);
        self::assertSame('<p><del>gone</del></p>', $removed['html']);
    }

    public function testAMovedBlockIsShownOnceAndNotMarkedAsEdited(): void
    {
        $changes = $this->compare(['mainContent' => "one\n\ntwo\n\nthree"], ['mainContent' => "two\n\nthree\n\none"]);

        self::assertSame(1, $changes['count']);
        $blocks = $this->blocks($changes);
        self::assertSame(['unchanged', 'unchanged', 'moved'], array_column($blocks, 'type'));
        self::assertSame('<p>one</p>', $blocks[2]['html']);
    }

    /** What a reader cannot see change is shown through its source, never as an empty change. */
    #[DataProvider('sourceOnlyChanges')]
    public function testAChangeWithNothingToShowFallsBackToItsSource(string $before, string $after, string $expected): void
    {
        $changes = $this->compare(['mainContent' => $before], ['mainContent' => $after]);

        $block = $changes['sections'][0]['blocks'][0];
        self::assertSame('changed', $block['type']);
        self::assertTrue($block['source']);
        self::assertStringContainsString($expected, $block['html']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function sourceOnlyChanges(): iterable
    {
        yield 'renders the same' => ["{#old-anchor}\n## A heading here", "{#new-anchor}\n## A heading here", '{#<del>old</del><ins>new</ins>-anchor}'];
        yield 'shows nothing' => ['{# hidden note one #}', '{# hidden note two #}', 'note <del>one</del><ins>two</ins>'];
        yield 'a linked image goes elsewhere' => ['[![alt](https://example.tld/1.jpg)](/old)', '[![alt](https://example.tld/1.jpg)](/new)', '<del>old</del><ins>new</ins>'];
        yield 'does not render' => ["{{ unknown_function('a', 1) }}", "{{ unknown_function('a', 2) }}", '<del>1</del><ins>2</ins>'];
    }

    public function testLongUnchangedPassagesAreFoldedAwayFromTheChanges(): void
    {
        $words = ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight'];
        $changes = $this->compare(
            ['mainContent' => implode("\n\n", $words)],
            ['mainContent' => implode("\n\n", [...\array_slice($words, 0, 5), 'added here', ...\array_slice($words, 5)])],
        );

        self::assertSame(
            [[true, 4], [false, 1], [false, 1], [false, 1], [true, 2]],
            array_map(static fn (array $section): array => [$section['folded'], \count($section['blocks'])], $changes['sections']),
        );
        self::assertSame(range(0, 8), array_column($this->blocks($changes), 'index'));
    }

    public function testASingleUnchangedBlockIsNotFolded(): void
    {
        $changes = $this->compare(['mainContent' => "one\n\ntwo"], ['mainContent' => "one\n\ntwo\n\nadded here"]);

        self::assertNotContains(true, array_column($changes['sections'], 'folded'));
    }

    public function testComparingLeavesTheAdminContextAsItWas(): void
    {
        $context = self::getContainer()->get(RequestContext::class);
        $locales = self::getContainer()->get(LocaleSwitcher::class);
        $context->switchSite('localhost.dev');
        $current = new Page(false);
        $context->currentPage = $current;
        $locales->setLocale('fr');

        $page = new Page(false);
        $page->host = 'pushword.piedweb.com';
        $page->locale = 'en';
        self::getContainer()->get(RevisionComparator::class)->compare($page, self::LABELS, ['mainContent' => 'a'], ['mainContent' => 'b']);

        self::assertSame('localhost.dev', $context->currentSite->getMainHost());
        self::assertSame($current, $context->currentPage);
        self::assertSame('fr', $locales->getLocale());
    }

    /**
     * @param RevisionChanges $changes
     *
     * @return list<ComparedBlock>
     */
    private function blocks(array $changes): array
    {
        return array_merge(...array_column($changes['sections'], 'blocks'));
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     *
     * @return RevisionChanges
     */
    private function compare(array $before, array $after): array
    {
        $page = new Page(false);
        $page->host = 'localhost.dev';
        $page->slug = 'compared';
        $page->locale = 'en';

        return self::getContainer()->get(RevisionComparator::class)->compare($page, self::LABELS, $before, $after);
    }
}
