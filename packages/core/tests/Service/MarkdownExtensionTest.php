<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LogLevel;
use Pushword\Core\Service\LinkProvider;
use Pushword\Core\Service\Markdown\Extension\Node\ObfuscatedLink;
use Pushword\Core\Service\Markdown\MarkdownParser;
use Pushword\Core\Service\Markdown\TempestMarkdownRenderer;
use Pushword\Core\Site\RequestContext;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Twig\MediaExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Twig\Environment as Twig;

#[Group('integration')]
final class MarkdownExtensionTest extends KernelTestCase
{
    /** Markdown Tempest declines: attributes on emphasis. */
    private const string TEMPEST_DECLINED = 'See **bold**{.a .b} here.';

    private function getMarkdownParser(): MarkdownParser
    {
        self::bootKernel();

        return self::getContainer()->get(MarkdownParser::class);
    }

    public function testInlineHeadingIdsAreRenderedAsAttributes(): void
    {
        $parser = $this->getMarkdownParser();

        self::assertSame(
            "<h2 id=\"seo-and-performance\">SEO / GEO and performance</h2>\n<h3 id=\"details\"><em>Details</em></h3>\n",
            $parser->transform("## SEO / GEO and performance {#seo-and-performance}\n### *Details* {id=details}"),
        );
        self::assertSame("<h2 id=\"anchor\">Heading\u{a0}</h2>\n", $parser->transform("## Heading {#anchor}\u{a0}"));
    }

    // ===== Tests des liens obfusqués #[text](url) =====

    public function testObfuscatedLinkNode(): void
    {
        $node = new ObfuscatedLink('https://example.com', 'Example', 'Title');

        self::assertSame('https://example.com', $node->getUrl());
        self::assertSame('Title', $node->getTitle());

        $node->setAttributeClass('btn-primary');
        self::assertSame('btn-primary', $node->getAttributeClass());

        $node->setAttributeId('my-link');
        self::assertSame('my-link', $node->getAttributeId());
    }

    public function testObfuscatedLink(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('Visit #[my site](https://piedweb.com)');

        self::assertStringContainsString('data-rot', $result);
        self::assertStringContainsString('my site', $result);
        self::assertStringNotContainsString('https://piedweb.com', $result);
    }

    public function testObfuscatedLinkWithClass(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('Click #[here](https://example.com){.btn-primary}');

        self::assertStringContainsString('data-rot', $result);
        self::assertStringContainsString('btn-primary', $result);
    }

    public function testObfuscatedLinkWithId(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('See #[docs](https://example.com){#main-link}');

        self::assertStringContainsString('data-rot', $result);
        self::assertStringContainsString('id="main-link"', $result);
    }

    public function testObfuscatedLinkWithTarget(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('Visit #[my site](https://piedweb.com){target="_blank"}');

        self::assertStringContainsString('target="_blank"', $result);
        self::assertStringContainsString('data-rot="_cvrqjro.pbz"', $result);
        self::assertStringContainsString('my site</span>', $result);
    }

    public function testObfuscatedLinkWithInlineHtml(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('See #[<svg><path/></svg> github](https://github.com)');

        self::assertStringContainsString('data-rot', $result);
        self::assertStringContainsString('<svg>', $result, 'Inline HTML in anchor must not be escaped');
        self::assertStringNotContainsString('&lt;svg', $result);
    }

    public function testHashWithoutLinkStaysLiteral(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('Issue #42 is closed');

        self::assertStringContainsString('#42', $result);
        self::assertStringNotContainsString('data-rot', $result);
    }

    public function testRegularLinkNotObfuscated(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('[my site](https://piedweb.com)');

        self::assertStringContainsString('href="https://piedweb.com"', $result);
        self::assertStringNotContainsString('data-rot', $result);
    }

    public function testObfuscatedLinkAtParagraphStart(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('#[my site](https://piedweb.com)');

        self::assertStringContainsString('data-rot', $result);
        self::assertStringContainsString('my site', $result);
        self::assertStringNotContainsString('href="https://piedweb.com"', $result);
    }

    // ===== Tests du rendu personnalisé des images =====

    public function testCustomImageRenderer(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('![Alt text](/media/2.jpg)');

        // Vérifie que c'est bien le rendu personnalisé avec picture
        self::assertStringContainsString('<picture', $result);
        // The image is optimized to webp format in browser paths
        self::assertStringContainsString('/media/', $result);
        self::assertMatchesRegularExpression('/2\.(jpg|webp)/', $result);
        self::assertStringContainsString('Alt text', $result);
    }

