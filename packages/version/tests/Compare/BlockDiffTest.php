<?php

declare(strict_types=1);

namespace Pushword\Version\Tests\Compare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Version\Compare\BlockChange;
use Pushword\Version\Compare\BlockDiff;

final class BlockDiffTest extends TestCase
{
    /** @param list<string> $expected */
    #[DataProvider('edits')]
    public function testEachChangeIsNamedInTheOrderOfTheNewerBody(string $before, string $after, array $expected): void
    {
        self::assertSame($expected, array_map(
            static fn (BlockChange $change): string => $change->type.':'.($change->after ?? $change->before)?->text,
            new BlockDiff($before, $after)->changes,
        ));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function edits(): iterable
    {
        yield 'nothing' => ['', '', []];
        yield 'identical' => ["one\n\ntwo", "one\n\ntwo", ['unchanged:one', 'unchanged:two']];
        yield 'spacing between blocks is no change' => ["one\n\ntwo", "one\r\n\r\n\r\ntwo\n", ['unchanged:one', 'unchanged:two']];
        yield 'edited' => ['the old blue door', 'the new blue door', ['changed:the new blue door']];
        yield 'replaced' => ['one thing', 'something else', ['removed:one thing', 'added:something else']];
        yield 'added' => ["one\n\ntwo", "one\n\nnew\n\ntwo", ['unchanged:one', 'added:new', 'unchanged:two']];
        yield 'removed' => ["one\n\nold\n\ntwo", "one\n\ntwo", ['unchanged:one', 'removed:old', 'unchanged:two']];
        yield 'moved' => ["one\n\ntwo\n\nthree", "two\n\nthree\n\none", ['unchanged:two', 'unchanged:three', 'moved:one']];
        yield 'moved past a new block' => ["one\n\ntwo\n\nthree", "two\n\nnew here\n\nthree\n\none", ['unchanged:two', 'added:new here', 'unchanged:three', 'moved:one']];
        yield 'two blocks moved' => ["one\n\ntwo\n\nthree\n\nfour\n\nfive", "three\n\nfour\n\nfive\n\ntwo\n\none", ['unchanged:three', 'unchanged:four', 'unchanged:five', 'moved:two', 'moved:one']];
        yield 'edited after an insertion' => ['the old blue door', "intro\n\nthe new blue door", ['added:intro', 'changed:the new blue door']];
    }

    #[DataProvider('restorations')]
    public function testRestoringOneChangeLeavesTheRestUntouched(string $before, string $after, int $index, string $expected): void
    {
        self::assertSame($expected, new BlockDiff($before, $after)->restore($index));
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function restorations(): iterable
    {
        yield 'edited, with odd spacing around' => ["a\n\nthe old blue door\n\nb", "a\n\n\n\nthe new blue door\r\n\r\nb\n", 1, "a\n\n\n\nthe old blue door\r\n\r\nb\n"];
        yield 'added first' => ['a', "new\n\na", 0, 'a'];
        yield 'added in the middle' => ["a\n\nb", "a\n\nnew\n\nb\n", 1, "a\n\nb\n"];
        yield 'added last' => ['a', "a\n\nnew\n", 1, "a\n"];
        yield 'added alone' => ['', 'new', 0, ''];
        yield 'removed first' => ["old\n\na", 'a', 0, "old\n\na"];
        yield 'removed in the middle' => ["a\n\nold\n\nb", "a\n\nb\n", 1, "a\n\nold\n\nb\n"];
        yield 'removed last' => ["a\n\nold", "a\n", 1, "a\n\nold\n"];
        yield 'removed alone' => ['old', '', 0, 'old'];
        yield 'moved down' => ["one\n\ntwo\n\nthree", "two\n\nthree\n\none", 2, "one\n\ntwo\n\nthree"];
        yield 'moved up' => ["one\n\ntwo\n\nthree", "three\n\none\n\ntwo", 0, "one\n\ntwo\n\nthree"];
        yield 'unchanged' => ["a\n\nb", "a\n\nb", 0, "a\n\nb"];
        yield 'unknown' => ['a', 'b', 9, 'b'];
    }

    public function testRestoringEveryChangeGivesTheReferenceBack(): void
    {
        $before = "intro\n\n## Title\n\nthe old blue door\n\n- a\n- b\n\nlast words";
        $content = "last words\n\nintro\n\nadded here\n\nthe new blue door\n\n- a\n- b\n- c";

        for ($round = 0; $round < 10; ++$round) {
            $diff = new BlockDiff($before, $content);
            $index = array_find_key($diff->changes, static fn (BlockChange $change): bool => BlockChange::UNCHANGED !== $change->type);
            if (null === $index) {
                break;
            }

            $content = $diff->restore($index);
        }

        self::assertSame($before, $content);
    }
}
