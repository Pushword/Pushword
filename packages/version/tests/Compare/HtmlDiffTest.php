<?php

declare(strict_types=1);

namespace Pushword\Version\Tests\Compare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Service\LinkProvider;
use Pushword\Version\Compare\HtmlDiff;

final class HtmlDiffTest extends TestCase
{
    #[DataProvider('renderings')]
    public function testWhatAReaderSeesChangeIsMarked(string $before, string $after, string $expected): void
    {
        $diff = new HtmlDiff($before, $after);

        self::assertSame($expected, $diff->html);
        self::assertTrue($diff->changed);
        self::assertTrue($diff->visible);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function renderings(): iterable
    {
        yield 'one word' => ['<p>the old door</p>', '<p>the new door</p>', '<p>the <del>old</del><ins>new</ins> door</p>'];
        yield 'accented word is one word' => ['<p>un été</p>', '<p>un étang</p>', '<p>un <del>été</del><ins>étang</ins></p>'];
        yield 'rewritten passage is not shredded on its spaces' => ['<p>go one two now</p>', '<p>go three four now</p>', '<p>go <del>one two</del><ins>three four</ins> now</p>'];
        yield 'two words apart' => ['<p>the old door is red now</p>', '<p>the new door is blue now</p>', '<p>the <del>old</del><ins>new</ins> door is <del>red</del><ins>blue</ins> now</p>'];
        yield 'shared punctuation at the start' => ['<p>— one two</p>', '<p>— three</p>', '<p>— <del>one two</del><ins>three</ins></p>'];
        yield 'shared punctuation at the end' => ['<p>one two !</p>', '<p>three !</p>', '<p><del>one two</del><ins>three</ins> !</p>'];
        yield 'word put in bold' => ['<p>a word</p>', '<p>a <b>word</b></p>', '<p>a <del>word</del><ins><strong>word</strong></ins></p>'];
        yield 'added' => ['', '<p>new</p>', '<p><ins>new</ins></p>'];
        yield 'removed' => ['<p>old</p>', '', '<p><del>old</del></p>'];
        yield 'added list item' => ['<ul><li>a</li></ul>', '<ul><li>a</li><li>b</li></ul>', '<ul><li>a</li><li><ins>b</ins></li></ul>'];
        yield 'a cell keeps its column' => ['<table><tr><td>a</td><td>10</td></tr></table>', '<table><tr><td>a</td><td>12</td></tr></table>', '<table><tbody><tr><td>a</td><td><del>10</del><ins>12</ins></td></tr></tbody></table>'];
        yield 'an emptied cell stays' => ['<table><tr><td>a</td><td>10</td></tr></table>', '<table><tr><td>a</td><td></td></tr></table>', '<table><tbody><tr><td>a</td><td><del>10</del></td></tr></tbody></table>'];
        yield 'another heading level' => ['<h2>Title</h2>', '<h3>Title</h3>', '<h2><del>Title</del></h2><h3><ins>Title</ins></h3>'];
        yield 'one paragraph among others' => ['<p>one</p><p>the old door</p><p>two</p><p>three</p>', '<p>one</p><p>the new door</p><p>two</p><p>three</p>', '<p>one</p><p>the <del>old</del><ins>new</ins> door</p><p>two</p><p>three</p>'];
        yield 'two edits apart' => ['<p>the old door</p><p>same</p><p>a red roof</p>', '<p>the new door</p><p>same</p><p>a blue roof</p>', '<p>the <del>old</del><ins>new</ins> door</p><p>same</p><p>a <del>red</del><ins>blue</ins> roof</p>'];
        yield 'a paragraph replaced alone' => ['<p>one</p>', '<p>two</p>', '<p><del>one</del><ins>two</ins></p>'];
        yield 'unrelated paragraphs are not paired' => ['<p>one</p><p>two</p>', '<p>three</p>', '<p><del>one</del></p><p><del>two</del></p><p><ins>three</ins></p>'];
        yield 'similar paragraphs are paired past a new one' => ['<p>the old blue door</p>', '<p>intro</p><p>the new blue door</p>', '<p><ins>intro</ins></p><p>the <del>old</del><ins>new</ins> blue door</p>'];
        yield 'several cells keep their column' => ['<table><tr><td>1</td><td>2</td></tr></table>', '<table><tr><td>3</td><td>4</td></tr></table>', '<table><tbody><tr><td><del>1</del><ins>3</ins></td><td><del>2</del><ins>4</ins></td></tr></tbody></table>'];
        yield 'an edited wide cell stays wide' => ['<table><tr><td colspan="2">10</td></tr></table>', '<table><tr><td colspan="2">12</td></tr></table>', '<table><tbody><tr><td colspan="2"><del>10</del><ins>12</ins></td></tr></tbody></table>'];
        yield 'nested formatting' => ['<p>a</p>', '<p>a<strong><em> b</em></strong></p>', '<p>a<ins><strong><em> b</em></strong></ins></p>'];
        yield 'formatted link' => ['<p>a</p>', '<p>a<strong><a href="/x"> b</a></strong></p>', '<p>a<ins><strong><a> b</a></strong></ins></p>'];
        yield 'line break' => ['<p>a<br>b</p>', '<p>a<br>c</p>', '<p>a<br><del>b</del><ins>c</ins></p>'];
        yield 'text around a nested block' => ['<div>a<p>b</p>c</div>', '<div>a<p>b</p>d</div>', '<div>a<p>b</p><del>c</del><ins>d</ins></div>'];
        yield 'alternative text, on an image shown once' => ['<img src="/1.jpg" alt="a">', '<img src="/1.jpg" alt="b">', '<span class="version-image"><img src="/1.jpg" alt="b" loading="lazy"></span>'];
        yield 'an image leaves its link' => ['<p>a</p>', '<p>a<a href="/big.jpg"><img src="/1.jpg" alt=""></a></p>', '<p>a<ins><span class="version-image"><img src="/1.jpg" alt="" loading="lazy"></span></ins></p>'];
        yield 'what stays announced' => ['<p aria-hidden="false">a</p>', '<p aria-hidden="false">b</p>', '<p><del>a</del><ins>b</ins></p>'];
        yield 'video' => ['<video><source src="/a.mp4"></video>', '<object data="/b.pdf"></object>', '<del><span class="version-media">/a.mp4</span></del><ins><span class="version-media">/b.pdf</span></ins>'];
        yield 'rule alone' => ['', '<hr>', '<ins><span class="version-rule"></span></ins>'];
        yield 'rule' => ['<p>a</p>', '<p>a</p><hr>', '<p>a</p><ins><span class="version-rule"></span></ins>'];
        yield 'image' => ['<p><img src="/1.jpg" alt="a"></p>', '<p><img src="/2.jpg" alt="a"></p>', '<p><del><span class="version-image"><img src="/1.jpg" alt="a" loading="lazy"></span></del><ins><span class="version-image"><img src="/2.jpg" alt="a" loading="lazy"></span></ins></p>'];
        yield 'checkbox' => ['<input type="checkbox">', '<input type="checkbox" checked>', '<del>☐</del><ins>☑</ins>'];
        yield 'numbered list keeps its start' => ['', '<ol start="3"><li>a</li></ol>', '<ol start="3"><li><ins>a</ins></li></ol>'];
        yield 'a header cell keeps its row span' => ['', '<table><tr><th rowspan="2">a</th></tr></table>', '<table><tbody><tr><th rowspan="2"><ins>a</ins></th></tr></tbody></table>'];
        yield 'code keeps its spaces' => ["<pre>a\n  b</pre>", "<pre>a\n  c</pre>", "<pre>a\n  <del>b</del><ins>c</ins></pre>"];
    }

    public function testAnIdenticalRenderingIsNotAChange(): void
    {
        $diff = new HtmlDiff("<p class=\"a\">same\n text</p>", '<div><p>same text</p></div>');
        self::assertTrue($diff->changed, 'another structure is a change');

        $diff = new HtmlDiff("<p class=\"a\">same\n text</p>", '<p style="color:red">same text </p>');
        self::assertFalse($diff->changed);
        self::assertSame('<p>same text</p>', $diff->html);
        self::assertSame([], $diff->links);
    }

    public function testALinkGoingElsewhereIsReportedOnce(): void
    {
        $diff = new HtmlDiff('<p>see <a href="/a">the two huts</a></p>', '<p>see <a href="/b">the two huts</a></p>');

        self::assertTrue($diff->changed);
        self::assertSame('<p>see <a>the two huts</a></p>', $diff->html);
        self::assertSame([['text' => 'the two huts', 'before' => '/a', 'after' => '/b']], array_values($diff->links));
    }

    public function testEachLinkGoingElsewhereIsReported(): void
    {
        $diff = new HtmlDiff(
            '<p><a href="/a">map</a> and <a href="/a">hut</a></p>',
            '<p><a href="/b">map</a> and <a href="/c">hut</a></p>',
        );

        self::assertSame([
            ['text' => 'map', 'before' => '/a', 'after' => '/b'],
            ['text' => 'hut', 'before' => '/a', 'after' => '/c'],
        ], array_values($diff->links));
    }

    #[DataProvider('emptyRenderings')]
    public function testARenderingShowingNothingIsNotVisible(string $html): void
    {
        self::assertFalse(new HtmlDiff($html, $html)->visible);
    }

    /** @return iterable<string, array{string}> */
    public static function emptyRenderings(): iterable
    {
        yield 'hidden from everyone' => ['<div hidden><p>All stages</p></div>'];
        yield 'decoration' => ['<div aria-hidden="true"><img src="/logo.svg" alt=""></div>'];
        yield 'nothing' => [''];
        yield 'comment' => ['<!-- note -->'];
        yield 'empty container' => ['<div><p> </p></div>'];
        yield 'script' => ['<script>alert(1)</script>'];
        yield 'punctuation and line breaks' => ['<p>—<br>…</p>'];
    }

    #[DataProvider('hostileMarkup')]
    public function testNothingActiveReachesTheAdmin(string $html, string $expected): void
    {
        self::assertSame($expected, new HtmlDiff($html, $html)->html);
        self::assertSame($expected, strip_tags(new HtmlDiff('', $html)->html, ['p', 'a', 'img', 'span', 'pre', 'td', 'tr', 'tbody', 'table']));
    }

    /** @return iterable<string, array{string, string}> */
    public static function hostileMarkup(): iterable
    {
        yield 'script and style' => ['<p>a</p><script>alert(1)</script><style>*{}</style>', '<p>a</p>'];
        yield 'handler' => ['<p onclick="alert(1)">a</p>', '<p>a</p>'];
        yield 'javascript link' => ['<p><a href="javascript:alert(1)">a</a></p>', '<p><a>a</a></p>'];
        yield 'image handler' => ['<p><img src="x" onerror="alert(1)"></p>', '<p><span class="version-image"><img src="x" alt="" loading="lazy"></span></p>'];
        yield 'quote in an attribute' => ['<p><img src=\'"><script>alert(1)</script>\'></p>', '<p><span class="version-image"><img src="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;" alt="" loading="lazy"></span></p>'];
        yield 'escaped markup stays escaped' => ['<p>&lt;script&gt;</p>', '<p>&lt;script&gt;</p>'];
        yield 'frame is named, not loaded' => ['<iframe src="https://example.tld/v"></iframe>', '<span class="version-media">https://example.tld/v</span>'];
        yield 'svg' => ['<p>a<svg onload="alert(1)"><text>b</text></svg></p>', '<p>a</p>'];
        yield 'colspan must be a number' => ['<table><tr><td colspan="2">a</td><td colspan="x&quot;">b</td></tr></table>', '<table><tbody><tr><td colspan="2">a</td><td>b</td></tr></tbody></table>'];
        yield 'only a checkbox input is shown' => ['<p>a<input type="text" value="secret"></p>', '<p>a</p>'];
        yield 'a media without source is dropped' => ['<p>a<video></video></p>', '<p>a</p>'];
        yield 'unknown element keeps its text' => ['<p><custom-tag data-x="1">a</custom-tag></p>', '<p>a</p>'];
    }

    public function testTheTextOfAnImageIsComparedApart(): void
    {
        $diff = new HtmlDiff('<img src="/1.jpg" alt="The hut"><img src="/2.jpg" alt="same">', '<img src="/1.jpg" alt="The hut in winter"><img src="/2.jpg" alt="same">');

        self::assertSame([['before' => 'The hut', 'after' => 'The hut in winter']], $diff->captions);
        self::assertStringNotContainsString('<del>', $diff->html);
    }

    #[DataProvider('linkSettings')]
    public function testTheSettingsOfALinkAreCompared(string $before, string $after, string $old, string $new): void
    {
        $diff = new HtmlDiff('<p>see '.$before.'</p>', '<p>see '.$after.'</p>');

        self::assertTrue($diff->changed);
        self::assertSame([['text' => 'the hut', 'before' => $old, 'after' => $new]], array_values($diff->links));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function linkSettings(): iterable
    {
        $link = '<a href="https://a.tld/x">the hut</a>';

        yield 'new tab' => [$link, '<a href="https://a.tld/x" target="_blank">the hut</a>', 'https://a.tld/x', 'https://a.tld/x {newTab}'];
        yield 'obfuscated' => [$link, '<span data-rot="'.LinkProvider::obfuscate('https://a.tld/x').'">the hut</span>', 'https://a.tld/x', 'https://a.tld/x {obfuscated}'];
        yield 'drawn as a button' => [$link, '<a href="https://a.tld/x" class="btn  wide">the hut</a>', 'https://a.tld/x', 'https://a.tld/x .btn .wide'];
        yield 'shared classes are left out' => ['<a href="/a" class="card">the hut</a>', '<a href="/b" class="card wide">the hut</a>', '/a', '/b .wide'];
        yield 'an image gains a link' => ['<img src="/1.jpg" alt="the hut">', '<a href="/b"><img src="/1.jpg" alt="the hut"></a>', '', '/b'];
        yield 'an image that opened larger gains a link' => ['<span class="glightbox" data-rot="/ovt"><img src="/1.jpg" alt="the hut"></span>', '<a href="/b"><img src="/1.jpg" alt="the hut"></a>', '', '/b'];
        yield 'an image loses its link' => ['<a href="/a"><img src="/1.jpg" alt="the hut"></a>', '<img src="/1.jpg" alt="the hut">', '/a', ''];
        yield 'around an image' => ['<a href="/a"><img src="/1.jpg" alt="the hut"></a>', '<a href="/b"><img src="/1.jpg" alt="the hut"></a>', '/a', '/b'];
    }
}