    public function testBodyImageIsItsOwnLightboxLink(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('![Alt text](/media/2.jpg)');

        // Cloaked like every other link(), so no href for the lightbox to sniff
        // a type from — hence data-type — and carrying the WebP variant the
        // front swaps in for a browser that takes it.
        self::assertStringContainsString('class="glightbox"', $result);
        self::assertStringContainsString('data-type="image"', $result);
        self::assertStringContainsString('data-dwl="/media/default/2.webp"', $result);
        self::assertStringContainsString('data-rot="', $result);
        self::assertStringNotContainsString('href="/media/', $result);
    }

    public function testBodyImageKeepsTheComponentDefaultWhenNoSizesConfigured(): void
    {
        // `localhost.dev` does not set `body_image_sizes`, so the image component
        // keeps announcing 100vw — honest, and safe by construction.
        $parser = $this->getMarkdownParser();

        $result = $parser->transform('![Alt text](/media/2.jpg)');

        self::assertStringContainsString('sizes="100vw"', $result);
    }

    public function testBodyImageAnnouncesTheSizesConfiguredOnItsApp(): void
    {
        $parser = $this->getMarkdownParser();
        self::getContainer()->get(RequestContext::class)->switchSite('admin-block-editor.test');

        $result = $parser->transform('![Alt text](/media/2.jpg)');

        self::assertStringContainsString('sizes="(max-width: 1023px) 100vw, 700px"', $result);
        self::assertStringNotContainsString('sizes="100vw"', $result);
    }

    public function testBodyImageSizesIsPartOfTheFragmentCacheKey(): void
    {
        // The markdown pool is content-keyed and shared by every host, so the same
        // markdown rendered under two apps must not collide on one entry — and the
        // second render must not be served the first one's `sizes`.
        $parser = $this->getMarkdownParser();
        $markdown = '![Alt text](/media/2.jpg)';

        $default = $parser->transform($markdown);
        self::getContainer()->get(RequestContext::class)->switchSite('admin-block-editor.test');
        $configured = $parser->transform($markdown);

        self::assertStringContainsString('sizes="100vw"', $default);
        self::assertStringContainsString('sizes="(max-width: 1023px) 100vw, 700px"', $configured);
    }

    public function testImageAlreadyInsideALinkIsNotSelfLinked(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('[![Alt text](/media/2.jpg)](/somewhere)');

        self::assertStringContainsString('<picture', $result);
        self::assertStringContainsString('href="/somewhere"', $result);
        self::assertStringNotContainsString('glightbox', $result);
    }

    public function testBrokenBodyImageDegradesToComment(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("Intro text.\n\n![Alt](does-not-exist-broken.jpg)\n\nOutro text.");

        // A missing body image degrades to an invisible marker instead of throwing…
        self::assertStringContainsString('pushword:broken-image', $result);
        self::assertStringContainsString('does-not-exist-broken.jpg', $result);
        self::assertStringNotContainsString('<picture', $result);
        // …and the healthy blocks around it still render.
        self::assertStringContainsString('Intro text', $result);
        self::assertStringContainsString('Outro text', $result);
    }

    public function testFindBrokenInternalImages(): void
    {
        self::bootKernel();
        $mediaExtension = self::getContainer()->get(MediaExtension::class);

        $markdown = "![ok](/media/default/2.jpg)\n\n![broken](does-not-exist-broken.jpg)";

        self::assertSame(['does-not-exist-broken.jpg'], $mediaExtension->findBrokenInternalImages($markdown));
        self::assertSame([], $mediaExtension->findBrokenInternalImages('![ok](/media/default/2.jpg)'));
    }

    public function testFindBrokenInternalImagesIgnoresExternalSourcesAndDeduplicates(): void
    {
        self::bootKernel();
        $mediaExtension = self::getContainer()->get(MediaExtension::class);

        // External images are a separate (network-bound) concern, so they are never flagged…
        self::assertSame([], $mediaExtension->findBrokenInternalImages('![x](https://example.com/remote.jpg)'));

        // …and the same broken source referenced twice is reported once.
        self::assertSame(
            ['does-not-exist-broken.jpg'],
            $mediaExtension->findBrokenInternalImages("![a](does-not-exist-broken.jpg)\n\n![b](does-not-exist-broken.jpg)"),
        );
    }

