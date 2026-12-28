<?php

declare(strict_types=1);

namespace Pushword\Core\Utils;

use Pushword\Core\Component\EntityFilter\Filter\MarkdownProtectCodeBlock;
use Pushword\Core\Entity\Page;

use function Safe\preg_replace;

final class MarkdownUtils
{
    public static function normalizeNewLine(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);
        $text = str_replace("\r", "\n", $text);

        // small fix for prettier
        $text = str_replace("}\n\n<", "}\n<", $text);

        return $text;
    }

    public static function startWithAttribute(string $firstLine): bool
    {
        $line = trim($firstLine);

        if (str_starts_with($line, '{#') && (str_ends_with($line, '#}') || ! str_ends_with($line, '}'))) {
            return false; // it's a twig comment
        }

        return
            str_starts_with($line, '{')
            && str_ends_with($line, '}')
            && ! str_starts_with($line, '{{')
            && ! str_starts_with($line, '{%')
        ;
    }

    public static function isItCodeBlock(string $text): bool
    {
        $text = trim($text);

        return str_starts_with($text, '```') && 1 === preg_match('/```(?:'.MarkdownProtectCodeBlock::ATTRIBUTE_LINE.')?$/D', $text);
    }

    public static function isItRawBlock(string $text): bool
    {
        $text = trim($text);

        return str_starts_with($text, '{') || str_starts_with($text, '<') || str_starts_with($text, '-->');
    }

    public static function mayContainNotice(string $text): bool
    {
        // A notice can be nested in a list or another quote.
        return str_contains($text, '[!') && 1 === preg_match('/>[ \t]*\[![a-z][a-z0-9_-]*\](?=\s|$)/i', $text);
    }

    public static function detectMarkdownBlockType(string $text): string
    {
        $text = trim($text);

        if (preg_match('/^#{1,6}\s/', $text) > 0) {
            return 'header';
        }

        if (preg_match('/^[-*+]\s/', $text) > 0 || preg_match('/^\d+\.\s/', $text) > 0) {
            return 'list';
        }

        if (str_starts_with($text, '>')) {
            return 'quote';
        }

        if (self::isItCodeBlock($text)) {
            return 'code';
        }

        if (str_starts_with($text, '|')) {
            return 'table';
        }

        if (self::isItRawBlock($text)) {
            return 'raw';
        }

        return 'paragraph';
    }

    /**
     * @return string[]
     */
    public static function prepareText(string $text): array
    {
        $text = self::normalizeNewLine($text);
        $codeBlockProtector = new MarkdownProtectCodeBlock();
        $text = $codeBlockProtector->protect($text);
        // Collapse multiple blank lines so a block never starts with a leftover empty line
        // (otherwise its leading `{#id}` attribute is not detected). Code blocks are already
        // protected as single-line placeholders, so their content is unaffected.
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        $textPartList = explode("\n\n", $text);

        return $codeBlockProtector->restore($textPartList);
    }

    public static function hasAnchor(string $text, string $anchor): bool
    {
        $escapedAnchor = preg_quote($anchor, '/');

        // Check markdown-style: {#anchor} or {.class #anchor}
        if (preg_match('/\{[^}]*#'.$escapedAnchor.'(?:\s|\})/', $text) > 0) {
            return true;
        }

        // Check HTML-style: id="anchor", id='anchor', or id=anchor (not data-id or other variants)
        return preg_match('/(?<![a-zA-Z0-9_-])id=(?:["\']'.$escapedAnchor.'["\']|'.$escapedAnchor.'(?:\s|>|$))/', $text) > 0;
    }

    /**
     * @param string[] $on types de blocs markdown à cibler (ex: ['header', 'paragraph'])
     */
    public static function addAnchor(Page $page, string $anchor, string $regex, array $on = ['header'], ?callable $outputCallback = null): void
    {
        $text = $page->mainContent;

        if (self::hasAnchor($text, $anchor)) {
            return;
        }

        $textPartList = self::prepareText($text);

        $modified = false;
        $modifiedText = '';

        foreach ($textPartList as $textPart) {
            if ($modified) {
                $modifiedText .= $textPart."\n\n";

                continue;
            }

            $lines = explode("\n", $textPart);
            $attribute = '';
            if (self::startWithAttribute($lines[0])) {
                $attribute = $lines[0];
                unset($lines[0]);
            }

            // Skip blocks that already have any anchor
            if (str_contains($attribute, '#')) {
                $modifiedText .= $textPart."\n\n";

                continue;
            }

            $blockText = implode("\n", $lines);
            $blockType = self::detectMarkdownBlockType($blockText);
            if (! \in_array($blockType, $on, true)) {
                $modifiedText .= $textPart."\n\n";

                continue;
            }

            // Vérifier si le bloc correspond à la regex
            if (preg_match($regex, $blockText) > 0) {
                // Ajouter l'ancre avant le bloc
                $attribute = '' === $attribute ? '{#'.$anchor.'}' : trim($attribute, '}').' #'.$anchor.'}';
                $modifiedText .= $attribute."\n".$blockText."\n\n";

                if (null !== $outputCallback) {
                    $outputCallback($page->host.'/'.$page->slug.' : '.$blockType.' updated with anchor `'.$anchor.'`');
                }

                $modified = true;

                continue;
            }

            $modifiedText .= $textPart."\n\n";
        }

        if ($modified) {
            $page->mainContent = $modifiedText;
        }
    }
}
