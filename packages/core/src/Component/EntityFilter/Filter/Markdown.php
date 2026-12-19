<?php

declare(strict_types=1);

namespace Pushword\Core\Component\EntityFilter\Filter;

use Exception;
use Pushword\Core\Component\EntityFilter\Attribute\AsFilter;
use Pushword\Core\Component\EntityFilter\Manager;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\LinkProvider;
use Pushword\Core\Service\Markdown\MarkdownParser;
use Pushword\Core\Utils\MarkdownUtils;

use function Safe\preg_replace;

/**
 * Name is misleading, it's not a markdown filter, it's a twig-markdown filter.
 */
#[AsFilter]
class Markdown implements FilterInterface
{
    public function __construct(
        private readonly MarkdownParser $markdownParser,
        private readonly ?LinkProvider $linkProvider = null,
    ) {
    }

    public function apply(mixed $propertyValue, Page $page, Manager $manager, string $property = ''): mixed
    {
        assert(is_scalar($propertyValue));

        return $this->render((string) $propertyValue, $manager);
    }

    private function render(string $text, Manager $manager): string
    {
        // Convert inline heading attributes `## Title {#id}` to block syntax `{#id}\n## Title`
        $text = preg_replace('/^(#{1,6}\s.+?)[\t ]*(\{[#.][^}]+(?<!#)\})\h*\r?$/mu', "$2\n$1", $text);

        $textPartList = array_values(MarkdownUtils::prepareText($text));

        if ($this->markdownParser->hasNativeMarkdown()) {
            return $this->renderNativeBatch($textPartList, $manager);
        }

        $filteredText = '';
        $blocks = [];
        foreach ($textPartList as $index => $textPart) {
            // Flush before Twig can change the render context. Keep image invalidation
            // local to the image and never cache raw HTML as a Markdown paragraph.
            $group = ! $this->needsTwigProtection($textPart)
                && ! str_contains($textPart, '![')
                && ! MarkdownUtils::mayContainNotice($textPart)
                && ! MarkdownUtils::isItRawBlock($textPart);
            if (! $group && [] !== $blocks) {
                $filteredText .= $this->markdownParser->transformBlocks($blocks);
                $blocks = [];
            }

            try {
                [$content, $needsMarkdown] = $this->preparePart($textPart, $manager);
                if ($group) {
                    $blocks[$index] = $content;

                    continue;
                }

                $filteredText .= ($needsMarkdown ? $this->markdownParser->transform($content) : $content)."\n\n";
            } catch (Exception $e) {
                throw MarkdownParser::blockError($index, $textPart, $e);
            }
        }

        return [] === $blocks ? $filteredText : $filteredText.$this->markdownParser->transformBlocks($blocks);
    }

    /** @param list<string> $parts */
    private function renderNativeBatch(array $parts, Manager $manager): string
    {
        $prepared = [];
        $markdown = [];
        foreach ($parts as $index => $part) {
            try {
                [$content, $needsMarkdown] = $this->preparePart($part, $manager);
            } catch (Exception $e) {
                throw MarkdownParser::blockError($index, $part, $e);
            }

            $prepared[] = [$content, $needsMarkdown];
            if ($needsMarkdown) {
                $markdown[] = $content;
            }
        }

        $native = $this->markdownParser->renderNativeMany($markdown);
        if (! $this->linkProvider instanceof LinkProvider || ! $this->linkProvider->canRenderObfuscatedMarkdownLinkNatively()) {
            foreach ($markdown as $index => $source) {
                if (str_contains($source, '#[')) {
                    $native[$index] = null;
                }
            }
        }

        $markdownIndex = 0;
        $filteredText = '';
        foreach ($prepared as $index => [$content, $needsMarkdown]) {
            if ($needsMarkdown) {
                try {
                    $content = $native[$markdownIndex] ?? $this->markdownParser->transform($content);
                } catch (Exception $e) {
                    throw MarkdownParser::blockError($index, $parts[$index], $e);
                }

                ++$markdownIndex;
            }

            $filteredText .= $content."\n\n";
        }

        return $filteredText;
    }

    private function needsTwigProtection(string $text): bool
    {
        // Braces may start Twig or an attribute. Code delimiters must stay protected.
        return str_contains($text, '{') || str_contains($text, '`') || str_contains($text, '<pre');
    }

    /** @return array{string, bool} */
    private function preparePart(string $text, Manager $manager): array
    {
        $lines = explode("\n", $text);
        $attribute = '';
        if (MarkdownUtils::startWithAttribute($lines[0])) {
            $attribute = $lines[0];
            $attribute = str_replace('{#', '{id=', $attribute);
            unset($lines[0]);
        }

        $blockText = implode("\n", $lines);
        // Set aside from Twig, like an attribute line: in `{#id} text`, `{#` would open a Twig comment.
        $sameLineAttribute = $this->sameLineAttribute($blockText);
        $blockText = substr($blockText, \strlen($sameLineAttribute));

        $textFiltered = null;
        if (! MarkdownUtils::isItCodeBlock($blockText)) {
            $textFiltered = $blockText;
            if ($this->needsTwigProtection($blockText)) {
                $codeBlockProtector = new MarkdownProtectCodeBlock();
                $inlineCodeProtector = new MarkdownProtectInlineCode();
                $textFiltered = $codeBlockProtector->protect($blockText);
                $textFiltered = $inlineCodeProtector->protect($textFiltered);
                $textFiltered = preg_replace('/\{#([a-zA-Z0-9_-]+)\}/', '{id=$1}', $textFiltered);
                $textFiltered = $manager->applyFilters($textFiltered, ['twig']);
                assert(is_string($textFiltered));
                $textFiltered = $inlineCodeProtector->restore($textFiltered);
                $textFiltered = $codeBlockProtector->restoreString($textFiltered);
            }
        }

        if (null !== $textFiltered) {
            if ('' === $sameLineAttribute && MarkdownUtils::isItRawBlock($blockText)) {
                return [$textFiltered, false];
            }

            $textFiltered = trim($textFiltered);
            // $blockText = preg_replace('/^ +/m', '', $textFiltered);
            $blockText = $textFiltered;
        }

        $blockText = $this->fixTypo($sameLineAttribute.$blockText);

        return [trim($attribute."\n".$blockText), true];
    }

    /**
     * The `{.class} ` prefix of a `{.class} text` paragraph, or '' when the text has none.
     * Such a block starts with a brace, yet it is a Markdown paragraph, not a raw block.
     */
    private function sameLineAttribute(string $text): string
    {
        if (1 !== preg_match('/^(\{(?:[.#]|[a-z][a-z0-9_-]*=)[^{}\n]+\})[ \t]+(?=\S)/i', $text, $leadingAttribute)
            || ! MarkdownUtils::startWithAttribute($leadingAttribute[1])) {
            return '';
        }

        return $leadingAttribute[0];
    }

    private function fixTypo(string $text): string
    {
        // only when typing #, we are adding an insecable space wich breaks the markdown parser.
        $text = preg_replace('/^^(#{1,6})[\x{A0}]+/u', '$1 ', $text);

        // next lineto remove when https://github.com/thephpleague/commonmark/pull/1096 is merged
        $text = str_replace(' viewBox="', ' viewbox="', $text);

        return $text;
    }
}
