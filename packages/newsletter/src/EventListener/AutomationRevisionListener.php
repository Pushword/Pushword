<?php

declare(strict_types=1);

namespace Pushword\Newsletter\EventListener;

use DateTime;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use Pushword\Core\Service\RevisionRetention;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\AutomationRevision;
use Pushword\Newsletter\Entity\AutomationStep;
use Pushword\Newsletter\Repository\AutomationRevisionRepository;

#[AsDoctrineListener(event: Events::onFlush)]
#[AsEntityListener(event: Events::postPersist, entity: AutomationRevision::class)]
final readonly class AutomationRevisionListener
{
    public function __construct(private AutomationRevisionRepository $revisions)
    {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $manager = $event->getObjectManager();
        $work = $manager->getUnitOfWork();
        $changed = [];
        foreach ($work->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Automation) {
                $changed[spl_object_id($entity)] = $entity;
            } elseif ($entity instanceof AutomationStep && $entity->automation instanceof Automation) {
                $changed[spl_object_id($entity->automation)] = $entity->automation;
            }
        }

        foreach ($work->getScheduledCollectionUpdates() as $collection) {
            $owner = $collection->getOwner();
            if ($owner instanceof Automation && null !== $owner->id) {
                $changed[spl_object_id($owner)] = $owner;
            }
        }

        foreach ($changed as $automation) {
            if ($work->isScheduledForDelete($automation)) {
                continue;
            }

            $previous = $this->revisions->snapshot($automation);
            $changes = $work->getEntityChangeSet($automation);
            if ([] === array_intersect_key($changes, $previous->settings) && $previous->matchesSteps()) {
                continue;
            }

            // Even two step-only edits in the same second must lock and advance the parent.
            $now = new DateTime();
            $this->record($work, $automation, 'updatedAt', $automation->updatedAt, $now);
            $automation->updatedAt = $now;
            if (null !== $automation->restoredFrom && ! isset($changes['restoredFrom'])) {
                $this->record($work, $automation, 'restoredFrom', $automation->restoredFrom, null);
                $automation->restoredFrom = null;
            }

            $work->scheduleForUpdate($automation);

            $manager->persist($previous);
            $work->computeChangeSet($manager->getClassMetadata(AutomationRevision::class), $previous);
        }
    }

    /** Doctrine has already looked for changes by the time onFlush runs. */
    private function record(UnitOfWork $work, Automation $automation, string $field, mixed $before, mixed $after): void
    {
        $work->propertyChanged($automation, $field, $before, $after);
        $work->setOriginalEntityProperty(spl_object_id($automation), $field, $after);
    }

    public function postPersist(AutomationRevision $revision, PostPersistEventArgs $event): void
    {
        // onFlush runs before Doctrine starts the transaction that checks the optimistic lock.
        $connection = $event->getObjectManager()->getConnection();
        RevisionRetention::prune($connection, 'newsletter_automation_revision', 'automation_id', (int) $revision->automation->id);
    }
}
