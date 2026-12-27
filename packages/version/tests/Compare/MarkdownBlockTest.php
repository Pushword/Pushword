<?php

declare(strict_types=1);

namespace Pushword\Version\Tests\Compare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Version\Compare\MarkdownBlock;

final class MarkdownBlockTest extends TestCase
{
    /** @param list<string> $expected */
    #[DataProvider('bodies')]
    public function testBlocksAreCutWhereTheBlockEditorCutsThem(string $markdown, array $expected): void
    {
        self::assertSame($expected, array_column(MarkdownBlock::split($markdown), 'text'));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function bodies(): iterable
    {
        yield 'nothing' => ['', []];
        yield 'blank lines only' => ["\n \n\n", []];
        yield 'spaces on the first line' => ["  \n\none", ['one']];
        yield 'paragraphs' => ["one\n\ntwo\n \n\nthree\n", ['one', 'two', 'three']];
        yield 'windows line breaks' => ["one\r\nstill one\r\n\r\ntwo", ["one\nstill one", 'two']];
        yield 'backtick fence' => ["```php\na\n\nb\n```\n\nafter", ["```php\na\n\nb\n```", 'after']];
        yield 'tilde fence holding backticks' => ["~~~\na\n\n```\n\nb\n~~~\n\nafter", ["~~~\na\n\n```\n\nb\n~~~", 'after']];
        yield 'shorter fence does not close' => ["````\na\n\n```\n\nb\n````\n\nafter", ["````\na\n\n```\n\nb\n````", 'after']];
        yield 'fence with an info string does not close' => ["```\na\n\n``` php\n\nb\n```\n\nafter", ["```\na\n\n``` php\n\nb\n```", 'after']];
        yield 'two fences' => ["```\na\n\nb\n```\n\n```\nc\n\nd\n```", ["```\na\n\nb\n```", "```\nc\n\nd\n```"]];
        yield 'fence never closed' => ["```\na\n\nb", ["```\na\n\nb"]];
        yield 'inline code is no fence' => ["```a``` b\n\nafter", ['```a``` b', 'after']];
        yield 'indented code is no fence' => ["    ```\n\nafter", ['    ```', 'after']];
        yield 'list item over several paragraphs' => ["- one\n\n  still one\n\nafter", ["- one\n\n  still one", 'after']];
        yield 'numbered item over several paragraphs' => ["1. one\n\n   still one\n\n  after", ["1. one\n\n   still one", '  after']];
        yield 'attributes above a list item' => ["{#anchor}\n- one\n\n  still one", ["{#anchor}\n- one\n\n  still one"]];
        yield 'fence closed with trailing spaces' => ["```\na\n\nb\n```  \n\nafter", ["```\na\n\nb\n```  ", 'after']];
        yield 'fence after a blank line' => ["a\n\n```\nb\n\nc\n```", ['a', "```\nb\n\nc\n```"]];
        yield 'list item after a paragraph' => ["intro\n\n- one\n\n  still one\n\nafter", ['intro', "- one\n\n  still one", 'after']];
        yield 'dash inside a sentence' => ["one - two\n\n           three", ['one - two', '           three']];
        yield 'loose list' => ["- one\n\n- two", ['- one', '- two']];
    }

    public function testABlockKnowsTheBytesItCoversInItsSource(): void
    {
        $markdown = "\n\nété\r\nchaud\r\n\r\nhiver\n";

        foreach (MarkdownBlock::split($markdown) as $block) {
            self::assertSame($block->text, str_replace("\r\n", "\n", substr($markdown, $block->start, $block->end - $block->start)));
        }

        self::assertSame([2, 18], array_column(MarkdownBlock::split($markdown), 'start'));
    }

    #[DataProvider('kinds')]
    public function testKind(string $markdown, string $expected): void
    {
        self::assertSame($expected, MarkdownBlock::split($markdown)[0]->kind());
    }

    /** @return iterable<string, array{string, string}> */
    public static function kinds(): iterable
    {
        yield 'paragraph' => ['Some text', 'paragraph'];
        yield 'heading' => ['## Title', 'header'];
        yield 'heading under its attributes' => ["{#anchor}\n## Title", 'header'];
        yield 'list' => ['- item', 'list'];
        yield 'quote' => ['> quote', 'quote'];
        yield 'table' => ["| a | b |\n| --- | --- |\n| 1 | 2 |", 'table'];
        yield 'code' => ["```\ncode\n```", 'code'];
        yield 'image' => ['![alt](/media/1.jpg)', 'image'];
        yield 'image under its attributes' => ["{.wide}\n![alt](/media/1.jpg)", 'image'];
        yield 'gallery' => ["{{ gallery({'1.jpg': 'alt'}) }}", 'gallery'];
        yield 'gallery named in a sentence' => ["Write {{ gallery('a') }} here", 'paragraph'];
        yield 'attachment' => ["{{ attaches('T', '/media/a.pdf', '1200' ) }}", 'attaches'];
        yield 'snippet under its attributes' => ["{#promo}\n{{ snippet('promo') }}", 'snippet'];
        yield 'component over several lines' => ["{{ card_list([\n  {}\n]) }}", 'cardList'];
        yield 'component of the site' => ["{{ weather('Chamonix') }}", 'component'];
        yield 'component that only starts alike' => ["{{ video_wall('a') }}", 'component'];
        yield 'included template' => ["{% include 'page/_faq.html.twig' %}", 'component'];
        yield 'logic of the site' => ["{% if page.slug %}\nText\n{% endif %}", 'raw'];
        yield 'note' => ['{# To check #}', 'note'];
        yield 'note as HTML' => ["<!-- To\ncheck -->", 'note'];
        yield 'text between two notes' => ['<!-- a --> text <!-- b -->', 'raw'];
        yield 'linked image' => ['[![alt](/1.jpg)](/a){target="_blank"}', 'image'];
        yield 'obfuscated linked image' => ['#[![alt](/1.jpg)](/a)', 'image'];
        yield 'image followed by text' => ['![alt](/1.jpg) and more', 'paragraph'];
        yield 'notice' => ["> [!note] Title\n> text", 'notice'];
        yield 'quiz' => ["{% quiz %}\n{}\n{% endquiz %}", 'quiz'];
        yield 'quiz as a function' => ["{{ quiz('{}') }}", 'quiz'];
        yield 'diagram' => ["```mermaid\nflowchart LR\n```", 'diagram'];
        yield 'delimiter' => ['<!--break-->', 'delimiter'];
        yield 'delimiter as a rule' => ['---', 'delimiter'];
        yield 'group' => ['<div id="a" class="b c">', 'groupStart'];
        yield 'group without settings' => ['<div>', 'groupStart'];
        yield 'group end' => ['</div>', 'groupEnd'];
        yield 'hand written div' => ['<div style="color:red">', 'raw'];
        yield 'collapsible group' => ["{{ startShowMore('a') }}", 'groupStart'];
        yield 'collapsible group end' => ['{{ endShowMore() }}', 'groupEnd'];
        yield 'collapsible group as a comment' => ['<!--start-show-more-->', 'groupStart'];
        yield 'collapsible group end as a comment' => ['<!--end-show-more-->', 'groupEnd'];
    }

    #[DataProvider('components')]
    public function testComponent(string $markdown, ?string $expected): void
    {
        self::assertSame($expected, MarkdownBlock::split($markdown)[0]->component());
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function components(): iterable
    {
        yield 'function' => ["{{ weather('Chamonix') }}", 'weather'];
        yield 'function over several lines' => ["{{- weather(\n  days: [1, 2]\n) -}}", 'weather'];
        yield 'function under its attributes' => ["{#sky}\n{{ weather() }}", 'weather'];
        yield 'function under comments' => ["{# one #}\n{# two #}\n{{ weather() }}", 'weather'];
        yield 'tool of the editor' => ["{{ gallery({'1.jpg': 'a'}) }}", null];
        yield 'template' => ["{% include 'page/_faq.html.twig' %}", 'faq'];
        yield 'template of the theme' => ["{% include view('/component/newsletterCta.html.twig') with { a: 1 } only %}", 'newsletterCta'];
        yield 'template named like a tool' => ["{% include 'gallery.html.twig' %}", 'gallery'];
        yield 'template included as a function' => ['{{ include(view("/component/carbon/scope.html.twig"), {"a": {"b": 1}}) }}', 'scope'];
        yield 'two templates' => ["{% include 'a.html.twig' %} and {% include 'b.html.twig' %}", null];
        yield 'call followed by text' => ['{{ weather() }} today', null];
        yield 'call preceded by text' => ['Today {{ weather() }}', null];
        yield 'function between its attributes and a blank line, with trailing spaces' => ["{#sky}\n{{ weather() }}  \n\nafter", 'weather'];
        yield 'function with windows line breaks' => ["{#sky}\r\n{{ weather(\r\n  7\r\n) }}\r\n\r\nafter", 'weather'];
        yield 'function with trailing spaces' => ["{{ weather() }}  \n\nafter", 'weather'];
        yield 'text' => ['Some text', null];
    }
}
