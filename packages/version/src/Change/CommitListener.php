<?php

declare(strict_types=1);

namespace Pushword\Version\Change;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;

/** Runs before any postFlush listener that may flush again; ChangeListener itself writes last. */
#[AsDoctrineListener(event: Events::postFlush, priority: 1000)]
final readonly class CommitListener
{
    public function __construct(private ChangeListener $changes)
    {
    }

    public function postFlush(): void
    {
        $this->changes->markCommitted();
    }
}
