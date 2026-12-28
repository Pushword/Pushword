<?php

declare(strict_types=1);

namespace Pushword\Core\Component\EntityFilter\Filter;

final class MarkdownProtectCodeBlock
{
    /** An attribute line directly under a closing fence, as opposed to a Twig tag or comment. */
    public const string ATTRIBUTE_LINE = '\n\{(?:[.#]|[a-z][\w:.-]*=)[^{}\n]*(?<!#)\}[ \t]*';

    /**
     * @var array<string, string>
     */
    private array $codeBlocks = [];

    public function protect(mixed $text): string
    {
        $i = 0;
        $codeBlocks = [];
        $replacer = static function (array $matches) use (&$codeBlocks, &$i): string {
            $placeholder = '___CODE_BLOCK_PLACEHOLDER_'.($i++).'___';
            $codeBlocks[$placeholder] = trim($matches[0]); // @phpstan-ignore argument.type

            return $placeholder."\n\n";
        };

        $patterns = [
            // An attribute line closed by a blank line belongs to the code, any other to the text below.
            '/^```(.*?)```(?:'.self::ATTRIBUTE_LINE.'(?=\n\n|\s*\z))?(\n\n|$)/ms',
            '/^<pre(?:\s[^>]*)?>.*?<\/pre>(\n\n|$)/ms',
        ];

        foreach ($patterns as $pattern) {
            $text = preg_replace_callback($pattern, $replacer, $text) ?? $text; // @phpstan-ignore argument.type
        }

        $this->codeBlocks = $codeBlocks;

        assert(is_string($text));

        return $text;
    }

    public function restoreString(string $text): string
    {
        foreach ($this->codeBlocks as $placeholder => $codeBlock) {
            $text = str_replace($placeholder, $codeBlock, $text);
        }

        return $text;
    }

    /**
     * @param string[] $textParts
     *
     * @return string[]
     */
    public function restore(array $textParts): array
    {
        if ([] === $this->codeBlocks) {
            return $textParts;
        }

        foreach ($this->codeBlocks as $placeholder => $codeBlock) {
            $textParts = str_replace($placeholder, $codeBlock, $textParts);
        }

        return array_map(function (string $textPart): string {
            if (str_starts_with($textPart, '___CODE_BLOCK_PLACEHOLDER_')) {
                return $this->codeBlocks[$textPart] ?? $textPart;
            }

            return $textPart;
        }, $textParts);
    }
}
