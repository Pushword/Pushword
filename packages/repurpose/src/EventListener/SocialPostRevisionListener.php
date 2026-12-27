<?php

declare(strict_types=1);

namespace Pushword\Repurpose\EventListener;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Pushword\Core\Collaboration\LiveWrite;
use Pushword\Core\Service\RevisionRetention;
use Pushword\Repurpose\Doctrine\CompressedJsonType;
use Pushword\Repurpose\Entity\SocialPost;

#[AsEntityListener(event: Events::preUpdate, entity: SocialPost::class)]
#[AsEntityListener(event: Events::postUpdate, entity: SocialPost::class)]
final readonly class SocialPostRevisionListener
{
    public function __construct(private LiveWrite $liveWrite)
    {
    }

    public function preUpdate(SocialPost $post, PreUpdateEventArgs $event): void
    {
        if (! $event->hasChangedField('spec')) {
            return;
        }

        $post->updatedAt = new DateTime();
        if (! $event->hasChangedField('restoredFrom')) {
            $post->restoredFrom = null;
        }
    }

    public function postUpdate(SocialPost $post, PostUpdateEventArgs $event): void
    {
        if ($this->liveWrite->isActive($post) && ! $this->liveWrite->archivesPrevious()) {
            return;
        }

        $entityManager = $event->getObjectManager();
        $changes = $entityManager->getUnitOfWork()->getEntityChangeSet($post);
        if (! isset($changes['spec'])) {
            return;
        }

        // The optimistic write has succeeded. Archive the previous spec inside
        // the same transaction, including the first edit of pre-existing posts.
        /** @var DateTimeInterface $savedAt */
        $savedAt = $changes['updatedAt'][0] ?? $post->updatedAt;
        $connection = $entityManager->getConnection();
        $connection->insert('social_post_revision', [
            'post_id' => $post->id,
            'version' => $post->version - 1,
            'saved_at' => DateTimeImmutable::createFromInterface($savedAt),
            'restored_from' => $changes['restoredFrom'][0] ?? null,
            'spec' => $changes['spec'][0],
        ], ['saved_at' => Types::DATETIME_IMMUTABLE, 'spec' => CompressedJsonType::NAME]);
        RevisionRetention::prune($connection, 'social_post_revision', 'post_id', (int) $post->id);
    }
}
