<?php

declare(strict_types=1);

namespace Pushword\Version\Tests\Compare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Pushword\Version\Compare\SettingDiff;

#[Group('unit')]
final class SettingDiffTest extends TestCase
{
    /**
     * @param array<string, string|array<array-key, mixed>> $before
     * @param array<string, string|array<array-key, mixed>> $after
     * @param list<string>                                  $expected
     */
    #[DataProvider('settings')]
    public function testBetween(array $before, array $after, array $expected): void
    {
        self::assertSame($expected, array_map(
            static fn (array $setting): string => $setting['label'].': '.$setting['before'].' > '.$setting['after'],
            SettingDiff::between($before, $after),
        ));
    }

    /** @return iterable<string, array{array<string, string|array<array-key, mixed>>, array<string, string|array<array-key, mixed>>, list<string>}> */
    public static function settings(): iterable
    {
        $points = static fn (string ...$names): array => ['points' => array_map(
            static fn (string $name): array => ['title' => $name, 'lat' => 45.5, 'kind' => 'mountain hut'],
            array_values($names),
        )];

        yield 'nothing' => [[], [], []];
        yield 'same' => [['a' => '1', 'b' => ['x' => 1]], ['a' => '1', 'b' => ['x' => 1]], []];
        yield 'edited, removed, added' => [['a' => '1', 'b' => '2'], ['a' => '3', 'c' => '4'], ['a: 1 > 3', 'b: 2 > ', 'c:  > 4']];
        yield 'entry of a map, named in words when it has a name' => [['a' => ['title' => 'x', 'n' => 1]], ['a' => ['title' => 'y', 'n' => 2]], ['a › versionSettingTitle: x > y', 'a › n: 1 > 2']];
        yield 'a setting keeps the name it came with' => [['title' => '1'], ['title' => '2'], ['title: 1 > 2']];
        yield 'entry of a list edited' => [$points('Goûter', 'Nice'), $points('Goûter', 'Rome'), ['points › 2 › versionSettingTitle: Nice > Rome']];
        yield 'entry of a list added first' => [$points('Goûter', 'Nice'), $points('Tours', 'Goûter', 'Nice'), ['points › 1:  > Tours, 45.5, mountain hut']];
        yield 'entry of a list removed first' => [$points('Tours', 'Goûter', 'Nice'), $points('Goûter', 'Nice'), ['points › 1: Tours, 45.5, mountain hut > ']];
        yield 'entry of a list removed after a kept one' => [$points('Goûter', 'Tours', 'Nice'), $points('Goûter', 'Nice'), ['points › 2: Tours, 45.5, mountain hut > ']];
        yield 'entries swapped' => [$points('Goûter', 'Nice'), $points('Nice', 'Goûter'), ['points › 1: Goûter, 45.5, mountain hut > ', 'points › 2:  > Goûter, 45.5, mountain hut']];
        yield 'one entry edited beside a new one' => [
            ['list' => ['start', 'The old blue door', 'end']],
            ['list' => ['start', 'Something', 'The new blue door', 'end']],
            ['list › 3: The old blue door > The new blue door', 'list › 2:  > Something'],
        ];
        yield 'two entries edited, one of them twice' => [
            ['list' => [['x' => 'a', 'y' => 'b'], ['x' => 'c']]],
            ['list' => [['x' => 'd', 'y' => 'e'], ['x' => 'f']]],
            ['list › 1 › x: a > d', 'list › 1 › y: b > e', 'list › 2 › x: c > f'],
        ];
        yield 'two entries removed' => [['list' => ['one', 'two', 'three']], ['list' => ['three']], ['list › 1: one > ', 'list › 2: two > ']];
        yield 'an empty entry removed' => [['list' => ['one', '']], ['list' => ['one']], []];
        yield 'an empty entry added' => [['list' => ['one']], ['list' => ['one', '']], []];
        yield 'nothing in common' => [['list' => ['one']], ['list' => ['two', 'three']], ['list › 1: one > ', 'list › 1:  > two', 'list › 2:  > three']];
        yield 'keys in another order' => [['a' => ['x' => 1, 'y' => 2]], ['a' => ['y' => 2, 'x' => 1]], []];
        yield 'a list become a map' => [['a' => ['x']], ['a' => ['k' => 'x']], ['a › 0: x > ', 'a › k:  > x']];
        yield 'a list replaced by an expression' => [['a' => [['x', 'y'], ['z']]], ['a' => 'page.points'], ['a: x, y · z > page.points']];
        yield 'an empty list filled' => [['a' => []], ['a' => ['x']], ['a › 1:  > x']];
    }

    #[DataProvider('values')]
    public function testText(mixed $value, string $expected): void
    {
        self::assertSame($expected, SettingDiff::text($value));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function values(): iterable
    {
        yield 'text' => ['a', 'a'];
        yield 'number' => [4.5, '4.5'];
        yield 'yes' => [true, '✓'];
        yield 'no' => [false, '✗'];
        yield 'nothing' => [null, ''];
        yield 'list' => [['a', '', null, 0], 'a, 0'];
        yield 'list of lists' => [[['a', 'b'], [], ['c']], 'a, b · c'];
    }
}
