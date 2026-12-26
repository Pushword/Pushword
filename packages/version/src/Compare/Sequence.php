<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

use Closure;

use function Safe\preg_match_all;

final class Sequence
{
    /** Past this table size, what the shared start and end leave counts as replaced. */
    private const int MAX_CELLS = 1_000_000;

    private const float SIMILAR = 0.4;

    /**
     * The longest run of pairs found in both lists, in order.
     *
     * @template T
     *
     * @param list<T>             $before
     * @param list<T>             $after
     * @param Closure(T, T): bool $equals
     *
     * @return list<array{int, int}> indexes in $before and $after
     */
    public static function matches(array $before, array $after, Closure $equals): array
    {
        [$endBefore, $endAfter] = [\count($before), \count($after)];
        $head = [];
        $start = 0;
        while ($start < $endBefore && $start < $endAfter && $equals($before[$start], $after[$start])) {
            $head[] = [$start, $start];
            ++$start;
        }

        $tail = [];
        while ($endBefore > $start && $endAfter > $start && $equals($before[$endBefore - 1], $after[$endAfter - 1])) {
            $tail[] = [--$endBefore, --$endAfter];
        }

        return [...$head, ...self::table($before, $after, $equals, $start, $endBefore, $endAfter), ...array_reverse($tail)];
    }

    /** Whether two texts share enough words to read as one edited text. */
    public static function similar(string $before, string $after): bool
    {
        $wordsBefore = self::words($before);
        $wordsAfter = self::words($after);
        $total = array_sum($wordsBefore) + array_sum($wordsAfter);
        if (0 === $total) {
            return false;
        }

        $common = 0;
        foreach (array_intersect_key($wordsBefore, $wordsAfter) as $word => $count) {
            $common += min($count, $wordsAfter[$word]);
        }

        return 2 * $common / $total >= self::SIMILAR;
    }

    /**
     * @template T
     *
     * @param list<T>             $before
     * @param list<T>             $after
     * @param Closure(T, T): bool $equals
     *
     * @return list<array{int, int}>
     */
    private static function table(array $before, array $after, Closure $equals, int $start, int $endBefore, int $endAfter): array
    {
        if (($endBefore - $start) * ($endAfter - $start) > self::MAX_CELLS) {
            return [];
        }

        $lengths = [$endBefore => array_fill($start, $endAfter - $start + 1, 0)];
        for ($i = $endBefore - 1; $i >= $start; --$i) {
            $row = [$endAfter => 0];
            for ($j = $endAfter - 1; $j >= $start; --$j) {
                $row[$j] = $equals($before[$i], $after[$j])
                    ? $lengths[$i + 1][$j + 1] + 1
                    : max($lengths[$i + 1][$j], $row[$j + 1]);
            }

            $lengths[$i] = $row;
        }

        $pairs = [];
        [$i, $j] = [$start, $start];
        while ($i < $endBefore && $j < $endAfter) {
            if ($equals($before[$i], $after[$j])) {
                $pairs[] = [$i++, $j++];
            } elseif ($lengths[$i + 1][$j] >= $lengths[$i][$j + 1]) {
                ++$i;
            } else {
                ++$j;
            }
        }

        return $pairs;
    }

    /** @return array<string, int> */
    private static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $matches);
        /** @var list<string> $words */
        $words = $matches[0] ?? [];

        return array_count_values($words);
    }
}
