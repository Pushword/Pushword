<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Service;

use Imagick;
use ImagickDraw;
use Pushword\Repurpose\Model\LaidOutText;
use Pushword\Repurpose\Model\TextLine;
use RuntimeException;

/**
 * Lays out a text block into a fixed frame, entirely in PHP, so overflow becomes
 * a validation error before anything is rendered.
 *
 * Two things the naïve version gets wrong, both handled here:
 *
 * - **Units.** GD's `imagettfbbox` sizes in *points*; SVG/CSS `font-size` is in
 *   *pixels* (72/96). GD measurements apply `cssPx × {@see self::PT_PER_PX}`;
 *   ImageMagick measures at the CSS pixel size directly. Both return widths in
 *   the SVG frame's pixel space.
 * - **Binding.** Each line records the pixel width measured for it. The renderer
 *   emits that as `textLength` with `lengthAdjust="spacingAndGlyphs"`, so the
 *   browser renders the line at exactly this width — layout is contractual, not
 *   "hopefully close".
 *
 * The wrap is a plain greedy word wrap. We compute it directly because we need
 * each final line's pixel width for `textLength`.
 */
final class TextLayout
{
    /** points per CSS pixel: 72/96. */
    public const float PT_PER_PX = 0.75;

    /**
     * Shrink-to-fit: wrap at the start size, and if the block is taller than the
     * frame, step the size down until it fits or reaches the minimum. If it still
     * overflows at the minimum size, lay it out anyway and flag it.
     */
    public function layout(
        string $text,
        string $fontFile,
        float $maxWidthPx,
        float $maxHeightPx,
        float $startSizePx = 96.0,
        float $minSizePx = 24.0,
        float $lineHeightFactor = 1.2,
    ): LaidOutText {
        $text = trim($text);
        if ('' === $text) {
            return new LaidOutText([], $startSizePx, $startSizePx * $lineHeightFactor, false);
        }

        for ($size = $startSizePx; $size >= $minSizePx; --$size) {
            $lines = $this->wrap($text, $fontFile, $size, $maxWidthPx);
            $lineHeight = $size * $lineHeightFactor;
            $fitsHeight = \count($lines) * $lineHeight <= $maxHeightPx;
            $fitsWidth = $this->widest($lines) <= $maxWidthPx + 0.5;

            if ($fitsHeight && $fitsWidth) {
                return new LaidOutText($lines, $size, $lineHeight, false);
            }
        }

        $lines = $this->wrap($text, $fontFile, $minSizePx, $maxWidthPx);

        return new LaidOutText($lines, $minSizePx, $minSizePx * $lineHeightFactor, true);
    }

    /**
     * Greedy word wrap at a fixed size, honouring explicit newlines between
     * paragraphs. Each returned line carries its measured pixel width.
     *
     * @return TextLine[]
     */
    public function wrap(string $text, string $fontFile, float $cssPx, float $maxWidthPx): array
    {
        $text = trim($text);
        if ('' === $text) {
            return [];
        }

        $text = $this->glueTerminalPunctuation($text);

        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [$text] as $paragraph) {
            $this->wrapParagraph($paragraph, $fontFile, $cssPx, $maxWidthPx, $lines);
        }

        return $lines;
    }

    /**
     * Replace the space before `? ! ; : »` (and after `«`) with a no-break space
     * so detached punctuation never wraps alone — "Naxos ou Paros ?" must not
     * break into a widowed "?". French typography wants the space; NBSP keeps it
     * while making the pair one wrap unit (the ASCII-only `\s+` splitter leaves
     * U+00A0 untouched, and it measures like a normal space).
     */
    private function glueTerminalPunctuation(string $text): string
    {
        $text = (string) preg_replace('/ +([?!;:»])/u', "\u{00A0}$1", $text);

        return (string) preg_replace('/(«) +/u', "$1\u{00A0}", $text);
    }

    /**
     * @param TextLine[] $lines
     */
    private function wrapParagraph(string $paragraph, string $fontFile, float $cssPx, float $maxWidthPx, array &$lines): void
    {
        $words = preg_split('/\s+/', trim($paragraph), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        if ([] === $words) {
            $lines[] = new TextLine('', 0.0);

            return;
        }

        $current = array_shift($words);
        foreach ($words as $word) {
            $candidate = $current.' '.$word;
            if ($this->measureWidth($candidate, $fontFile, $cssPx) > $maxWidthPx) {
                $lines[] = new TextLine($current, $this->measureWidth($current, $fontFile, $cssPx));
                $current = $word;
            } else {
                $current = $candidate;
            }
        }

        $lines[] = new TextLine($current, $this->measureWidth($current, $fontFile, $cssPx));
    }

    /**
     * Width in CSS pixels of a string at a given CSS font size.
     */
    public function measureWidth(string $text, string $fontFile, float $cssPx): float
    {
        if ('' === $text) {
            return 0.0;
        }

        // Concurrent GD/FreeType calls corrupt the Zend heap in PHP 8.6 ZTS.
        if ((bool) \PHP_ZTS && \PHP_VERSION_ID >= 80600) {
            if (! class_exists(Imagick::class)) {
                throw new RuntimeException('Repurpose requires Imagick on PHP 8.6 ZTS.');
            }

            $draw = new ImagickDraw();
            $draw->setFont($fontFile);
            $draw->setFontSize($cssPx);
            $metrics = (new Imagick())->queryFontMetrics($draw, $text);

            return $metrics['textWidth'];
        }

        $box = imagettfbbox($cssPx * self::PT_PER_PX, 0, $fontFile, $text);
        if (false === $box) {
            return 0.0;
        }

        $right = $box[2] ?? 0;
        $left = $box[0] ?? 0;
        if (! \is_int($right) || ! \is_int($left)) {
            return 0.0;
        }

        return abs($right - $left);
    }

    /**
     * @param TextLine[] $lines
     */
    private function widest(array $lines): float
    {
        $max = 0.0;
        foreach ($lines as $line) {
            $max = max($max, $line->width);
        }

        return $max;
    }
}
