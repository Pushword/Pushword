<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Model;

/**
 * What differs between two versions of a carousel, told slide by slide.
 *
 * @phpstan-type Change array{path: non-empty-list<int|string>, type: string, before: ?string, after: ?string}
 * @phpstan-type SlideChange array{before: ?int, after: ?int, changes: list<Change>}
 */
final readonly class SpecDiff
{
    public const string COLOR = 'color';

    public const string DATE = 'date';

    /** A figure the picture of the slide tells better. */
    public const string MEASURE = 'measure';

    public const string TEXT = 'text';

    /** One of the values a field offers, which a template can translate. */
    public const string WORD = 'word';

    private const array COLORS = ['accent', 'bg', 'color', 'highlight', 'text'];

    private const array WORDS = [
        'align', 'background', 'creatorOnSlides', 'creatorOrientation', 'font', 'imageLayout', 'layout', 'status', 'style', 'type',
    ];

    /** Settings that change how every slide looks. */
    private const array APPEARANCE = [
        'background', 'counter', 'creator', 'creatorOnSlides', 'creatorOrientation', 'fontPairing', 'format', 'palette', 'template',
    ];

    /** @var list<Change> */
    public array $settings;

    /** @var list<SlideChange> slides that differ, by their index on each side */
    public array $slides;

    /**
     * @param array<array-key, mixed> $before
     * @param array<array-key, mixed> $after
     */
    public function __construct(array $before, array $after)
    {
        [$oldSlides, $newSlides] = [self::slidesOf($before), self::slidesOf($after)];
        unset($before['slides'], $after['slides']);

        $this->settings = self::changes($before, $after);
        $slides = self::compareSlides($oldSlides, $newSlides);
        $isRestyled = array_any($this->settings, static fn (array $change): bool => \in_array($change['path'][0], self::APPEARANCE, true));
        if ($isRestyled && [] !== $oldSlides && $oldSlides[0] === ($newSlides[0] ?? null)) {
            // The first slide shows what a new palette or font does to all of them.
            array_unshift($slides, ['before' => 0, 'after' => 0, 'changes' => []]);
        }

        $this->slides = $slides;
    }

    /**
     * @param array<array-key, mixed> $spec
     *
     * @return list<array<array-key, mixed>>
     */
    private static function slidesOf(array $spec): array
    {
        $slides = $spec['slides'] ?? null;

        return \is_array($slides) ? array_values(array_filter($slides, is_array(...))) : [];
    }

    /**
     * Slides carry no identifier: those that stayed the same at both ends are
     * matched, so one added or removed does not make all the next ones differ.
     *
     * @param list<array<array-key, mixed>> $old
     * @param list<array<array-key, mixed>> $new
     *
     * @return list<SlideChange>
     */
    private static function compareSlides(array $old, array $new): array
    {
        [$oldEnd, $newEnd] = [\count($old), \count($new)];
        $start = 0;
        while ($start < min($oldEnd, $newEnd) && $old[$start] === $new[$start]) {
            ++$start;
        }

        while (min($oldEnd, $newEnd) > $start && $old[$oldEnd - 1] === $new[$newEnd - 1]) {
            --$oldEnd;
            --$newEnd;
        }

        $slides = [];
        for ($index = $start; $index < max($oldEnd, $newEnd); ++$index) {
            $before = $index < $oldEnd ? $index : null;
            $after = $index < $newEnd ? $index : null;
            $changes = null === $before || null === $after ? [] : self::changes($old[$before], $new[$after]);
            if (null === $before || null === $after || [] !== $changes) {
                $slides[] = ['before' => $before, 'after' => $after, 'changes' => $changes];
            }
        }

        return $slides;
    }

    /**
     * @param array<array-key, mixed> $before
     * @param array<array-key, mixed> $after
     * @param list<int|string>        $path
     *
     * @return list<Change>
     */
    private static function changes(array $before, array $after, array $path = []): array
    {
        $changes = [];
        foreach (array_keys($before + $after) as $key) {
            [$old, $new] = [$before[$key] ?? null, $after[$key] ?? null];
            if ($old === $new) {
                continue;
            }

            $here = [...$path, $key];
            if ((self::isNested($old) || self::isNested($new)) && ! \is_scalar($old) && ! \is_scalar($new)) {
                array_push($changes, ...self::changes((array) $old, (array) $new, $here));

                continue;
            }

            $changes[] = ['path' => $here, 'type' => self::typeOf($key, $new ?? $old), 'before' => self::text($old), 'after' => self::text($new)];
        }

        return $changes;
    }

    /** Whether a value holds fields of its own, unlike a list of words. */
    private static function isNested(mixed $value): bool
    {
        return \is_array($value) && [] !== $value && (! array_is_list($value) || array_any($value, static fn (mixed $item): bool => \is_array($item)));
    }

    private static function typeOf(int|string $key, mixed $value): string
    {
        return match (true) {
            \is_int($value), \is_float($value) => self::MEASURE,
            \is_bool($value), \in_array($key, self::WORDS, true) => self::WORD,
            \in_array($key, self::COLORS, true) => self::COLOR,
            'plannedAt' === $key => self::DATE,
            default => self::TEXT,
        };
    }

    private static function text(mixed $value): ?string
    {
        if (\is_array($value)) {
            $words = [];
            array_walk_recursive($value, static function (mixed $word) use (&$words): void {
                $words[] = self::text($word);
            });

            return implode(', ', $words);
        }

        return match (true) {
            \is_bool($value) => $value ? 'yes' : 'no',
            \is_scalar($value) => (string) $value,
            default => null,
        };
    }
}
