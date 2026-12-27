<?php

declare(strict_types=1);

namespace Pushword\Version\Tests\Compare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Image\License\MediaLicense;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Quiz\Editor\QuizEditorToolProvider;
use Pushword\Snippet\Editor\SnippetEditorToolProvider;
use Pushword\Version\Compare\RevisionComparator;

use function Safe\file_get_contents;
use function Safe\preg_match;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Whoever edits with the block editor never typed any Markdown: each block it
 * inserts is compared by its name, its rendering and its settings, never by code.
 *
 * @phpstan-import-type ComparedBlock from RevisionComparator
 */
#[Group('integration')]
final class EditorBlocksTest extends KernelTestCase
{
    /** Registered beside the blocks: they edit the text or the settings of one. */
    private const array INLINE_TOOLS_AND_TUNES = ['inline-code', 'marker', 'bold', 'italic', 'small', 'link', 'underline', 'Strikethrough', 'linkTune', 'clickableTune', 'anchor', 'class', 'textAlign'];

    /** A tool added to the editor needs its edits below, and its name in MarkdownBlock. */
    public function testEveryBlockOfTheEditorIsCovered(): void
    {
        $widget = file_get_contents(\dirname(__DIR__, 3).'/admin-block-editor/src/templates/editorjs_widget.html.twig');
        self::assertSame(1, preg_match('/^    tools: \{$(.*?)^    \}/ms', $widget, $tools));
        $names = [];
        foreach (explode("\n", $tools[1] ?? '') as $line) {
            if (1 === preg_match('/^ {8}"?([\w-]+)"?: \{$/', $line, $name)) {
                $names[] = $name[1] ?? '';
            }
        }

        $registered = [
            ...array_diff($names, self::INLINE_TOOLS_AND_TUNES),
            ...array_keys(self::getContainer()->get(QuizEditorToolProvider::class)->getToolsConfig('localhost.dev')),
            ...array_keys(self::getContainer()->get(SnippetEditorToolProvider::class)->getToolsConfig('localhost.dev')),
        ];
        $covered = [];
        foreach (self::edits() as [$tool]) {
            $covered[] = $tool;
        }

        self::assertGreaterThan(15, \count($registered));
        self::assertEqualsCanonicalizing($registered, array_values(array_unique($covered)));
    }

    /** @param list<string> $expected what the reader is told, beside the name of the block */
    #[DataProvider('edits')]
    public function testAnEditIsToldWithoutCode(string $tool, string $kind, string $before, string $after, array $expected): void
    {
        $block = $this->compare($before, $after);

        self::assertSame($kind, $block['kind']);
        self::assertFalse($block['source'], $tool.' is shown as code: '.$block['html']);
        $told = [$block['html']];
        foreach ($block['settings'] as $setting) {
            $told[] = $setting['label'].': '.$setting['before'].' > '.$setting['after'];
            $this->assertIsTranslated($setting['label']);
        }

        foreach ([...$block['captions'], ...$block['links']] as $edit) {
            $told[] = $edit['before'].' > '.$edit['after'];
        }

        foreach ($expected as $text) {
            self::assertStringContainsString($text, implode("\n", $told));
        }

        $this->assertIsTranslated($block['label']);
    }

