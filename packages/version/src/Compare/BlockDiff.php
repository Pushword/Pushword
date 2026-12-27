<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

use function Safe\preg_match_all;

/** What separates two Markdown bodies, block by block, in the order of the newer one. */
final readonly class BlockDiff
{
    /** @var list<BlockChange> */
    public array $changes;

    /** @var list<MarkdownBlock> */
    private array $before;

    /** @var list<MarkdownBlock> */
    private array $after;

    public function __construct(string $reference, private string $content)
    {
        $this->before = MarkdownBlock::split($reference);
        $this->after = MarkdownBlock::split($content);
        $this->changes = $this->markMoves($this->align());
    }

    /**
     * The newer body with one change taken back. Every other byte is kept, so
     * restoring a block never reformats its neighbours. Both ends of a group go
     * together: one alone would spill over the rest of the page.
     */
    public function restore(int $index): string
    {
        $restored = $this->takeBack($index);

        return self::isBalanced($restored) || ! self::isBalanced($this->content)
            ? $restored
            : $this->takeBack(...$this->sameGroups($index));
    }

    /**
     * An end that closed one group and now closes another ties the two together.
     *
     * @return list<int> the changes to the ends of the groups this one belongs to, in either body
     */
    private function sameGroups(int $index): array
    {
        $indexes = [$index];
        for ($i = 0; isset($indexes[$i]); ++$i) {
            $change = $this->changes[$indexes[$i]];
            foreach ([self::otherEnd($change->before, $this->before), self::otherEnd($change->after, $this->after)] as $end) {
                $other = array_find_key($this->changes, static fn (BlockChange $change): bool => $end instanceof MarkdownBlock
                    && \in_array($end, [$change->before, $change->after], true));
                if (null !== $other && ! \in_array($other, $indexes, true)) {
                    $indexes[] = $other;
                }
            }
        }

        return $indexes;
    }

    /** @param list<MarkdownBlock> $blocks */
    private static function otherEnd(?MarkdownBlock $end, array $blocks): ?MarkdownBlock
    {
        if (! $end instanceof MarkdownBlock) {
            return null;
        }

        $step = array_sum(self::deepen([0, 0], $end)) <=> 0;
        $depths = [0, 0];
        for ($i = array_search($end, $blocks, true); 0 !== $step && isset($blocks[$i]); $i += $step) {
            $depths = self::deepen($depths, $blocks[$i]);
            if ([0, 0] === $depths) {
                return $blocks[$i];
            }
        }

        return null;
    }

    /** Whether every group and `<div>` opened in a body is closed, in order. */
    private static function isBalanced(string $markdown): bool
    {
        $depths = [0, 0];
        foreach (MarkdownBlock::split($markdown) as $block) {
            $depths = self::deepen($depths, $block);
            if (min($depths) < 0) {
                return false;
            }
        }

        return [0, 0] === $depths;
    }

    /**
     * @param array{int, int} $depths how many `<div>` and how many collapsible groups are open
     *
     * @return array{int, int}
     */
    private static function deepen(array $depths, MarkdownBlock $block): array
    {
        return \in_array($block->kind(), ['code', 'diagram'], true) ? $depths : [
            $depths[0] + preg_match_all('/<div\b/i', $block->text) - preg_match_all('/<\/div\b/i', $block->text),
            $depths[1] + preg_match_all('/<!--start-show-more-->|\{\{\s*startShowMore\(/', $block->text)
                - preg_match_all('/<!--end-show-more-->|\{\{\s*endShowMore\(/', $block->text),
        ];
    }

    private function takeBack(int ...$indexes): string
    {
        $edits = [];
        foreach ($indexes as $index) {
            $change = $this->changes[$index] ?? null;
            if (null === $change || BlockChange::UNCHANGED === $change->type) {
                continue;
            }

            [$before, $after] = [$change->before, $change->after];
            if (null !== $after) {
                $replacement = BlockChange::CHANGED === $change->type ? $before?->text : null;
                // Sort keys: offset, a cut or replacement before an insertion, the former order of the inserted.
                $edits[] = [[$after->start, 1, 0], fn (string $content): string => null === $replacement
                    ? $this->cut($content, $after)
                    : substr_replace($content, $replacement, $after->start, $after->end - $after->start)];
            }

            if (null !== $before && BlockChange::CHANGED !== $change->type) {
                $position = $this->formerPosition($before);
                $edits[] = [[$position, 0, $before->start], fn (string $content): string => $this->insert($content, $position, $before->text)];
            }
        }

        // From the end of the body up: an edit leaves what comes before it in place.
        usort($edits, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return array_reduce($edits, static fn (string $content, array $edit): string => $edit[1]($content), $this->content);
    }

    /** @return list<BlockChange> */
    private function align(): array
    {
        $changes = [];
        [$i, $j] = [0, 0];
        $same = static fn (MarkdownBlock $before, MarkdownBlock $after): bool => $before->text === $after->text;
        foreach ([...Sequence::matches($this->before, $this->after, $same), [\count($this->before), \count($this->after)]] as [$nextBefore, $nextAfter]) {
            $changes = [...$changes, ...$this->alignGap(
                \array_slice($this->before, $i, $nextBefore - $i),
                \array_slice($this->after, $j, $nextAfter - $j),
            )];
            if (isset($this->before[$nextBefore], $this->after[$nextAfter])) {
                $changes[] = new BlockChange(BlockChange::UNCHANGED, $this->before[$nextBefore], $this->after[$nextAfter]);
            }

            [$i, $j] = [$nextBefore + 1, $nextAfter + 1];
        }

        return $changes;
    }

    /**
     * @param list<MarkdownBlock> $removed
     * @param list<MarkdownBlock> $added
     *
     * @return list<BlockChange>
     */
    private function alignGap(array $removed, array $added): array
    {
        $changes = [];
        [$i, $j] = [0, 0];
        // However alike they are written, the start of a group never becomes its end, nor a component another one.
        $edited = static fn (MarkdownBlock $before, MarkdownBlock $after): bool => $before->isGroupBoundary() || $after->isGroupBoundary()
            || null !== $before->component() || null !== $after->component()
            ? $before->kind() === $after->kind() && $before->component() === $after->component()
            : Sequence::similar($before->text, $after->text);
        foreach ([...Sequence::matches($removed, $added, $edited), [\count($removed), \count($added)]] as [$nextBefore, $nextAfter]) {
            for (; $i < $nextBefore; ++$i) {
                $changes[] = new BlockChange(BlockChange::REMOVED, $removed[$i], null);
            }

            for (; $j < $nextAfter; ++$j) {
                $changes[] = new BlockChange(BlockChange::ADDED, null, $added[$j]);
            }

            if (isset($removed[$i], $added[$j])) {
                $changes[] = new BlockChange(BlockChange::CHANGED, $removed[$i++], $added[$j++]);
            }
        }

        return $changes;
    }

    /**
     * A block gone from one place and found verbatim in another only moved.
     *
     * @param list<BlockChange> $changes
     *
     * @return list<BlockChange>
     */
    private function markMoves(array $changes): array
    {
        foreach ($changes as $to => $added) {
            if (BlockChange::ADDED !== $added->type) {
                continue;
            }

            $from = array_find_key($changes, static fn (BlockChange $change): bool => BlockChange::REMOVED === $change->type
                && $change->before?->text === $added->after?->text);
            if (null === $from) {
                continue;
            }

            $changes[$to] = new BlockChange(BlockChange::MOVED, $changes[$from]->before, $added->after);
            unset($changes[$from]);
        }

        return array_values($changes);
    }

    /** Right after the closest earlier block that is still in place. */
    private function formerPosition(MarkdownBlock $block): int
    {
        $position = 0;
        foreach ($this->changes as $change) {
            if (null !== $change->before && null !== $change->after
                && BlockChange::MOVED !== $change->type
                && $change->before->start < $block->start) {
                $position = max($position, $change->after->end);
            }
        }

        return $position;
    }

    private function insert(string $content, int $position, string $text): string
    {
        $rest = substr($content, $position);

        return 0 === $position
            ? $text.('' === trim($rest) ? '' : "\n\n").$rest
            : substr($content, 0, $position)."\n\n".$text.$rest;
    }

    private function cut(string $content, MarkdownBlock $block): string
    {
        $blocks = MarkdownBlock::split($content);
        $next = array_find($blocks, static fn (MarkdownBlock $other): bool => $other->start >= $block->end);
        if (null !== $next) {
            return substr($content, 0, $block->start).substr($content, $next->start);
        }

        $previous = array_find(array_reverse($blocks), static fn (MarkdownBlock $other): bool => $other->end <= $block->start);

        return substr($content, 0, $previous->end ?? 0).substr($content, $block->end);
    }
}
