<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

/**
 * What a comparison keeps of a rendered block: structure, words, formatting and
 * media. Either an element with child nodes, or a run of inline tokens when the
 * tag is empty.
 *
 * The tree is built from an allowlist and is the only source of the compared
 * HTML. The rest of the rendered block (scripts, handlers, styles, link targets)
 * never reaches the admin page.
 */
final readonly class HtmlNode
{
    /** Identical nodes have an identical signature. */
    public string $signature;

    public string $text;

    /**
     * @param list<self>      $children
     * @param list<HtmlToken> $tokens
     */
    public function __construct(
        public string $tag,
        public array $children = [],
        public array $tokens = [],
        public string $attributes = '',
    ) {
        $this->signature = '' === $tag
            ? implode('', array_map(static fn (HtmlToken $token): string => implode('.', $token->marks).'|'.$token->href.'|'.$token->alt.'|'.$token->key."\n", $tokens))
            : '<'.$tag.$attributes.'>'.implode('', array_map(static fn (self $child): string => $child->signature, $children)).'</>';
        $this->text = '' === $tag
            ? implode('', array_map(static fn (HtmlToken $token): string => $token->key, $tokens))
            : implode(' ', array_map(static fn (self $child): string => $child->text, $children));
    }

    public function isMeaningful(): bool
    {
        return array_any($this->tokens, static fn (HtmlToken $token): bool => $token->meaningful)
            || array_any($this->children, static fn (self $child): bool => $child->isMeaningful());
    }
}
