<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

/**
 * Two renderings of a block merged into one, with `<del>` and `<ins>` around what
 * a reader would see change.
 */
final class HtmlDiff
{
    /** Safe to print as is: {@see HtmlNode}. */
    public readonly string $html;

    /** False when a reader sees the same thing before and after. */
    public private(set) bool $changed = false;

    /** @var array<string, array{text: string, before: string, after: string}> links whose target alone changed */
    public private(set) array $links = [];

    /** @var list<array{before: string, after: string}> texts of the images that stayed */
    public private(set) array $captions = [];

    /** False when neither side shows anything: a comment, an empty snippet… */
    public readonly bool $visible;

    public function __construct(string $before, string $after)
    {
        $nodesBefore = HtmlReader::read($before);
        $nodesAfter = HtmlReader::read($after);
        $this->visible = array_any([...$nodesBefore, ...$nodesAfter], static fn (HtmlNode $node): bool => $node->isMeaningful());
        $this->html = $this->diffNodes($nodesBefore, $nodesAfter);
    }

    /**
     * @param list<HtmlNode> $before
     * @param list<HtmlNode> $after
     */
    private function diffNodes(array $before, array $after): string
    {
        $html = '';
        [$i, $j] = [0, 0];
        $same = static fn (HtmlNode $a, HtmlNode $b): bool => $a->signature === $b->signature;
        foreach ([...Sequence::matches($before, $after, $same), [\count($before), \count($after)]] as [$nextBefore, $nextAfter]) {
            $html .= $this->diffGap(\array_slice($before, $i, $nextBefore - $i), \array_slice($after, $j, $nextAfter - $j));
            if (isset($after[$nextAfter])) {
                $html .= $this->renderNode($after[$nextAfter]);
            }

            [$i, $j] = [$nextBefore + 1, $nextAfter + 1];
        }

        return $html;
    }

    /**
     * @param list<HtmlNode> $removed
     * @param list<HtmlNode> $added
     */
    private function diffGap(array $removed, array $added): string
    {
        $alone = 1 === \count($removed) && 1 === \count($added);
        // Cells keep their column: a price going from 10 to 12 shares no word.
        $edited = static fn (HtmlNode $a, HtmlNode $b): bool => $a->tag === $b->tag
            && ($alone || \in_array($a->tag, ['td', 'th'], true) || Sequence::similar($a->text, $b->text));

        $html = '';
        [$i, $j] = [0, 0];
        foreach ([...Sequence::matches($removed, $added, $edited), [\count($removed), \count($added)]] as [$nextBefore, $nextAfter]) {
            for (; $i < $nextBefore; ++$i) {
                $html .= $this->renderNode($removed[$i], 'del');
            }

            for (; $j < $nextAfter; ++$j) {
                $html .= $this->renderNode($added[$j], 'ins');
            }

            if (isset($removed[$i], $added[$j])) {
                $html .= $this->diffPair($removed[$i++], $added[$j++]);
            }
        }

        return $html;
    }

    private function diffPair(HtmlNode $before, HtmlNode $after): string
    {
        if ('' === $after->tag) {
            return $this->diffTokens($before->tokens, $after->tokens);
        }

        return '<'.$after->tag.$after->attributes.'>'.$this->diffNodes($before->children, $after->children).'</'.$after->tag.'>';
    }

    /**
     * @param list<HtmlToken> $before
     * @param list<HtmlToken> $after
     */
    private function diffTokens(array $before, array $after): string
    {
        $html = '';
        $unchanged = [];
        [$i, $j] = [0, 0];
        foreach ([...$this->tokenMatches($before, $after), [\count($before), \count($after)]] as [$nextBefore, $nextAfter]) {
            if ($nextBefore > $i || $nextAfter > $j) {
                $html .= $this->renderTokens($unchanged)
                    .$this->mark('del', $this->renderTokens(\array_slice($before, $i, $nextBefore - $i)))
                    .$this->mark('ins', $this->renderTokens(\array_slice($after, $j, $nextAfter - $j)));
                $unchanged = [];
            }

            if (isset($before[$nextBefore], $after[$nextAfter])) {
                $this->compareTargets($before[$nextBefore], $after[$nextAfter], $after);
                $unchanged[] = $after[$nextAfter];
            }

            [$i, $j] = [$nextBefore + 1, $nextAfter + 1];
        }

        return $html.$this->renderTokens($unchanged);
    }