    /** @return iterable<string, array{string, string, string, string, list<string>}> tool, kind, before, after, what is told */
    public static function edits(): iterable
    {
        $edited = '<del>old</del><ins>new</ins>';

        yield 'paragraph' => ['paragraph', 'paragraph', 'The old blue door', 'The new blue door', [$edited]];
        yield 'alignment' => ['paragraph', 'paragraph', 'The door', "{.text-center}\nThe door", ['versionSettingClass:  > text-center']];
        yield 'link in a new tab' => ['paragraph', 'paragraph', 'See [this](https://a.tld)', 'See [this](https://a.tld){target="_blank"}', ['https://a.tld > https://a.tld {newTab}']];
        yield 'link obfuscated' => ['paragraph', 'paragraph', 'See [this](https://a.tld)', 'See #[this](https://a.tld)', ['https://a.tld > https://a.tld {obfuscated}']];
        yield 'header' => ['header', 'header', '## The old door', '## The new door', [$edited]];
        yield 'header anchor' => ['header', 'header', "{#old}\n## The door", "{#new}\n## The door", ['versionSettingAnchor: old > new']];
        yield 'list' => ['list', 'list', "- a bag\n- the old rope", "- a bag\n- the new rope", [$edited]];
        yield 'image text' => ['image', 'image', '![The old hut](1.jpg)', '![The new hut](1.jpg)', ['The old hut > The new hut']];
        yield 'image link' => ['image', 'image', '[![The hut](1.jpg)](/old)', '[![The hut](1.jpg)](/new)', ['/old > /new']];
        yield 'image given a link' => ['image', 'image', '![The hut](1.jpg)', '[![The hut](1.jpg)](/new)', [' > /new']];
        yield 'gallery' => ['gallery', 'gallery', '{{ gallery({"1.jpg":"a","2.jpg":"b"}) }}', '{{ gallery({"1.jpg":"a","3.jpg":"b"}) }}', ['2.jpg', '3.jpg', '<ins>']];
        yield 'gallery clickable' => ['gallery', 'gallery', '{{ gallery({"1.jpg":"a","2.jpg":"b"}) }}', '{{ gallery({"1.jpg":"a","2.jpg":"b"}, clickable: false) }}', ['versionSettingClickable:  > ✗']];
        yield 'video' => ['embed', 'video', "{{ video('https://youtu.be/aaaaaaaaaaa', '1.jpg', 'The pass') }}", "{{ video('https://youtu.be/bbbbbbbbbbb', '1.jpg', 'The pass') }}", ['versionSettingAddress: https://youtu.be/aaaaaaaaaaa > https://youtu.be/bbbbbbbbbbb']];
        yield 'delimiter' => ['delimiter', 'delimiter', '', '<!--break-->', ['<ins>']];
        yield 'group' => ['groupStart', 'groupStart', '<div id="a" class="old">', '<div id="a" class="new">', ['versionSettingClass: old > new']];
        yield 'collapsible group' => ['groupStart', 'groupStart', "{{ startShowMore('old') }}", "{{ startShowMore('new') }}", ['versionSettingAnchor: old > new']];
        yield 'group end' => ['groupEnd', 'groupEnd', '', '</div>', []];
        yield 'notice' => ['notice', 'notice', "> [!note] Good to know\n> The old door", "> [!note] Good to know\n> The new door", [$edited]];
        yield 'notice level' => ['notice', 'notice', "> [!note] Good to know\n> The door", "> [!warning] Good to know\n> The door", ['versionSettingLevel: note > warning']];
        yield 'notice level and text' => ['notice', 'notice', "> [!note] Good to know\n> The old door", "> [!warning] Good to know\n> The new door", [$edited, 'versionSettingLevel: note > warning']];
        yield 'quote' => ['quote', 'quote', "> The old door\n> — <cite>Zoe</cite>", "> The new door\n> — <cite>Zoe</cite>", [$edited]];
        yield 'table' => ['table', 'table', "| a | b |\n| --- | --- |\n| 1 | old |", "| a | b |\n| --- | --- |\n| 1 | new |", [$edited]];
        yield 'table alignment' => ['table', 'table', "| a | b |\n| --- | --- |\n| 1 | 2 |", "| a | b |\n| --- | ---: |\n| 1 | 2 |", ['versionSettingColumns:  > – →']];
        yield 'attached file' => ['attaches', 'attaches', "{{ attaches('Map', '/media/old.pdf', '1200' ) }}", "{{ attaches('Map', '/media/new.pdf', '1200' ) }}", ['versionSettingFile: /media/old.pdf > /media/new.pdf']];
        yield 'pages to list' => ['pages_list', 'pagesList', "{{ pages_list('type:old', '9', 'publishedAt,weight', 'list') }}", "{{ pages_list('type:new', '9', 'publishedAt,weight', 'list') }}", ['versionSettingSearch: type:old > type:new']];
        yield 'cards' => ['card_list', 'cardList', '{{ card_list([{"title":"The old hut","link":"/hut"}]) }}', '{{ card_list([{"title":"The new hut","link":"/hut"}]) }}', ['<del><a>old</a></del><ins><a>new</a></ins>']];
        yield 'code' => ['codeBlock', 'code', "```php\necho 'old';\n```", "```php\necho 'new';\n```", ['old', 'new', '<ins>']];
        yield 'code language' => ['codeBlock', 'code', "```php\necho 1;\n```", "```js\necho 1;\n```", ['versionSettingLanguage: php > js']];
        yield 'diagram' => ['codeBlock', 'diagram', "```mermaid\nflowchart LR\nA[old]\n```", "```mermaid\nflowchart LR\nA[new]\n```", ['old', 'new', '<ins>']];
        yield 'pages to list beside what only the page knows' => ['pages_list', 'pagesList', "{{ pages_list('type:old', '9', page.locale) }}", "{{ pages_list('type:new', '9', page.locale) }}", ['versionSettingSearch: type:old > type:new']];
        yield 'raw attributes and text' => ['raw', 'raw', '<section id="old"><p>The old door</p></section>', '<section id="new"><p>The new door</p></section>', [$edited, 'versionSettingAnchor: old > new']];
        yield 'raw' => ['raw', 'raw', '<section><p>The old door</p></section>', '<section><p>The new door</p></section>', [$edited]];
        yield 'quiz question' => ['quiz', 'quiz', self::quiz('Is the old door open?', true), self::quiz('Is the new door open?', true), [$edited]];
        yield 'quiz right answer' => ['quiz', 'quiz', self::quiz('Is it open?', true), self::quiz('Is it open?', false), ['<del>☑ </del>Yes', '<ins>☑ </ins>No']];
        yield 'snippet' => ['snippet', 'snippet', "{{ snippet('missing', {'discount': 'old'}) }}", "{{ snippet('missing', {'discount': 'new'}) }}", ['discount: old > new']];
    }

