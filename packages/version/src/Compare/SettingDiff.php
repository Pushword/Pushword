<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

/**
 * Tells what differs between the settings of two blocks, down to the entry of a
 * list that was edited, added or removed.
 *
 * @phpstan-import-type Settings from BlockSettings
 *
 * @phpstan-type Setting array{label: string, before: string, after: string}
 */
final class SettingDiff
{
    /** Between the name of a list, the place of an entry and what that entry holds. */
    public const string WITHIN = ' › ';

    /**
     * @param Settings $before
     * @param Settings $after
     *
     * @return list<Setting>
     */
    public static function between(array $before, array $after): array
    {
        return self::entries('', $before, $after);
    }

    public static function text(mixed $value): string
    {
        return match (true) {
            \is_bool($value) => $value ? '✓' : '✗',
            \is_scalar($value) => (string) $value,
            \is_array($value) => implode(
                array_any($value, static fn (mixed $entry): bool => \is_array($entry)) ? ' · ' : ', ',
                array_filter(array_map(self::text(...), $value), static fn (string $text): bool => '' !== $text),
            ),
            default => '',
        };
    }

    /** @return list<Setting> */
    private static function values(string $label, mixed $before, mixed $after): array
    {
        if (\is_array($before) && \is_array($after)) {
            return array_is_list($before) && array_is_list($after)
                ? self::lists($label.self::WITHIN, $before, $after)
                : self::entries($label.self::WITHIN, $before, $after);
        }

        [$old, $new] = [self::text($before), self::text($after)];

        return $old === $new ? [] : [['label' => $label, 'before' => $old, 'after' => $new]];
    }

    /**
     * @param array<array-key, mixed> $before
     * @param array<array-key, mixed> $after
     *
     * @return list<Setting>
     */
    private static function entries(string $prefix, array $before, array $after): array
    {
        return array_merge(...array_map(
            static fn (int|string $name): array => self::values(
                $prefix.('' === $prefix ? $name : BlockSettings::LABELS[$name] ?? $name),
                $before[$name] ?? null,
                $after[$name] ?? null,
            ),
            array_keys($before + $after),
        ));
    }

    /**
     * @param list<mixed> $before
     * @param list<mixed> $after
     *
     * @return list<Setting>
     */
    private static function lists(string $prefix, array $before, array $after): array
    {
        $changes = [];
        [$i, $j] = [0, 0];
        $same = static fn (mixed $old, mixed $new): bool => $old === $new;
        foreach ([...Sequence::matches($before, $after, $same), [\count($before), \count($after)]] as [$nextBefore, $nextAfter]) {
            $removed = \array_slice($before, $i, $nextBefore - $i);
            $added = \array_slice($after, $j, $nextAfter - $j);
            // As many on both sides: each was edited where it stands.
            $inPlace = \count($removed) === \count($added);
            $edited = static fn (mixed $old, mixed $new): bool => $inPlace || Sequence::similar(self::text($old), self::text($new));
            foreach (Sequence::matches($removed, $added, $edited) as [$from, $to]) {
                $changes = [...$changes, ...self::values($prefix.($j + $to + 1), $removed[$from], $added[$to])];
                unset($removed[$from], $added[$to]);
            }

            foreach ($removed as $from => $value) {
                $changes = [...$changes, ...self::values($prefix.($i + $from + 1), $value, null)];
            }

            foreach ($added as $to => $value) {
                $changes = [...$changes, ...self::values($prefix.($j + $to + 1), null, $value)];
            }

            [$i, $j] = [$nextBefore + 1, $nextAfter + 1];
        }

        return $changes;
    }
}
