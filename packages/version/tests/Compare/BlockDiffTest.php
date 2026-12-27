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
        yield 'component given something else entirely' => ["{{ weather('Chamonix') }}", "{{ weather('Zermatt', 7) }}", ["changed:{{ weather('Zermatt', 7) }}"]];
        yield 'component swapped for one written alike' => ["{{ weather('Chamonix', 7) }}", "{{ snowfall('Chamonix', 7) }}", ["removed:{{ weather('Chamonix', 7) }}", "added:{{ snowfall('Chamonix', 7) }}"]];
        yield 'component rewritten as text written alike' => ["{{ weather('Chamonix') }}", "weather('Chamonix')", ["removed:{{ weather('Chamonix') }}", "added:weather('Chamonix')"]];
        yield 'text rewritten as a component written alike' => ["weather('Chamonix')", "{{ weather('Chamonix') }}", ["removed:weather('Chamonix')", "added:{{ weather('Chamonix') }}"]];
        yield 'group rewritten as text written alike' => ['<div class="weather">', 'div class="weather"', ['removed:<div class="weather">', 'added:div class="weather"']];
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
        yield 'edited, under a blank line' => ["\nthe old blue door\n\nb", "\nthe new blue door\n\nb", 0, "\nthe old blue door\n\nb"];
        yield 'added first' => ['a', "new\n\na", 0, 'a'];
        yield 'added in the middle' => ["a\n\nb", "a\n\nnew\n\nb\n", 1, "a\n\nb\n"];
        yield 'added last' => ['a', "a\n\nnew\n", 1, "a\n"];
        yield 'added alone' => ['', 'new', 0, ''];
        yield 'removed first' => ["old\n\na", 'a', 0, "old\n\na"];
        yield 'removed in the middle' => ["a\n\nold\n\nb", "a\n\nb\n", 1, "a\n\nold\n\nb\n"];
        yield 'removed last' => ["a\n\nold", "a\n", 1, "a\n\nold\n"];
        yield 'removed alone' => ['old', '', 0, 'old'];
        yield 'removed alone, leaving only line breaks' => ['old', "\n", 0, "old\n"];
        yield 'moved down' => ["one\n\ntwo\n\nthree", "two\n\nthree\n\none", 2, "one\n\ntwo\n\nthree"];
        yield 'moved up' => ["one\n\ntwo\n\nthree", "three\n\none\n\ntwo", 0, "one\n\ntwo\n\nthree"];
        yield 'unchanged' => ["a\n\nb", "a\n\nb", 0, "a\n\nb"];
        yield 'unknown' => ['a', 'b', 9, 'b'];
        yield 'both ends of an added group' => ["a\n\nb", "<div class=\"x\">\n\na\n\n</div>\n\nb", 0, "a\n\nb"];
        yield 'both ends of an added group, from its end' => ["a\n\nb", "<div class=\"x\">\n\na\n\n</div>\n\nb", 2, "a\n\nb"];
        yield 'both ends of a removed group' => ["<div class=\"x\">\n\na\n\n</div>\n\nb", "a\n\nb", 0, "<div class=\"x\">\n\na\n\n</div>\n\nb"];
        yield 'both ends of a removed collapsible group' => ["{{ startShowMore('a') }}\n\na\n\n{{ endShowMore() }}", 'a', 2, "{{ startShowMore('a') }}\n\na\n\n{{ endShowMore() }}"];
        yield 'the outer group around another one' => ["a\n\nb", "<div class=\"x\">\n\n<div class=\"y\">\n\na\n\n</div>\n\nb\n\n</div>", 0, "<div class=\"y\">\n\na\n\n</div>\n\nb"];
        yield 'the outer group, from its end' => ["a\n\nb", "<div class=\"x\">\n\n<div class=\"y\">\n\na\n\n</div>\n\nb\n\n</div>\n", 5, "<div class=\"y\">\n\na\n\n</div>\n\nb\n"];
        yield 'a removed group with others alike' => ["<div>\n\na\n\n</div>\n\n<div>\n\nb\n\n</div>", "a\n\nb", 3, "a\n\n<div>\n\nb\n\n</div>"];
        yield 'both ends of an added div written by hand' => ["a\n\nb", "<div style=\"color:red\">\n\na\n\n</div>\n\nb", 0, "a\n\nb"];
        yield 'one group swapped for another, beside a third one' => [
            "<div class=\"x\">\n\none\n\n</div>\n\ntwo\n\nlast",
            "one\n\ntwo\n\n<div class=\"y\">\n\nthree\n\n</div>\n\n{{ startShowMore() }}\n\nlast\n\n{{ endShowMore() }}",
            5,
            "<div class=\"x\">\n\none\n\n</div>\n\ntwo\n\nthree\n\n{{ startShowMore() }}\n\nlast\n\n{{ endShowMore() }}",
        ];
        yield 'the group next to another one' => ['a', "<div>\n\na\n\n</div>\n\n{{ startShowMore() }}\n\nb\n\n{{ endShowMore() }}", 0, "a\n\n{{ startShowMore() }}\n\nb\n\n{{ endShowMore() }}"];
        yield 'both ends of a group written as comments' => ['a', "<!--start-show-more-->\n\na\n\n<!--end-show-more-->", 0, 'a'];
        yield 'a page already unbalanced loses one end only' => ['a', "<div>\n\n<div>\n\na\n\n</div>", 0, "<div>\n\na\n\n</div>"];
        yield 'a lone end taken back repairs the page' => ['a', "a\n\n</div>", 1, 'a'];
        yield 'the class of a group alone' => ["<div class=\"x\">\n\na\n\n</div>", "<div class=\"y\">\n\na\n\n</div>", 0, "<div class=\"x\">\n\na\n\n</div>"];
        yield 'a div quoted in code is no group' => ["```\n<div>\n```", "```\n<div>\n```\n\n<div>\n\n</div>", 1, "```\n<div>\n```"];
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

    public function testTheStartOfAGroupIsNeverAnEditOfItsEnd(): void
    {
        $diff = new BlockDiff("<div class=\"x\">\n\none\n\n</div>\n\ntwo", "one\n\n<div class=\"x\">\n\ntwo\n\n</div>");

        self::assertNotContains(BlockChange::CHANGED, array_column($diff->changes, 'type'));

        $diff = new BlockDiff("{{ startShowMore('a') }}", "{{ startShowMore('something-else') }}");
        self::assertSame([BlockChange::CHANGED], array_column($diff->changes, 'type'));
    }

    /** A page with a group left open would break everything after it. */
    public function testTakingOneEndOfAGroupBackNeverLeavesAGroupOpen(): void
    {
        $bodies = [
            "one\n\ntwo\n\nthree",
            "<div class=\"x\">\n\none\n\n</div>\n\ntwo\n\nthree",
            "one\n\n<div class=\"x\">\n\ntwo\n\n</div>\n\nthree",
            "one\n\ntwo\n\n<div class=\"y\">\n\nthree\n\n</div>",
            "<div class=\"x\">\n\none\n\n</div>\n\n<div class=\"y\">\n\ntwo\n\n</div>\n\nthree",
            "<div class=\"x\">\n\n<div class=\"y\">\n\none\n\n</div>\n\ntwo\n\n</div>\n\nthree",
            "{{ startShowMore('x') }}\n\none\n\ntwo\n\n{{ endShowMore() }}\n\nthree",
            "{{ startShowMore('x') }}\n\n<div class=\"y\">\n\none\n\n</div>\n\n{{ endShowMore() }}\n\nthree",
        ];
        $restored = 0;
        foreach ($bodies as $before) {
            foreach ($bodies as $after) {
                $diff = new BlockDiff($before, $after);
                foreach ($diff->changes as $index => $change) {
                    if (BlockChange::UNCHANGED === $change->type) {
                        continue;
                    }

                    ++$restored;
                    $this->assertGroupsAreClosed($diff->restore($index), $before.' => '.$after.' #'.$index);
                }
            }
        }

        self::assertGreaterThan(150, $restored);
    }

    private function assertGroupsAreClosed(string $markdown, string $message): void
    {
        foreach ([['<div', '</div>'], ['startShowMore', 'endShowMore']] as [$start, $end]) {
            $open = 0;
            foreach (explode("\n", $markdown) as $line) {
                $open += (int) str_contains($line, $start) - (int) str_contains($line, $end);
                self::assertGreaterThanOrEqual(0, $open, $message);
            }

            self::assertSame(0, $open, $message);
        }
    }
}
