<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

use Pushword\Core\Utils\MarkdownUtils;

use function Safe\preg_match;
use function Safe\preg_match_all;

/**
 * One block of a Markdown body, with the byte range it covers in its source, so
 * a block can be replaced while the rest of the body stays byte-identical.
 */
final readonly class MarkdownBlock
{
    private function __construct(
        public string $text,
        public int $start,
        public int $end,
    ) {
    }

    /**
     * Cuts where the block editor does (`MarkdownUtils.chunkMarkdown()` in
     * admin-block-editor): on blank lines, outside fenced code and list items.
     *
     * @return list<self>
     */
    public static function split(string $markdown): array
    {
        $fences = self::fencedRanges($markdown);
        $blocks = [];
        $start = 0;

        preg_match_all('/\n\s*\n+/', $markdown, $separators, \PREG_OFFSET_CAPTURE);
        /** @var list<array{string, int}> $gaps */
        $gaps = $separators[0] ?? [];
        foreach ($gaps as [$separator, $offset]) {
            if (array_any($fences, static fn (array $fence): bool => $offset >= $fence[0] && $offset < $fence[1])) {
                continue;
            }

            $next = $offset + \strlen($separator);
            if (self::continuesListItem(substr($markdown, $start, $offset - $start), substr($markdown, $next))) {
                continue;
            }

            $blocks[] = self::between($markdown, $start, $offset);
            $start = $next;
        }

        $blocks[] = self::between($markdown, $start, \strlen($markdown));

        return array_values(array_filter($blocks));
    }

    public function kind(): string
    {
        $lines = explode("\n", $this->text);
        if (isset($lines[1]) && MarkdownUtils::startWithAttribute($lines[0])) {
            array_shift($lines);
        }

        $text = ltrim(implode("\n", $lines));

        return match (true) {
            1 === preg_match('/^\{\{\s*gallery\s*\(/', $text) => 'gallery',
            str_starts_with($text, '![') => 'image',
            default => MarkdownUtils::detectMarkdownBlockType($text),
        };
    }

    private static function between(string $markdown, int $start, int $end): ?self
    {
        $text = substr($markdown, $start, $end - $start);
        if ('' === trim($text)) {
            return null;
        }

        $start += \strlen($text) - \strlen(ltrim($text, "\r\n"));
        $text = trim($text, "\r\n");

        return new self(str_replace("\r\n", "\n", $text), $start, $start + \strlen($text));
    }

    /** Whether the text after a blank line still belongs to the list the chunk opens. */
    private static function continuesListItem(string $chunk, string $rest): bool
    {
        $lines = explode("\n", $chunk, 3);
        $itemLine = MarkdownUtils::startWithAttribute($lines[0]) ? ($lines[1] ?? '') : $lines[0];
        if (1 !== preg_match('/^( *(?:[-*+]|\d{1,9}[.)]) +)\S/', $itemLine, $item)
            || 1 !== preg_match('/^( *)\S/', $rest, $next)) {
            return false;
        }

        return \strlen($next[1] ?? '') >= \strlen($item[1] ?? '');
    }

    /** @return list<array{int, int}> the ranges covered by fenced code, end excluded */
    private static function fencedRanges(string $markdown): array
    {
        $ranges = [];
        $open = null;
        $offset = 0;
        foreach (explode("\n", $markdown) as $line) {
            if (1 === preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $fence)) {
                [$marker, $info] = [$fence[1] ?? '', $fence[2] ?? ''];
                if (null === $open) {
                    // A backtick fence cannot hold a backtick in its info string: that is inline code.
                    if ('~' === $marker[0] || ! str_contains($info, '`')) {
                        $open = [$marker, $offset];
                    }
                } elseif ($marker[0] === $open[0][0] && \strlen($marker) >= \strlen($open[0]) && '' === trim($info)) {
                    $ranges[] = [$open[1], $offset + \strlen($line)];
                    $open = null;
                }
            }

            $offset += \strlen($line) + 1;
        }

        if (null !== $open) {
            $ranges[] = [$open[1], \strlen($markdown)];
        }

        return $ranges;
    }
}