    // ===== Tests de l'autolink email =====

    public function testEmailAutolink(): void
    {
        $toTest = [
            'Contact contact@example.com for info.',
            'contact@example.com for info.',
            'for info contact@example.com.',
            'for info contact@example.com',
            'Contact (contact@example.com).',
        ];
        foreach ($toTest as $text) {
            $parser = $this->getMarkdownParser();
            $result = $parser->transform($text);
            self::assertStringContainsString('example.com</span><span class="cea hidden">', $result);
            self::assertStringNotContainsString('contact@example.com', $result);
        }
    }

    public function testEmailAutolinkPreviouslyParsed(): void
    {
        $parser = $this->getMarkdownParser();

        $text = 'for info {{ mail("contact@example.com") }}';
        $result = trim($parser->transform($text));
        self::assertStringStartsWith('<p>for info {{ mail(&quot;contact@example.com&quot;) }}', $result);

        $twig = self::getContainer()->get('twig');
        $text = $twig->render($twig->createTemplate('Contact ({{ mail("contact@example.com") }}).'));
        self::assertStringStartsWith('Contact (<span class=nojs>contact', $text);
        self::assertStringEndsWith('example.com</span><span class="cea hidden">pbagnpg@rknzcyr.pbz</span>).', $text);

        $parser = $this->getMarkdownParser();
        $result = trim($parser->transform($text));
        self::assertStringEndsWith('example.com</span><span class="cea hidden">pbagnpg@rknzcyr.pbz</span>).</p>', $result);
    }

    public function testMailWithoutArgument(): void
    {
        $twig = self::getContainer()->get('twig');
        $result = $twig->render($twig->createTemplate('{{ mail() }}'));
        self::assertStringContainsString('localhost.dev', $result);
        self::assertStringContainsString('pbagnpg@ybpnyubfg.qri', $result); // rot13 of contact@localhost.dev
    }

    public function testTelWithoutArgument(): void
    {
        $twig = self::getContainer()->get('twig');
        $result = $twig->render($twig->createTemplate('{{ tel() }}'));
        self::assertStringContainsString('data-rot="gry:+33123456789"', $result);
    }

    // ===== Tests de l'autolink téléphone =====

    public function testPhoneAutolink(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform('Call 01 23 45 67 89 today.');

        self::assertStringContainsString('data-rot', $result);
    }

    // ===== Tests des shortcodes date =====

    public function testDateShortcodes(): void
    {
        $parser = $this->getMarkdownParser();

        $result = $parser->transform('Copyright date(Y)');
        self::assertStringContainsString(date('Y'), $result);
        self::assertStringNotContainsString('date(Y)', $result);

        $result = $parser->transform('Season date(S) / date(W)');
        self::assertStringNotContainsString('date(S)', $result);
        self::assertStringNotContainsString('date(W)', $result);
    }

    public function testYearsSinceShortcodes(): void
    {
        $parser = $this->getMarkdownParser();
        $source = 'yearsSince(2014) / yearsSince(2014-01-01) years';
        $years = (int) date('Y') - 2014;
        $expected = $years.' / '.$years.' years';

        self::assertSame('<p>'.$expected.'</p>', trim($parser->transform($source)));
        self::assertSame($expected, $parser->transformInline($source));

        // Attributes on emphasis force CommonMark instead of Tempest.
        $fallback = $parser->transform('**Experience**{.a .b}: '.$source);
        self::assertStringContainsString($expected, $fallback);
        self::assertStringNotContainsString('yearsSince(', $fallback);
        self::assertSame(
            '<code>yearsSince(2014)</code> / '.$years,
            $parser->transformInline('`yearsSince(2014)` / yearsSince(2014)')
        );
        self::assertStringContainsString('yearsSince(2014)', $parser->transform("```text\nyearsSince(2014)\n```"));
    }

