<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\Generator;

use PHPUnit\Framework\TestCase;
use Pushword\Core\Entity\Page;
use Pushword\StaticGenerator\Generator\HtmlMinifier;
use ReflectionClass;

final class HtmlMinifierTest extends TestCase
{
    public function testCompressRemovesComments(): void
    {
        $html = '<!DOCTYPE html><html><body><!-- comment -->content</body></html>';

        $result = HtmlMinifier::compress($html);

        self::assertStringNotContainsString('<!-- comment -->', $result);
        self::assertStringContainsString('content', $result);
    }

    public function testCompressRemovesMultilineComments(): void
    {
        $html = "<!DOCTYPE html><html><body><!--\nmultiline\ncomment\n-->content</body></html>";

        $result = HtmlMinifier::compress($html);

        self::assertStringNotContainsString('multiline', $result);
        self::assertStringContainsString('content', $result);
    }

    public function testRemoveExtraWhiteSpaceCompressesWhitespace(): void
    {
        $html = '<!DOCTYPE html><html><body><p>text    with    spaces</p></body></html>';

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertStringNotContainsString('    ', $result);
    }

    public function testRemoveExtraWhiteSpacePreservesPreTags(): void
    {
        $html = "<!DOCTYPE html><html><body><pre>  preserved\n  spacing  </pre></body></html>";

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertStringContainsString('  preserved', $result);
    }

    public function testRemoveExtraWhiteSpacePreservesCodeTags(): void
    {
        $html = '<!DOCTYPE html><html><body><code>  code  content  </code></body></html>';

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertStringContainsString('  code  content  ', $result);
    }

    public function testRemoveExtraWhiteSpacePreservesSvgElementCase(): void
    {
        $html = '<!DOCTYPE html><html><body>'
            .'<svg viewBox="0 0 4 4"><filter id="s"><feDropShadow dx="0" dy="1" stdDeviation="1.5"/></filter></svg>'
            .'</body></html>';

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertStringContainsString('<feDropShadow', $result);
        self::assertStringContainsString('viewBox=', $result);
    }

    public function testRemoveExtraWhiteSpacePreservesSpaceBeforeInlineTag(): void
    {
        $html = "<!DOCTYPE html><html><body><p>APIDAE :\n      <strong>Structure</strong> d'abord</p></body></html>";

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertStringContainsString('APIDAE : <strong>Structure</strong>', $result);
        self::assertStringNotContainsString('APIDAE :<strong>', $result);
    }

    public function testRemoveExtraWhiteSpacePreservesSpaceBetweenInlineTags(): void
    {
        $html = "<!DOCTYPE html><html><body><p><a href=\"#\">one</a>\n  <a href=\"#\">two</a></p></body></html>";

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertStringContainsString('</a> <a', $result);
    }

    public function testRemoveExtraWhiteSpaceTightensBlockTags(): void
    {
        $html = "<!DOCTYPE html><html><body>\n  <div>\n    <p>one</p>\n    <p>two</p>\n  </div>\n</body></html>";

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertStringContainsString('</p><p>', $result);
        self::assertStringContainsString('<div><p>', $result);
        self::assertStringContainsString('</p></div>', $result);
    }

    /**
     * <pre> is placeholder-protected before the whitespace passes run, so the
     * block-tightening regexes cannot see it. A space can therefore linger right
     * before a <pre> preceded by inline content. This documents that the lingering
     * space is harmless: the <pre> content stays byte-perfect and, because <pre> is
     * block-level, a browser collapses leading whitespace before it anyway.
     */
    public function testRemoveExtraWhiteSpaceSpaceBeforePreIsHarmless(): void
    {
        // Inline content before <pre> inside a valid block parent: the space lingers
        // because <pre> is hidden behind a placeholder during the block passes.
        $html = "<!DOCTYPE html><html><body><div>see code:\n  <pre>  line 1\n  line 2  </pre></div></body></html>";

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        // <pre> content is preserved exactly, never touched by the whitespace passes.
        self::assertStringContainsString('<pre>  line 1'."\n".'  line 2  </pre>', $result);
        // A single space lingers before the <pre>; it is harmless because <pre> is a
        // block-level box, so a browser collapses leading whitespace before it anyway.
        self::assertStringContainsString('see code: <pre>', $result);
        // And the result is stable on a second pass.
        self::assertSame($result, HtmlMinifier::removeExtraWhiteSpace($result));
    }

    public function testRemoveExtraWhiteSpaceTightensWhitespaceAfterBlockBeforePre(): void
    {
        // When a block tag precedes the <pre>, its trailing space is removed as usual.
        $html = "<!DOCTYPE html><html><body><p>intro</p>\n  <pre>kept</pre></body></html>";

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertStringContainsString('</p><pre>kept</pre>', $result);
    }

    public function testRemoveExtraWhiteSpacePreservesMultibyteUtf8(): void
    {
        // "à" is C3 A0 in UTF-8; its second byte (0xA0) is matched by \h in 8-bit
        // mode, so a byte-based whitespace collapse would corrupt it into C3 20.
        $html = '<!DOCTYPE html><html><body><p>à à là où</p></body></html>';

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertStringContainsString('à à là où', $result);
        self::assertStringNotContainsString("\u{FFFD}", $result);
        self::assertTrue(mb_check_encoding($result, 'UTF-8'));
    }

