<?php

declare(strict_types=1);

namespace Pushword\Version\Tests\Compare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Version\Compare\Sequence;

final class SequenceTest extends TestCase
{
    /** @param list<array{int, int}> $expected */
    #[DataProvider('sequences')]
    public function testMatchesFindTheLongestCommonRun(string $before, string $after, array $expected): void
    {
        self::assertSame($expected, $this->pairs($before, $after));
    }

    /** @return iterable<string, array{string, string, list<array{int, int}>}> */
    public static function sequences(): iterable
    {
        yield 'nothing' => ['', '', []];
        yield 'emptied' => ['ab', '', []];
        yield 'identical' => ['ab', 'ab', [[0, 0], [1, 1]]];
        yield 'nothing shared' => ['ab', 'cd', []];
        yield 'inserted in the middle' => ['ab', 'axb', [[0, 0], [1, 2]]];
        yield 'removed from the middle' => ['axb', 'ab', [[0, 0], [2, 1]]];
        yield 'repeated item is matched once' => ['aa', 'a', [[0, 0]]];
        yield 'longest run wins over the first one' => ['xabcy', 'zcabz', [[1, 2], [2, 3]]];
        yield 'longest run after a shared start' => ['h1abc2', 'h3c4abc5', [[0, 0], [2, 4], [3, 5], [4, 6]]];
        yield 'shared start, middle and end' => ['a1b2c', 'a3b4c', [[0, 0], [2, 2], [4, 4]]];
    }

    public function testAHugeRewriteStillKeepsItsSharedEnds(): void
    {
        $before = 'a'.str_repeat('x', 1001).'b';
        $after = 'a'.str_repeat('y', 500).'x'.str_repeat('y', 500).'b';

        self::assertSame([[0, 0], [1002, 1002]], $this->pairs($before, $after));
    }

    #[DataProvider('texts')]
    public function testSimilar(string $before, string $after, bool $expected): void
    {
        self::assertSame($expected, Sequence::similar($before, $after));
        self::assertSame($expected, Sequence::similar($after, $before));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function texts(): iterable
    {
        yield 'no word at all' => ['---', '***', false];
        yield 'case is ignored' => ['Été chaud', 'ÉTÉ CHAUD', true];
        yield 'accents have a case too' => ['Été', 'ÉTÉ', true];
        yield 'two words out of five' => ['a b c d e', 'a b x y z', true];
        yield 'one word out of three' => ['a b c', 'a x y', false];
        yield 'a repeated word counts once per occurrence' => ['a a a b', 'a c d e', false];
    }

    /** @return list<array{int, int}> */
    private function pairs(string $before, string $after): array
    {
        $split = static fn (string $text): array => '' === $text ? [] : str_split($text);

        return Sequence::matches($split($before), $split($after), static fn (string $a, string $b): bool => $a === $b);
    }
}
