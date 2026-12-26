<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

final readonly class BlockChange
{
    public const string UNCHANGED = 'unchanged';

    public const string CHANGED = 'changed';

    public const string ADDED = 'added';

    public const string REMOVED = 'removed';

    public const string MOVED = 'moved';

    public function __construct(
        public string $type,
        public ?MarkdownBlock $before,
        public ?MarkdownBlock $after,
    ) {
    }
}