    public function testDurationSinceShortcodes(): void
    {
        $parser = $this->getMarkdownParser();
        $source = 'durationSince(2014) / durationSince(2014-01-01)';
        $years = (int) date('Y') - 2014;
        $expected = $years.' years / '.$years.' years';

        self::assertSame('<p>'.$expected.'</p>', trim($parser->transform($source)));
        self::assertSame($expected, $parser->transformInline($source));
        $fallback = $parser->transform('**Duration**{.a .b}: '.$source);
        self::assertStringContainsString($expected, $fallback);
        self::assertStringNotContainsString('durationSince(', $fallback);
        self::assertSame('<code>durationSince(2014)</code> / '.$years.' years', $parser->transformInline('`durationSince(2014)` / durationSince(2014)'));
        self::assertStringContainsString('durationSince(2014)', $parser->transform("```text\ndurationSince(2014)\n```"));
    }

    public function testDurationSinceShortcodesBypassNativeRenderer(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $parser = new MarkdownParser(
            $container->get(LinkProvider::class),
            $container->get(MediaExtension::class),
            $container->get(SiteRegistry::class),
            $container->get(Twig::class),
            nativeBinary: '/unused-native-renderer',
        );

        self::assertTrue($parser->hasNativeMarkdown());
        self::assertSame([null, null], $parser->renderNativeMany(['yearsSince(2014)', 'durationSince(2014-06-15)']));
        self::assertTrue($parser->hasNativeMarkdown(), 'Elapsed-time shortcodes must not call or disable the native renderer.');
    }

    // ===== Tests du colspan dans les tableaux =====

    public function testColspanInThead(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("| Service | Identifiant | -> |\n|---|---|---|\n| A | B | C |");

        self::assertStringContainsString('colspan="2"', $result);
        self::assertStringContainsString('<th colspan="2">Identifiant</th>', $result);
        self::assertStringNotContainsString('-&gt;', $result);
    }

    public function testColspanFullRowThead(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("| A | -> | -> |\n|---|---|---|\n| 1 | 2 | 3 |");

        self::assertStringContainsString('<th colspan="3">A</th>', $result);
    }

    public function testColspanInTbody(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("| A | B | C |\n|---|---|---|\n| X | -> | Z |");

        self::assertStringContainsString('<td colspan="2">X</td>', $result);
        self::assertStringContainsString('<td>Z</td>', $result);
    }

    public function testColspanArrowHtmlEntityEncoded(): void
    {
        // Content authored in the block editor may store the marker as `-&gt;`.
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("| Service | Identifiant | -&gt; |\n|---|---|---|\n| A | B | C |");

        self::assertStringContainsString('<th colspan="2">Identifiant</th>', $result);
        self::assertStringNotContainsString('-&gt;', $result);
    }

    public function testColspanArrowHtmlEntityEncodedInTbody(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("| A | B | C |\n|---|---|---|\n| X | -&gt; | Z |");

        self::assertStringContainsString('<td colspan="2">X</td>', $result);
        self::assertStringNotContainsString('-&gt;', $result);
    }

    public function testColspanMultipleArrowsEntityEncoded(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("| A | -&gt; | -&gt; |\n|---|---|---|\n| 1 | 2 | 3 |");

        self::assertStringContainsString('<th colspan="3">A</th>', $result);
    }

    // ===== Tests de l'en-tête vide (tableaux sans header du block editor) =====

    public function testEmptyHeaderRowIsDropped(): void
    {
        // A headerless table is stored with an empty header row; the front must
        // render it as <tbody> only, not with a blank <thead> bar on top.
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("|  |  |\n| --- | --- |\n| <strong>En bref</strong> | L'île |\n| <strong>Idéal</strong> | la marche |");

        self::assertStringContainsString('<table>', $result);
        self::assertStringNotContainsString('<thead>', $result);
        self::assertStringContainsString('<td><strong>En bref</strong></td>', $result);
    }

    public function testRealHeaderRowIsKept(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("| Col A | Col B |\n| --- | --- |\n| a | b |");

        self::assertStringContainsString('<thead>', $result);
        self::assertStringContainsString('<th>Col A</th>', $result);
    }

    public function testHeaderWithOneEmptyCellIsKept(): void
    {
        // Only a fully empty header row is dropped; a partial header stays.
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("| Col A |  |\n| --- | --- |\n| a | b |");

        self::assertStringContainsString('<thead>', $result);
        self::assertStringContainsString('<th>Col A</th>', $result);
    }

    public function testStickyHeaderClassAppliedToTable(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("{.table-sticky-header}\n| A | B |\n|---|---|\n| 1 | 2 |");

        self::assertStringContainsString('class="table-sticky-header"', $result);
        self::assertStringContainsString('<table', $result);
    }

