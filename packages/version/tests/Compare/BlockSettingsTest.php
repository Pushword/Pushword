<?php

declare(strict_types=1);

namespace Pushword\Version\Tests\Compare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Version\Compare\BlockSettings;
use Pushword\Version\Compare\MarkdownBlock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

#[Group('integration')]
final class BlockSettingsTest extends KernelTestCase
{
    /** @param array<string, string|array<array-key, mixed>> $settings */
    #[DataProvider('blocks')]
    public function testRead(string $markdown, array $settings, string $rest): void
    {
        $reader = new BlockSettings(self::getContainer()->get(Environment::class));

        self::assertSame(['settings' => $settings, 'rest' => $rest], $reader->read(MarkdownBlock::split($markdown)[0] ?? null));
    }

    /** @param array<array-key, string> $settings */
    #[DataProvider('siteFunctions')]
    public function testArgumentsAreNamedAfterTheParametersOfASiteFunction(TwigFunction $function, array $settings): void
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addFunction($function);

        self::assertSame(
            ['settings' => $settings, 'rest' => 'weather'],
            new BlockSettings($twig)->read(MarkdownBlock::split("{{ weather('Chamonix', 3) }}")[0]),
        );
    }

    /** @return iterable<string, array{TwigFunction, array<array-key, string>}> */
    public static function siteFunctions(): iterable
    {
        $named = ['place' => 'Chamonix', 'days' => '3'];
        $service = new class {
            public function __invoke(string $place, int $days): string
            {
                return $place.$days;
            }
        };

        yield 'closure' => [new TwigFunction('weather', static fn (string $place, int $days): string => $place.$days), $named];
        yield 'invokable service' => [new TwigFunction('weather', $service), $named];
        yield 'what Twig passes by itself is skipped' => [
            new TwigFunction('weather', static fn (Environment $twig, array $context, string $place, int $days): string => $place.$days, ['needs_environment' => true, 'needs_context' => true]),
            $named,
        ];
        yield 'nothing to read the names from' => [new TwigFunction('weather'), ['0' => 'Chamonix', '1' => '3']];
    }

    /** @return iterable<string, array{string, array<string, string|array<array-key, mixed>>, string}> */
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
        yield 'parameters of a snippet' => ["{{ snippet('promo', {'rate': 10, 'tags': ['a']}) }}", ['versionKindSnippet' => 'promo', 'rate' => '10', 'tags' => ['a']], ''];
        yield 'an argument only the page knows stays as written' => [
            "{{ attaches(page.title ~ ' (map, \\'big\\')', '/a.pdf', id: anchor(['a', 'b'])) }}",
            ['versionSettingTitle' => "page.title ~ ' (map, \\'big\\')'", 'versionSettingFile' => '/a.pdf', 'versionSettingAnchor' => "anchor(['a', 'b'])"],
            '',
        ];
        yield 'an argument named the former way' => ['{{ attaches(title = page.title, url = "/a.pdf",) }}', ['versionSettingTitle' => 'page.title', 'versionSettingFile' => '/a.pdf'], ''];
        yield 'a call over several lines' => ["{{ attaches(\n  'T',\n  '/a.pdf'\n) }}", ['versionSettingTitle' => 'T', 'versionSettingFile' => '/a.pdf'], ''];
        yield 'a trailing comma on its own line' => ["{{ attaches(\n  page.title,\n  '/a.pdf',\n) }}", ['versionSettingTitle' => 'page.title', 'versionSettingFile' => '/a.pdf'], ''];
        yield 'commas inside what only the page knows' => [
            "{{ attaches(max(page.id, min([2, 3])), '/a.pdf', id: [page.id, 'b']) }}",
            ['versionSettingTitle' => 'max(page.id, min([2, 3]))', 'versionSettingFile' => '/a.pdf', 'versionSettingAnchor' => "[page.id, 'b']"],
            '',
        ];
        yield 'a component the editor has no tool for keeps its name' => ["{{ encrypt('/a') }}", ['path' => '/a'], 'encrypt'];
        yield 'a list only the page knows' => ["{{ gallery({'1.jpg': page.title}) }}", ['images' => "{'1.jpg': page.title}"], ''];
        yield 'a list named by the page' => ["{{ gallery({(page.title): 'a'}) }}", ['images' => "{(page.title): 'a'}"], ''];
        yield 'what a site component lists' => [
            "{{ svg('sun', {'data-points': [{'lat': -2.5, 'open': true}], 'n': -3}) }}",
            ['name' => 'sun', 'attr' => ['data-points' => [['lat' => -2.5, 'open' => true]], 'n' => -3]],
            'svg',
        ];
        yield 'the opposite of what only the page knows' => ['{{ svg(-page.id, {}) }}', ['name' => '-page.id'], 'svg'];
        yield 'component under a comment' => ["{# Why #}\n{# not #}\n{{ encrypt('/a') }}", ['path' => '/a'], 'encrypt'];
        yield 'included template' => [
            "{% include view('/component/newsletter.html.twig') with { title: 'News, weekly', 'source': page.slug } only %}",
            ['versionSettingTitle' => 'News, weekly', 'source' => 'page.slug'],
            "view'/component/newsletter.html.twig'only",
        ];
        yield 'template included without anything' => ["{% include 'page/_faq.html.twig' %}", [], "'page/_faq.html.twig'"];
        yield 'template included as a function' => ['{{ include(view("/a.html.twig"), {"unit": "kg", "rows": [{"n": 1.4}]}) }}', ['unit' => 'kg', 'rows' => [['n' => 1.4]]], 'view"/a.html.twig"'];
        yield 'template given what the page holds' => ["{% include 'a.html.twig' with page.data %}", [], "'a.html.twig'withpage.data"];
        yield 'template given what Twig cannot parse' => ["{% include 'a.html.twig' with {a: } %}", [], "{% include 'a.html.twig' with {a: } %}"];
        yield 'variable named by the page' => ["{% include 'a.html.twig' with {(page.slug): 'b'} %}", [], "{% include 'a.html.twig' with {(page.slug): 'b'} %}"];
        yield 'HTML' => ['<details id="faq" class="wide" open><summary>Why?</summary>', ['versionSettingAnchor' => 'faq', 'versionSettingClass' => 'wide', 'open' => '✓'], '<details><summary>Why?</summary>'];
        yield 'HTML over several lines' => [
            "<details\n  id=\"faq\"\n  open>\n<summary>Why?</summary>",
            ['versionSettingAnchor' => 'faq', 'open' => '✓'],
            "<details>\n<summary>Why?</summary>",
        ];
        yield 'HTML with an uppercase tag' => ['<SECTION id="a">Text', ['versionSettingAnchor' => 'a'], '<SECTION>Text'];
        yield 'HTML without attributes' => ['<section><p class="a">Text</p></section>', [], '<section><p class="a">Text</p></section>'];
        yield 'diagram without a body' => ['```mermaid', ['versionSettingLanguage' => 'mermaid'], ''];
        yield 'a filtered call' => ["{{ snippet('a')|upper }}", [], "{{ snippet('a')|upper }}"];
        yield 'a call Twig cannot parse' => ["{{ snippet('a' }}", [], "{{ snippet('a' }}"];
        yield 'unknown function' => ["{{ unknown_function('a') }}", [], "{{ unknown_function('a') }}"];
        yield 'code' => ["```php\necho 1;\n```", ['versionSettingLanguage' => 'php'], "echo 1;\n```"];
        yield 'code without a language' => ["```\necho 1;\n```", [], "echo 1;\n```"];
        yield 'table' => ["| a | b |\n| --- | --- |\n| 1 | 2 |", [], "| a | b |\n| 1 | 2 |"];
        yield 'table with spaced rules' => ["| a | b |\n| :--- | ---: |\n| 1 | 2 |", ['versionSettingColumns' => '← →'], "| a | b |\n| 1 | 2 |"];
        yield 'table with aligned columns' => ["| a | b | c | d |\n|:---|:---:|---:|---|\n| 1 | 2 | 3 | 4 |", ['versionSettingColumns' => '← ↔ →'], "| a | b | c | d |\n| 1 | 2 | 3 | 4 |"];
        yield 'group' => ['<div id="a" class="b c">', ['versionSettingAnchor' => 'a', 'versionSettingClass' => 'b c'], ''];
        yield 'group end' => ['</div>', [], ''];
        yield 'collapsible group' => ["{{ startShowMore('a', 'b') }}", ['versionSettingAnchor' => 'a', 'versionSettingClass' => 'b'], ''];
        yield 'notice' => ["> [!note] Title\n> Text", ['versionSettingLevel' => 'note'], " Title\n> Text"];
        yield 'delimiter' => ['---', [], ''];
    }
}
