<?php

declare(strict_types=1);

namespace Pushword\Version\Change;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\SharedTrait\RestorableInterface;
use Pushword\Version\Entity\ChangeLog;
use Pushword\Version\MediaArchive\MediaArchive;
use Stringable;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Collects the changes of a flush and writes them in one statement once it is committed.
 * Everything stops at onFlush when no team member is acting, so public traffic and
 * commands only pay for that check.
 *
 * @phpstan-import-type Row from ChangeJournal
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
// After core has moved or removed the files of the media it just saved.
#[AsDoctrineListener(event: Events::postFlush, priority: -100)]
final class ChangeListener implements ResetInterface
{
    private ?ChangeActor $actor = null;

    /** @var array<int, Row> keyed by object id, so a relation joins the update of its owner */
    private array $rows = [];

    /** @var array<int, list<string>> file names whose previous bytes may have been archived */
    private array $files = [];

    private bool $restoring = false;

    private bool $committed = false;

    public function __construct(
        private readonly ChangeJournal $journal,
        private readonly ChangePolicyInterface $policy,
        private readonly EntitySnapshot $snapshot,
        private readonly MediaArchive $mediaArchive,
    ) {
    }

    /** @param callable(): void $restore whose writes are journaled as a restoration */
    public function restoring(callable $restore): void
    {
        $this->restoring = true;

        try {
            $restore();
        } finally {
            $this->restoring = false;
        }
    }

    /** Called first after a commit: whatever is pending is now true, even if another listener flushes. */
    public function markCommitted(): void
    {
        $this->committed = true;
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        if ($this->committed) {
            $this->postFlush();
        }

        // Left by a flush that never committed.
        $this->reset();
        $this->actor = $this->journal->actor();
        if (! $this->actor instanceof ChangeActor) {
            return;
        }

        $work = $event->getObjectManager()->getUnitOfWork();
        // Identifiers and relations are gone once the row is deleted.
        foreach ($work->getScheduledEntityDeletions() as $entity) {
            $tracking = $this->policy->tracking($entity);
            if (ChangeTracking::Off !== $tracking) {
                $this->add($entity, ChangeLog::DELETED, ChangeTracking::Private === $tracking ? [] : $this->snapshot->row($entity));
            }
        }

        foreach ($work->getScheduledCollectionUpdates() as $collection) {
            $this->relationChanged($event->getObjectManager(), $collection);
        }
    }

    public function postPersist(PostPersistEventArgs $event): void
    {
        $entity = $event->getObject();
        if ($this->actor instanceof ChangeActor && $this->followsWrites($entity)) {
            // The row itself holds the values until something changes them.
            $this->rows[spl_object_id($entity)] = $this->rowFor($entity, ChangeLog::CREATED);
        }
    }

    public function postUpdate(PostUpdateEventArgs $event): void
    {
        $entity = $event->getObject();
        if (! $this->actor instanceof ChangeActor || ! $this->followsWrites($entity)) {
            return;
        }

        $entities = $event->getObjectManager();
        /** @var array<string, array{mixed, mixed}> $changeSet */
        $changeSet = $entities->getUnitOfWork()->getEntityChangeSet($entity);
        $action = ChangeLog::UPDATED;
        if ($entity instanceof RestorableInterface) {
            $action = isset($changeSet['restoredFrom']) && null !== $entity->restoredFrom ? ChangeLog::RESTORED : $action;
            unset($changeSet['restoredFrom']);
        }

        $changes = $this->snapshot->differences($entities->getClassMetadata($entity::class), $changeSet);
        if ([] !== $changes) {
            $this->add($entity, $action, $changes);
        }
    }

    public function postFlush(): void
    {
        $actor = $this->actor;
        foreach ($this->files as $key => $names) {
            $archived = array_find(array_map($this->mediaArchive->lastArchived(...), $names), static fn (?string $reference): bool => null !== $reference);
            if (null !== $archived) {
                $this->rows[$key]['changes'][MediaArchive::CHANGE] = [$archived, null];
            }
        }

        $rows = array_values($this->rows);
        // Listeners may flush again before this one returns.
        $this->reset();
        if ($actor instanceof ChangeActor && [] !== $rows) {
            $this->journal->append($actor, $rows);
        }
    }

    public function reset(): void
    {
        $this->committed = false;
        $this->actor = null;
        $this->rows = [];
        $this->files = [];
    }

    /** @param PersistentCollection<array-key, object> $collection */
    private function relationChanged(EntityManagerInterface $entities, PersistentCollection $collection): void
    {
        $owner = $collection->getOwner();
        $mapping = $collection->getMapping();
        if (null === $owner || ! $mapping->isManyToManyOwningSide() || $entities->getUnitOfWork()->isScheduledForInsert($owner)
            || ! $this->followsWrites($owner)) {
            return;
        }

        $metadata = $entities->getClassMetadata($owner::class);
        $pair = [
            $this->snapshot->encode($metadata, $mapping->fieldName, $collection->getSnapshot()),
            $this->snapshot->encode($metadata, $mapping->fieldName, $collection),
        ];
        if ($pair[0] !== $pair[1]) {
            $this->add($owner, ChangeLog::UPDATED, [$mapping->fieldName => $pair]);
        }
    }

    private function followsWrites(object $entity): bool
    {
        return ! \in_array($this->policy->tracking($entity), [ChangeTracking::Off, ChangeTracking::Deletions], true);
    }

    /** @param array<string, array{mixed, mixed}> $changes */
    private function add(object $entity, string $action, array $changes): void
    {
        if (ChangeLog::DELETED !== $action && ChangeTracking::Full !== $this->policy->tracking($entity)) {
            $changes = array_map(static fn (): array => [EntitySnapshot::OMITTED, EntitySnapshot::OMITTED], $changes);
        }

        $key = spl_object_id($entity);
        if ($entity instanceof Media && (ChangeLog::DELETED === $action || isset($changes['hash']))) {
            $this->files[$key] = array_values(array_filter([$changes['fileName'][0] ?? null, $entity->getFileName()], is_string(...)));
        }

        $this->rows[$key] ??= $this->rowFor($entity, $action);
        $this->rows[$key]['changes'] = $changes + $this->rows[$key]['changes'];
    }

    /** @return Row */
    private function rowFor(object $entity, string $action): array
    {
        return [
            'type' => $entity::class,
            'subject_id' => $this->snapshot->identifier($entity),
            'action' => $this->restoring ? ChangeLog::RESTORED : $action,
            'label' => ChangeTracking::Private !== $this->policy->tracking($entity) && $entity instanceof Stringable ? (string) $entity : null,
            'changes' => [],
        ];
    }
}