    #[DataProvider('blockAttributes')]
    public function testBlockAttributesAreAppliedNotPrinted(string $markdown, string $html): void
    {
        self::assertSame($html, trim($this->getMarkdownParser()->transform($markdown)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function blockAttributes(): iterable
    {
        yield 'before a paragraph' => ["{class=\"b\"}\nText", '<p class="b">Text</p>'];
        yield 'before a list' => ["{class=\"b\"}\n- Item", "<ul class=\"b\">\n<li>Item</li>\n</ul>"];
        yield 'ending a paragraph' => ['Text {class="b"}', '<p class="b">Text</p>'];
        yield 'ending a heading' => ['## Title {class="b"}', '<h2 class="b">Title</h2>'];
        yield 'opening a list item' => ['- {class="b"} Item', "<ul>\n<li class=\"b\">Item</li>\n</ul>"];
        yield 'after inline code' => ['`x`{class="b"}', '<p><code class="b">x</code></p>'];
        yield 'on its own' => ['{#anchor}', ''];
        yield 'under a code block' => ["```php\ncode\n```\n{.b #i}", "<pre><code class=\"b language-php\" id=\"i\">code\n</code></pre>"];
        yield 'under a code block without a language' => ["```\ncode\n```\n{.b}", "<pre><code class=\"b\">code\n</code></pre>"];
        yield 'between a code block and a paragraph' => ["```\ncode\n```\n{.b}\nText", "<pre><code>code\n</code></pre>\n<p class=\"b\">Text</p>"];
    }

    public function testColumnAlignmentFromGfmSeparator(): void
    {
        // Per-column GFM alignment markers in the delimiter row must reach the front.
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("| A | B | C |\n| :--- | :--: | ---: |\n| 1 | 2 | 3 |");

        self::assertStringContainsString('align="left"', $result);
        self::assertStringContainsString('align="center"', $result);
        self::assertStringContainsString('align="right"', $result);
    }

    public function testColspanArrowFirstCellIgnored(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("| -> | A | B |\n|---|---|---|\n| 1 | 2 | 3 |");

        // Arrow in first position has no preceding cell — kept as-is
        self::assertStringNotContainsString('colspan', $result);
    }

    public function testNoColspanWithoutArrow(): void
    {
        $parser = $this->getMarkdownParser();
        $result = $parser->transform("| A | B | C |\n|---|---|---|\n| 1 | 2 | 3 |");

        self::assertStringNotContainsString('colspan', $result);
    }

    // ===== Tests des blocs de code fencés =====

    public function testFencedCodeBlockEscapesPhpOpenTag(): void
    {
        $parser = $this->getMarkdownParser();

        $result = $parser->transform("```php\n<?php\necho 'hello';\n```");

        // CommonMark must escape the PHP open tag — no literal `<?php` may leak
        // into the HTML (otherwise the static-generator's HtmlMinifier would
        // mistake it for a processing instruction and corrupt the output).
        self::assertStringContainsString('&lt;?php', $result);
        self::assertStringNotContainsString('<?php', $result);
        self::assertStringContainsString('<code class="language-php">', $result);
    }

    public function testFencedCodeBlockUsesDefaultRendererWhenNoPreClassConfigured(): void
    {
        // The dev-app's `localhost.dev` app does not set `fenced_code_pre_class`,
        // so the output matches League's default — no extra class on <pre>.
        $parser = $this->getMarkdownParser();

        $result = $parser->transform("```js\nconst x = 1;\n```");

        self::assertStringContainsString('<pre>', $result);
        self::assertStringNotContainsString('<pre class=', $result);
    }

    public function testFencedCodePreClassFollowsTheHostBeingRendered(): void
    {
        // The class is read per render, so a second host in the same process gets
        // its own — the Environment is built once and would otherwise freeze the
        // first host's class onto every other site's code blocks (pw:static).
        $parser = $this->getMarkdownParser();
        $markdown = "```js\nconst x = 1;\n```";

        $default = $parser->transform($markdown);
        self::getContainer()->get(RequestContext::class)->switchSite('admin-block-editor.test');
        $configured = $parser->transform($markdown);

        self::assertStringContainsString('<pre>', $default);
        self::assertStringContainsString('<pre class="microlight">', $configured);
    }

    // ===== Tests de non-conversion dans le code =====

    public function testNotConvertedInInlineCode(): void
    {
        $parser = $this->getMarkdownParser();

        $result = $parser->transform('Use `contact@example.com`, `01 23 45 67 89` and `date(Y)` in code.');

        self::assertStringContainsString('contact@example.com', $result);
        self::assertStringContainsString('01 23 45 67 89', $result);
        self::assertStringContainsString('date(Y)', $result);
        self::assertStringNotContainsString('<code><span', $result);
    }

    public function testNotConvertedInCodeBlock(): void
    {
        $parser = $this->getMarkdownParser();

        $markdown = <<<'MD'
```
contact@example.com
01 23 45 67 89
date(Y)
```

Outside: contact@example.com, 01 23 45 67 89, date(Y)
MD;

        $result = $parser->transform($markdown);

        // Dans le bloc de code : pas de conversion
        self::assertStringContainsString('<pre><code>contact@example.com', $result);
        self::assertStringContainsString('date(Y)', $result);

        // Hors du bloc : conversions (email et phone obfusqués, date remplacée)
        $emailObfuscated = substr_count($result, '<span class=nojs>contact');
        self::assertSame(1, $emailObfuscated, "Seul l'email hors du code block doit être obfusqué");

        $phoneObfuscated = substr_count($result, 'data-rot');
        self::assertSame(1, $phoneObfuscated, 'Seul le téléphone hors du code block doit être obfusqué');

        // La date devrait être remplacée hors du code (2025) mais pas dans le code (date(Y))
        self::assertStringContainsString(date('Y'), $result);
    }

    // ===== Syntax Tempest declines =====

    public function testSyntaxTempestDeclinesIsRenderedByCommonMark(): void
    {
        self::assertNull(new TempestMarkdownRenderer()->render(self::TEMPEST_DECLINED), 'Tempest renders this now: pick syntax it still declines.');

        self::assertSame(
            "<p>See <strong class=\"a b\">bold</strong> here.</p>\n",
            $this->getMarkdownParser()->transform(self::TEMPEST_DECLINED),
        );
    }

    public function testInlineSyntaxTempestDeclinesIsRenderedByCommonMark(): void
    {
        self::assertNull(new TempestMarkdownRenderer()->renderInline(self::TEMPEST_DECLINED), 'Tempest renders this now: pick syntax it still declines.');

        self::assertSame(
            'See <strong class="a b">bold</strong> here.',
            $this->getMarkdownParser()->transformInline(self::TEMPEST_DECLINED),
        );
    }

    /** Uncached, so every call reaches convert(). */
    private function parserLoggingTo(BufferingLogger $logger): MarkdownParser
    {
        self::bootKernel();
        $container = self::getContainer();

        return new MarkdownParser(
            $container->get(LinkProvider::class),
            $container->get(MediaExtension::class),
            $container->get(SiteRegistry::class),
            $container->get(Twig::class),
            logger: $logger,
        );
    }

    public function testTempestDecliningIsLoggedAsANotice(): void
    {
        $logger = new BufferingLogger();
        $parser = $this->parserLoggingTo($logger);

        $parser->transform('Plain **Markdown**.');
        self::assertSame([], $logger->cleanLogs(), 'Markdown Tempest renders must not be logged');

        $parser->transformInline(self::TEMPEST_DECLINED);
        self::assertSame(
            [[LogLevel::NOTICE, 'Markdown rendered by CommonMark: Tempest declined it.', ['markdown' => self::TEMPEST_DECLINED]]],
            $logger->cleanLogs(),
        );
    }

    /** The CommonMark fallback keeps images media-rendered, inline fragments included. */
    public function testImageInSyntaxTempestDeclinesStaysMediaRendered(): void
    {
        $markdown = '![Alt text](/media/2.jpg) '.self::TEMPEST_DECLINED;
        $logger = new BufferingLogger();
        $parser = $this->parserLoggingTo($logger);

        $block = $parser->transform($markdown);
        $inline = $parser->transformInline($markdown);

        self::assertCount(2, $logger->cleanLogs(), 'Tempest rendered it: this no longer exercises the fallback.');
        foreach ([$block, $inline] as $html) {
            self::assertStringContainsString('<picture', $html);
            self::assertStringContainsString('<strong class="a b">', $html);
        }
    }
}