    public function testAnUnchangedOrAddedGroupIsNamedWithoutItsCode(): void
    {
        $unchanged = $this->compare('<div class="wide">', '<div class="wide">');
        self::assertSame(['', false, []], [$unchanged['html'], $unchanged['source'], $unchanged['settings']]);

        $added = $this->compare('', '<div class="wide">');
        self::assertSame(['added', '', false], [$added['type'], $added['html'], $added['source']]);
        self::assertSame([['label' => 'versionSettingClass', 'before' => '', 'after' => 'wide']], $added['settings']);
    }

    public function testAnUnchangedBlockWithNothingToShowIsOnlyNamedUnlessItIsCode(): void
    {
        $list = $this->compare("{{ pages_list('type:nothing') }}", "{{ pages_list('type:nothing') }}");
        self::assertSame(['pagesList', '', false], [$list['kind'], $list['html'], $list['source']]);

        $comment = $this->compare('{# a note #}', '{# a note #}');
        self::assertSame(['note', '<pre>{# a note #}</pre>', true], [$comment['kind'], $comment['html'], $comment['source']]);
    }

    public function testASettingNamedLikeAWordOfTheTextIsStillTold(): void
    {
        $block = $this->compare('The old wide door', "{.wide}\nThe new wide door");

        self::assertStringContainsString('<ins>new</ins>', $block['html']);
        self::assertSame([['label' => 'versionSettingClass', 'before' => '', 'after' => 'wide']], $block['settings']);
    }

    public function testASettingTheRenderingShowsIsNotRepeated(): void
    {
        $attachment = $this->compare("{{ attaches('Old map', '/media/a.pdf', '1200') }}", "{{ attaches('New map', '/media/b.pdf', '1200') }}");
        self::assertSame(['versionSettingFile'], array_column($attachment['settings'], 'label'));

        $video = $this->compare("{{ video('https://youtu.be/aaaaaaaaaaa', '1.jpg', 'Old') }}", "{{ video('https://youtu.be/aaaaaaaaaaa', '1.jpg', 'New') }}");
        self::assertSame(['versionSettingAlternativeText'], array_column($video['settings'], 'label'));
        self::assertSame([], $video['captions']);
    }

    /** The licence of an image repeats its text in a script nobody reads. */
    public function testASettingOnlyAScriptRepeatsIsTold(): void
    {
        $image = self::getContainer()->get(MediaRepository::class)->findOneBy(['fileName' => '1.jpg']);
        self::assertInstanceOf(Media::class, $image);
        // Read back from the same entity manager, so nothing has to be saved.
        $image->setCustomProperty(MediaLicense::CREDIT_TEXT, 'Example');
        $image->setCustomProperty(MediaLicense::LICENSE, 'https://example.test/terms');

        $video = $this->compare("{{ video('https://youtu.be/aaaaaaaaaaa', '1.jpg', 'Old') }}", "{{ video('https://youtu.be/aaaaaaaaaaa', '1.jpg', 'New') }}");

        self::assertSame(['versionSettingAlternativeText'], array_column($video['settings'], 'label'));
    }

    /** Settings alone never hide that something else changed out of sight. */
    public function testAnEditTheSettingsDoNotTellFallsBackToTheCode(): void
    {
        $block = $this->compare(
            "{{ pages_list('type:old', '9')|raw }}",
            "{{ pages_list('type:new', '9')|raw }}",
        );

        self::assertTrue($block['source']);
        self::assertStringContainsString('type:<del>old</del><ins>new</ins>', $block['html']);
    }

    private static function quiz(string $question, bool $yes): string
    {
        return "{% quiz %}\n".json_encode(['questions' => [['q' => $question, 'answers' => [
            ['a' => 'Yes'] + ($yes ? ['correct' => true] : []),
            ['a' => 'No'] + ($yes ? [] : ['correct' => true]),
        ]]]], \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR)."\n{% endquiz %}";
    }

    private function assertIsTranslated(string $label): void
    {
        if (! str_starts_with($label, 'version')) {
            return;
        }

        $translator = self::getContainer()->get('translator');
        foreach (['en', 'fr'] as $locale) {
            self::assertTrue($translator->getCatalogue($locale)->defines($label), $label.' has no '.$locale.' translation');
        }
    }

    /** @return ComparedBlock */
    private function compare(string $before, string $after): array
    {
        $page = new Page(false);
        $page->host = 'localhost.dev';
        $page->slug = 'compared';
        $page->locale = 'en';
        $changes = self::getContainer()->get(RevisionComparator::class)
            ->compare($page, ['mainContent' => 'Body'], ['mainContent' => $before, 'x' => 'a'], ['mainContent' => $after, 'x' => 'b']);

        $blocks = array_merge(...array_column($changes['sections'], 'blocks'));
        self::assertCount(1, $blocks);

        return $blocks[0];
    }
}
