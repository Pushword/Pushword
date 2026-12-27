<?php

declare(strict_types=1);

namespace Pushword\Version\Tests\Compare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Page;
use Pushword\Core\Site\RequestContext;
use Pushword\Version\Compare\MarkdownBlock;
use Pushword\Version\Compare\RevisionComparator;

use function Safe\preg_replace;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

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

    public function testAFieldWhoseLinkAloneChangesShowsItsSource(): void
    {
        $changes = $this->compare(['h1' => 'The <a href="/old">hut</a>'], ['h1' => 'The <a href="/new">hut</a>']);

        self::assertTrue($changes['fields']['h1']['source']);
        self::assertStringContainsString('<del>old</del><ins>new</ins>', $changes['fields']['h1']['html']);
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
        yield 'shows nothing' => ['{# hidden note one #}', '{# hidden note two #}', 'note <del>one</del><ins>two</ins>'];
        yield 'a setting changes with a comment no one sees' => ["{#old}\nA sentence that stays as it is <!-- note one -->", "{#new}\nA sentence that stays as it is <!-- note two -->", '<del>one</del><ins>two</ins>'];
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

    public function testSettingsImageTextsAndLinksArePrintedInWords(): void
    {
        $html = $this->render(
            "See [the map](https://a.tld)\n\n![The old hut](1.jpg)\n\n{{ startShowMore('<b>old') }}\n\n{.wide}\nText\n\n<div>",
            "See #[the map](https://a.tld){target=\"_blank\"}\n\n![The new hut](1.jpg)\n\n{{ startShowMore('<i>new') }}\n\nText\n\n<div>",
        );
        $text = preg_replace('/\s+/', ' ', strip_tags($html));

        self::assertStringContainsString('Link “the map” changed: https://a.tld https://a.tld (new tab) (obfuscated)', $text);
        self::assertStringContainsString('Image text: The old hut The new hut', $text);
        // Values are escaped, and a missing one is said.
        self::assertStringContainsString('Start of group Changed Anchor: &lt;b&gt;old &lt;i&gt;new', $text);
        self::assertStringContainsString('<del>&lt;b&gt;old</del>', $html);
        self::assertStringContainsString('<ins>&lt;i&gt;new</ins>', $html);
        self::assertStringContainsString('Class: wide Empty', $text);
        // An unchanged block with nothing to show is only named.
        self::assertStringContainsString('<p class="version-marker">Start of group</p>', $html);
    }

    public function testABlockAddedWholeDoesNotRepeatItsSettings(): void
    {
        $block = $this->blocks($this->compare(['mainContent' => ''], ['mainContent' => "```php\necho 1;\n```"]))[0];

        self::assertSame(['added', []], [$block['type'], $block['settings']]);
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

    public function testARemovedGroupTellsItsSettingsWithoutCallingThemEmptied(): void
    {
        $html = $this->render("<div class=\"wide\">\n\none\n\n</div>", 'one');

        self::assertStringContainsString('Class: <del>wide</del>', $html);
        self::assertStringNotContainsString('Empty', $html);
    }

    public function testAComponentOfTheSiteIsNamedAndToldInWords(): void
    {
        $before = "{{ svg('sun', {'items': [{'title': 'Alps', 'n': 1}]}) }}\n\n{{ tel('01 02') }}";
        $after = "{{ svg('sun', {'items': [{'title': 'Jura', 'n': 1}]}) }}\n\n{{ tel('01 02') }}\n\n{{ svg('moon') }}";
        $html = $this->render($before, $after);
        self::assertStringContainsString('Component “svg” <small>Changed</small>', $html);
        self::assertStringContainsString('attr › items › 1 › Title: <del>Alps</del> <ins>Jura</ins>', $html);
        self::assertStringContainsString('Component “svg” <small>Added</small>', $html);
        self::assertStringContainsString('name: <ins>moon</ins>', $html);

        $catalogue = self::getContainer()->get('translator')->getCatalogue('en');
        $catalogue->set('versionComponentSvg', 'Icon');
        $catalogue->set('versionSettingItems', 'Places');
        $html = $this->render($before, $after);
        self::assertStringContainsString('Icon <small>Changed</small>', $html);
        self::assertStringContainsString('attr › Places › 1 › Title: <del>Alps</del>', $html);
        self::assertStringNotContainsString('svg', $html);
    }

    #[DataProvider('codeBehindText')]
    public function testCodeChangingBehindTheTextIsTold(string $before, string $after, ?string $label, string $code = ''): void
    {
        $block = $this->blocks($this->compare(['mainContent' => $before], ['mainContent' => $after]))[0];

        self::assertFalse($block['source'], $block['html']);
        self::assertSame($label, $block['code']['label'] ?? null);
        self::assertStringContainsString($code, html_entity_decode($block['code']['html'] ?? ''));
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string|null, 3?: string}> before, after, what is said of the code, what it marks */
    public static function codeBehindText(): iterable
    {
        yield 'raw, its text alone' => ['<div><p>The old door</p></div>', '<div><p>The new door</p></div>', 'versionCodeShow', 'The <del>old</del><ins>new</ins> door</p>'];
        yield 'raw, an attribute' => ['<div><p class="a">The old door</p></div>', '<div><p class="b">The new door</p></div>', 'versionCodeEdited', 'class="<del>a</del><ins>b</ins>"'];
        yield 'raw, past a sign in an attribute' => ['<div><p title="1 > 2">The old door</p></div>', '<div><p title="1 > 3">The new door</p></div>', 'versionCodeEdited'];
        yield 'raw, past a sign in a single quoted attribute' => ["<div><p title='1 > 2'>The old door</p></div>", "<div><p title='1 > 3'>The new door</p></div>", 'versionCodeEdited'];
        yield 'raw, a script over several lines' => ["<div><p>The old door</p><SCRIPT>\ngo(1)\n</SCRIPT></div>", "<div><p>The new door</p><SCRIPT>\ngo(2)\n</SCRIPT></div>", 'versionCodeEdited', 'go(<del>1</del><ins>2</ins>)'];
        yield 'raw, a comment' => ['<div><p>The old door</p><!-- a --></div>', '<div><p>The new door</p><!-- b --></div>', 'versionCodeEdited'];
        yield 'raw, a condition' => ['{% if 1 == 1 %}<p>The old door</p>{% endif %}', '{% if 2 == 2 %}<p>The new door</p>{% endif %}', 'versionCodeEdited'];
        yield 'raw, added' => ['', '<div><p>The door</p></div>', 'versionCodeShow', '<ins><div><p>The door</p></div></ins>'];
        yield 'raw, removed' => ['<div><p>The door</p></div>', '', 'versionCodeShow', '<del><div><p>The door</p></div></del>'];
        yield 'raw, unchanged' => ['<div><p>The door</p></div>', '<div><p>The door</p></div>', null];
        yield 'raw, a style alone' => ['<div><p>The old door</p><style>p { color: red }</style></div>', '<div><p>The new door</p><style>p { color: tan }</style></div>', 'versionCodeEdited', 'color: <del>red</del><ins>tan</ins>'];
        yield 'raw, a Twig comment' => ['<div><p>The old door</p>{# a #}</div>', '<div><p>The new door</p>{# b #}</div>', 'versionCodeEdited'];
        yield 'text, its words alone' => ['The <b class="a">old</b> door', 'The <b class="a">new</b> door', null];
        yield 'text, an attribute' => ['The old <b class="a">door</b>', 'The new <b class="b">door</b>', 'versionCodeEdited', 'class="<del>a</del><ins>b</ins>"'];
        yield 'header, an attribute' => ['## The old <b class="a">door</b>', '## The new <b class="b">door</b>', 'versionCodeEdited'];
        yield 'list, an attribute' => ['- The old <b class="a">door</b>', '- The new <b class="b">door</b>', 'versionCodeEdited'];
        yield 'quote, an attribute' => ['> The old <b class="a">door</b>', '> The new <b class="b">door</b>', 'versionCodeEdited'];
        yield 'table, an attribute' => ["| a |\n| --- |\n| The old <b class=\"a\">door</b> |", "| a |\n| --- |\n| The new <b class=\"b\">door</b> |", 'versionCodeEdited'];
        yield 'notice, an attribute' => ["> [!note]\n> The old <b class=\"a\">door</b>", "> [!note]\n> The new <b class=\"b\">door</b>", 'versionCodeEdited'];
        yield 'text, an expression' => ['The old door, {{ 1 + 1 }}', 'The new door, {{ 1 + 2 }}', 'versionCodeEdited'];
        yield 'text, signs that are no tag' => ['If 1 < 2 the old door > 0', 'If 1 < 2 the new door > 0', null];
        yield 'text, added' => ['', 'The <b class="a">door</b>', null];
        yield 'a component is told by its settings' => ["{{ link('The hut', '/a', {'rel': 'a'}) }}", "{{ link('The pass', '/a', {'rel': 'b'}) }}", null];
    }

    public function testTheCodeOfARawBlockIsOneClickAway(): void
    {
        $html = $this->render('<div><p class="a">The old door</p></div>', '<div><p class="b">The new door</p></div>');

        self::assertStringContainsString('The <del>old</del><ins>new</ins> door', $html);
        self::assertStringContainsString('<summary>This block’s code changes too</summary>', $html);
        self::assertStringContainsString('class=&quot;<del>a</del><ins>b</ins>&quot;', $html);
        self::assertStringNotContainsString('<details class="version-code"', $this->render('The old door', 'The new door'));
        self::assertStringContainsString('<summary>Show this block’s code</summary>', $this->render('<div><p>The old door</p></div>', '<div><p>The new door</p></div>'));
        // A block already shown as code does not repeat it.
        self::assertStringNotContainsString('<details class="version-code"', $this->render('<div><p class="a">The door</p></div>', '<div><p class="b">The door</p></div>'));
    }

    /** @param list<string> $settings */
    #[DataProvider('siteComponents')]
    public function testAComponentOfTheSiteNeverShowsItsCode(string $before, string $after, string $html, array $settings): void
    {
        $block = $this->blocks($this->compare(['mainContent' => $before], ['mainContent' => $after]))[0];

        self::assertSame(MarkdownBlock::COMPONENT, $block['kind']);
        self::assertFalse($block['source'], $block['html']);
        self::assertSame($html, trim(strip_tags($block['html'], '<del><ins>')));
        self::assertSame($settings, array_map(
            static fn (array $setting): string => $setting['label'].': '.$setting['before'].' > '.$setting['after'],
            $block['settings'],
        ));
    }

    /** @return iterable<string, array{string, string, string, list<string>}> before, after, what the page shows, the settings told below */
    public static function siteComponents(): iterable
    {
        $link = static fn (string $anchor, string $path, string $attr = 'a'): string => "{{ link('".$anchor."', '".$path."', {'rel': '".$attr."'}) }}";

        yield 'unchanged with nothing to show' => ["{{ svg('sun') }}", "{{ svg('sun') }}", '', []];
        yield 'added with nothing to show nor to tell' => ['', "{% include '@Pushword/component/pager.html.twig' %}", '', []];
        yield 'what the page shows is not repeated' => [$link('The hut', '/a'), $link('The pass', '/a'), 'The <del>hut</del><ins>pass</ins>', []];
        yield 'a link is not repeated' => [$link('The hut', '/a'), $link('The pass', '/b'), 'The <del>hut</del><ins>pass</ins>', []];
        yield 'what it hides is told beside what it shows' => [$link('The hut', '/a'), $link('The pass', '/a', 'b'), 'The <del>hut</del><ins>pass</ins>', ['attr › rel: a > b']];
        yield 'a word already in the text is told' => [$link('The big hut', '/a'), $link('The big pass', '/a', 'big'), 'The big <del>hut</del><ins>pass</ins>', ['attr › rel: a > big']];
        yield 'what it shows stays when only a hidden value differs' => [$link('The hut', '/a'), $link('The hut', '/a', 'b'), 'The hut', ['attr › rel: a > b']];
        yield 'a value sharing one end with a link is told' => [$link('The hut', '/a', '/a'), $link('The hut', '/b', 'c'), 'The hut', ['attr › rel: /a > c']];
        yield 'the end of a word is not the word' => [$link('The hut', '/a', 'The'), $link('A smart hut', '/a', 'art'), '<del>The</del><ins>A smart</ins> hut', ['attr › rel: The > art']];
        yield 'a value taken out' => ["{{ tel('0102', 'red') }}", "{{ tel('0102') }}", '0102', ['versionSettingClass: red > ']];
    }

    private function render(string $before, string $after): string
    {
        $changes = $this->compare(['mainContent' => $before], ['mainContent' => $after]);
        $twig = self::getContainer()->get(Environment::class);

        return self::getContainer()->get(LocaleSwitcher::class)->runWithLocale('en', static fn (): string => $twig->render(
            '@PushwordVersion/_changes.html.twig',
            ['changes' => $changes, 'first' => false, 'restorable' => false],
        ));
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