    public function testRemoveExtraWhiteSpacePreservesMultibyteBeforeNewline(): void
    {
        // "à" (C3 A0) ending a line, before the newline-collapsing pass: the byte
        // 0xA0 must not be eaten together with the following newline.
        $html = "<!DOCTYPE html><html><body><p>voilà\noui</p></body></html>";

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertStringContainsString('voilà oui', $result);
        self::assertTrue(mb_check_encoding($result, 'UTF-8'));
    }

    public function testRemoveExtraWhiteSpacePreservesMultibyteAroundBlockTag(): void
    {
        // "à" (C3 A0) right next to a block tag, before the block-tightening passes:
        // its 0xA0 byte must not be consumed as whitespace adjacent to the tag.
        $html = "<!DOCTYPE html><html><body><p>là</p>\n<div>çà</div></body></html>";

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertStringContainsString('là', $result);
        self::assertStringContainsString('çà', $result);
        self::assertTrue(mb_check_encoding($result, 'UTF-8'));
    }

    public function testNonHtmlDocumentPassthrough(): void
    {
        $html = '<div>  some   spaces  </div>';

        $result = HtmlMinifier::removeExtraWhiteSpace($html);

        self::assertSame($html, $result);
    }

    public function testCompressIsIdempotent(): void
    {
        $html = "<!DOCTYPE html><html><body>\n  <p>Hello   world</p>\n  <!-- comment -->\n  <pre>  keep  </pre>\n</body></html>";

        $first = HtmlMinifier::compress($html);
        $second = HtmlMinifier::compress($first);

        self::assertSame($first, $second);
    }

    public function testCompressPreservesMultilineClassAttributes(): void
    {
        $html = "<!DOCTYPE html><html><body><div class=\"flex items-center\n            justify-between\">content</div></body></html>";
        $result = HtmlMinifier::compress($html);
        self::assertStringContainsString('items-center', $result);
        self::assertStringContainsString('justify-between', $result);
        self::assertStringNotContainsString('items-centerjustify-between', $result);
    }

    public function testCompressLargeHtml(): void
    {
        $body = str_repeat('<p>Lorem ipsum dolor sit amet, consectetur adipiscing elit.</p>', 500);
        $html = '<!DOCTYPE html><html><head><title>Test</title></head><body>'.$body.'</body></html>';

        $result = HtmlMinifier::compress($html);

        self::assertStringStartsWith('<!DOCTYPE html>', $result);
        self::assertLessThanOrEqual(\strlen($html), \strlen($result));
    }

    /**
     * Observed in production on libxml 2.10.2: the leading byte of a multi-byte
     * character whose first byte lands on a 4096-byte parse boundary is dropped,
     * turning "débutant" into "d\xA9butant" and silently corrupting ~3% of the
     * generated pages. Whatever the environment, compress() must never return
     * invalid UTF-8.
     */
    public function testCompressNeverReturnsInvalidUtf8OnParseBoundary(): void
    {
        $head = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>t</title></head><body><p>';

        foreach ([4096, 8192, 12288] as $boundary) {
            // Place the two bytes of "é" astride the boundary: lead byte last.
            $html = $head.str_repeat('x', $boundary - 1 - \strlen($head))."\u{00E9}fin</p></body></html>";
            self::assertSame($boundary - 1, strpos($html, "\u{00E9}"));

            $result = HtmlMinifier::compress($html);

            self::assertTrue(mb_check_encoding($result, 'UTF-8'), 'invalid UTF-8 at boundary '.$boundary);
            self::assertStringContainsString("\u{00E9}fin", $result, 'character lost at boundary '.$boundary);
        }
    }

    /**
     * The boundary test above only exercises the guard on a libxml that actually
     * corrupts, so it proves nothing where libxml is healthy. Feeding invalid
     * UTF-8 through a document without a doctype makes removeExtraWhiteSpace()
     * hand it straight back, which trips the guard on every environment.
     */
    public function testCompressFallsBackWhenMinifyingWouldEmitInvalidUtf8(): void
    {
        $skipped = HtmlMinifier::$skippedOnBrokenLibxml;
        // "caf\xC3" — a lead byte with no continuation, exactly what libxml leaves behind.
        $html = "<p>caf\xC3</p><!-- dropped -->";

        $result = HtmlMinifier::compress($html);

        self::assertSame($skipped + 1, HtmlMinifier::$skippedOnBrokenLibxml);
        // Comment stripping never goes through libxml, so the fallback keeps it.
        self::assertSame("<p>caf\xC3</p>", $result);
    }

    /** The browser silently ignores speculation rules that are no longer valid JSON. */
    public function testCompressKeepsTheThemeSpeculationRulesByteForByte(): void
    {
        $core = \dirname((string) new ReflectionClass(Page::class)->getFileName(), 2);
        $template = (string) file_get_contents($core.'/templates/base.html.twig');
        self::assertSame(1, preg_match('#<script type="speculationrules">.*?</script>#s', $template, $match));
        self::assertNotNull(json_decode(strip_tags($match[0])));

        $result = HtmlMinifier::compress("<!DOCTYPE html><html><head>\n  ".$match[0]."\n</head><body></body></html>");

        self::assertStringContainsString($match[0], $result);
    }
}
