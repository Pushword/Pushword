<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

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
     * restoring a block never reformats its neighbours.
     */
    public function restore(int $index): string
    {
        $change = $this->changes[$index] ?? null;
        $content = $this->content;

        if (BlockChange::CHANGED === $change?->type && null !== $change->before && null !== $change->after) {
            return substr($content, 0, $change->after->start).$change->before->text.substr($content, $change->after->end);
        }

        if (null === $change || BlockChange::UNCHANGED === $change->type) {
            return $content;
        }

        if (null === $change->before) {
            return null === $change->after ? $content : $this->cut($content, $change->after);
        }

        $position = $this->formerPosition($change->before);
        if (null === $change->after) {
            return $this->insert($content, $position, $change->before->text);
        }

        // The edit furthest down goes first, so it never shifts the other one's offset.
        return $position >= $change->after->end
            ? $this->cut($this->insert($content, $position, $change->before->text), $change->after)
            : $this->insert($this->cut($content, $change->after), $position, $change->before->text);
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
        $edited = static fn (MarkdownBlock $before, MarkdownBlock $after): bool => Sequence::similar($before->text, $after->text);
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
        $next = array_find($this->after, static fn (MarkdownBlock $other): bool => $other->start >= $block->end);
        if (null !== $next) {
            return substr($content, 0, $block->start).substr($content, $next->start);
        }

        $previous = array_find(array_reverse($this->after), static fn (MarkdownBlock $other): bool => $other->end <= $block->start);

        return substr($content, 0, $previous->end ?? 0).substr($content, $block->end);
    }
}
