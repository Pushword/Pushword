<?php

declare(strict_types=1);

namespace Pushword\Version\Tests\Compare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Version\Compare\BlockSettings;
use Pushword\Version\Compare\MarkdownBlock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

#[Group('integration')]
final class BlockSettingsTest extends KernelTestCase
{
    /** @param array<string, string> $settings */
    #[DataProvider('blocks')]
    public function testRead(string $markdown, array $settings, string $rest): void
    {
        $reader = new BlockSettings(self::getContainer()->get(Environment::class));

        self::assertSame(['settings' => $settings, 'rest' => $rest], $reader->read(MarkdownBlock::split($markdown)[0] ?? null));
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function blocks(): iterable
    {
        yield 'nothing' => ['', [], ''];
        yield 'text' => ['Some text', [], 'Some text'];
        yield 'attributes' => ["{#top .wide .red data-x=\"a b\"}\nText", ['versionSettingAnchor' => 'top', 'versionSettingClass' => 'wide red', 'data-x' => 'a b'], 'Text'];
        yield 'class above and inside a component' => [
            "{.wide}\n{{ pages_list('kw', 3, wrapperClass: 'red') }}",
            ['versionSettingSearch' => 'kw', 'versionSettingMax' => '3', 'versionSettingClass' => 'wide red'],
            '',
        ];
        yield 'argument named on its own' => ["{{ attaches('T', '/a.pdf', id: 'x') }}", ['versionSettingTitle' => 'T', 'versionSettingFile' => '/a.pdf', 'versionSettingAnchor' => 'x'], ''];
        yield 'what a component lists is no setting' => ["{{ gallery({'1.jpg': 'a'}, clickable: false) }}", ['versionSettingClickable' => '✗'], '{"images":{"1.jpg":"a"}}'];
        yield 'parameters of a snippet' => ["{{ snippet('promo', {'rate': 10, 'tags': ['a']}) }}", ['versionKindSnippet' => 'promo', 'rate' => '10'], '[{"tags":["a"]}]'];
        yield 'an argument only the page knows' => ["{{ attaches(page.title, '/a.pdf') }}", [], "{{ attaches(page.title, '/a.pdf') }}"];
        yield 'a component the editor has no tool for keeps its name' => ["{{ encrypt('/a') }}", ['path' => '/a'], 'encrypt'];
        yield 'a list only the page knows' => ["{{ gallery({'1.jpg': page.title}) }}", [], "{{ gallery({'1.jpg': page.title}) }}"];
        yield 'a list named by the page' => ["{{ gallery({(page.title): 'a'}) }}", [], "{{ gallery({(page.title): 'a'}) }}"];
        yield 'diagram without a body' => ['```mermaid', ['versionSettingLanguage' => 'mermaid'], ''];
        yield 'a filtered call' => ["{{ snippet('a')|upper }}", [], "{{ snippet('a')|upper }}"];
        yield 'a call Twig cannot parse' => ["{{ snippet('a' }}", [], "{{ snippet('a' }}"];
        yield 'unknown function' => ["{{ unknown_function('a') }}", [], "{{ unknown_function('a') }}"];
        yield 'code' => ["```php\necho 1;\n```", ['versionSettingLanguage' => 'php'], "echo 1;\n```"];
        yield 'code without a language' => ["```\necho 1;\n```", [], "echo 1;\n```"];
        yield 'table' => ["| a | b |\n| --- | --- |\n| 1 | 2 |", [], "| a | b |\n| 1 | 2 |"];
        yield 'table with aligned columns' => ["| a | b | c | d |\n|:---|:---:|---:|---|\n| 1 | 2 | 3 | 4 |", ['versionSettingColumns' => '← ↔ →'], "| a | b | c | d |\n| 1 | 2 | 3 | 4 |"];
        yield 'group' => ['<div id="a" class="b c">', ['versionSettingAnchor' => 'a', 'versionSettingClass' => 'b c'], ''];
        yield 'group end' => ['</div>', [], ''];
        yield 'collapsible group' => ["{{ startShowMore('a', 'b') }}", ['versionSettingAnchor' => 'a', 'versionSettingClass' => 'b'], ''];
        yield 'notice' => ["> [!note] Title\n> Text", ['versionSettingLevel' => 'note'], " Title\n> Text"];
        yield 'delimiter' => ['---', [], ''];
    }
}