    /**
     * A lone space or comma shared by two rewritten passages would shred the
     * sentence, so a match in the middle counts only when it holds a word.
     *
     * @param list<HtmlToken> $before
     * @param list<HtmlToken> $after
     *
     * @return list<array{int, int}>
     */
    private function tokenMatches(array $before, array $after): array
    {
        $end = [\count($before), \count($after)];
        $kept = [];
        $run = [];
        $matches = Sequence::matches($before, $after, static fn (HtmlToken $a, HtmlToken $b): bool => $a->equals($b));
        foreach ($matches as $index => $pair) {
            $run[] = $pair;
            $following = [$pair[0] + 1, $pair[1] + 1];
            if (($matches[$index + 1] ?? null) === $following) {
                continue;
            }

            if ([0, 0] === $run[0] || $following === $end
                || array_any($run, static fn (array $match): bool => $before[$match[0]]->meaningful)) {
                $kept = [...$kept, ...$run];
            }

            $run = [];
        }

        return $kept;
    }

    /** @param list<HtmlToken> $afterTokens */
    private function compareTargets(HtmlToken $before, HtmlToken $after, array $afterTokens): void
    {
        if (($before->alt ?? '') !== ($after->alt ?? '')) {
            $this->changed = true;
            $this->captions[] = ['before' => (string) $before->alt, 'after' => (string) $after->alt];
        }

        if ($before->href === $after->href || ! $after->meaningful) {
            return;
        }

        $this->changed = true;
        [$old, $new] = [explode(' ', $before->href ?? ''), explode(' ', $after->href ?? '')];
        // Beside the address, only what differs is worth telling.
        $kept = array_intersect(\array_slice($old, 1), \array_slice($new, 1));
        $this->links[$before->href.' '.$after->href] ??= [
            // Only an image can lose its link and still be the same.
            'text' => null === $after->href ? (string) $after->alt : trim(implode('', array_map(
                static fn (HtmlToken $token): string => $token->href === $after->href ? $token->alt ?? $token->key : '',
                $afterTokens,
            ))),
            'before' => implode(' ', array_diff($old, $kept)),
            'after' => implode(' ', array_diff($new, $kept)),
        ];
    }

    private function renderNode(HtmlNode $node, string $state = ''): string
    {
        if ('' === $node->tag) {
            return $this->mark($state, $this->renderTokens($node->tokens));
        }

        return '<'.$node->tag.$node->attributes.'>'
            .implode('', array_map(fn (HtmlNode $child): string => $this->renderNode($child, $state), $node->children))
            .'</'.$node->tag.'>';
    }

    /** @param list<HtmlToken> $tokens */
    private function renderTokens(array $tokens): string
    {
        $html = '';
        $open = [];
        foreach ($tokens as $token) {
            if ($token->marks !== $open) {
                $html .= $this->closing($open).implode('', array_map(static fn (string $mark): string => '<'.$mark.'>', $token->marks));
                $open = $token->marks;
            }

            $html .= $token->html;
        }

        return $html.$this->closing($open);
    }

    /** @param list<string> $marks */
    private function closing(array $marks): string
    {
        return implode('', array_map(static fn (string $mark): string => '</'.$mark.'>', array_reverse($marks)));
    }

    private function mark(string $state, string $html): string
    {
        if ('' === $state || '' === $html) {
            return $html;
        }

        $this->changed = true;

        return '<'.$state.'>'.$html.'</'.$state.'>';
    }
}
