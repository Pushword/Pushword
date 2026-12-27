<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

/** A word, a space, a punctuation mark or a media: the smallest thing a comparison can mark. */
final readonly class HtmlToken
{
    /**
     * @param list<string> $marks inline tags around the token, outermost first
     * @param string|null  $href  where its link goes, and how
     * @param string|null  $alt   the text of an image
     */
    public function __construct(
        public string $key,
        public string $html,
        public bool $meaningful,
        public array $marks = [],
        public ?string $href = null,
        public ?string $alt = null,
    ) {
    }

    /** Formatting counts, so a word put in bold shows; a space has none to show. */
    public function equals(self $other): bool
    {
        return $this->key === $other->key && ($this->marks === $other->marks || ' ' === $this->key);
    }
}
