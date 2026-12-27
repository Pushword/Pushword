<?php

declare(strict_types=1);

namespace Pushword\Core\Entity\SharedTrait;

/**
 * An entity that archives its own numbered versions. The one it holds says which
 * version it was restored from, until the next edit.
 */
interface RestorableInterface
{
    public ?int $restoredFrom { get; }
}
