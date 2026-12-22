<?php

declare(strict_types=1);

namespace Pushword\Version\Change;

use DateTime;
use DateTimeImmutable;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\DiscriminatorColumnMapping;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Pushword\Core\Entity\Media;
use Pushword\Core\Image\ImageCacheGenerator;
use Pushword\Core\Image\ImageCacheManager;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Version\Entity\ChangeLog;
use Pushword\Version\MediaArchive\MediaArchive;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Puts back what one journal row replaced or deleted. */
final readonly class ChangeRestorer
{
    public function __construct(
        private EntityManagerInterface $entities,
        private EntitySnapshot $snapshot,
        private ChangeListener $listener,
        private ChangeJournal $journal,
        private ValidatorInterface $validator,
        private MediaArchive $archive,
        private MediaStorageAdapter $mediaStorage,
        private ImageCacheManager $imageCache,
        private ImageCacheGenerator $imageGenerator,
    ) {
    }

    public function canRestore(ChangeLog $log): bool
    {
        $changes = $log->changes();
        if ([] === $changes || ! class_exists($log->type) || $this->entities->getMetadataFactory()->isTransient($log->type)) {
            return false;
        }

        if (isset($changes[MediaArchive::CHANGE]) && ! $this->archive->has($this->reference($changes))) {
            return false;
        }

        return ChangeLog::DELETED === $log->action
            ? $this->canInsertAgain($this->entities->getClassMetadata($log->type), $changes)
            : $this->canRevert($log->action, $changes);
    }

    /** @param array<string, array{mixed, mixed}> $changes */
    private function canRevert(string $action, array $changes): bool
    {
        return ChangeLog::CREATED !== $action
            && (! isset($changes['hash']) || isset($changes[MediaArchive::CHANGE]))
            && ! \in_array(EntitySnapshot::OMITTED, array_column($changes, 0), true);
    }

    /**
     * @param ClassMetadata<object>              $metadata
     * @param array<string, array{mixed, mixed}> $changes
     */
    private function canInsertAgain(ClassMetadata $metadata, array $changes): bool
    {
        // A deleted media without its bytes would come back broken.
        return ! $metadata->isInheritanceTypeJoined()
            && (! is_a($metadata->getName(), Media::class, true) || isset($changes[MediaArchive::CHANGE]))
            && ! array_any(array_keys($changes), static fn (string $field): bool => EntitySnapshot::OMITTED === $changes[$field][0]
                && ! $metadata->isNullable($field));
    }

    /** False when the subject changed since, or can no longer take these values. */
    public function restore(ChangeLog $log): bool
    {
        if (! $this->canRestore($log)) {
            return false;
        }

        return ChangeLog::DELETED === $log->action ? $this->insertAgain($log) : $this->revert($log);
    }

    private function revert(ChangeLog $log): bool
    {
        $entity = $this->find($log);
        if (null === $entity) {
            return false;
        }

        [$changes, $reference] = $this->splitFile($log);

        $metadata = $this->entities->getClassMetadata($entity::class);
        foreach ($changes as $field => [, $after]) {
            if ($this->snapshot->encode($metadata, $field, $metadata->getFieldValue($entity, $field)) !== $after) {
                return false;
            }
        }

        foreach ($changes as $field => [$before]) {
            $this->assign($metadata, $entity, $field, $this->snapshot->decode($metadata, $field, $before));
        }

        if (null === $reference && 0 < $this->validator->validate($entity)->count()) {
            // Nothing is flushed yet: a later flush in this request must not save it.
            $this->entities->clear();

            return false;
        }

        if ($entity instanceof Media && null !== $reference) {
            $this->putFile($this->nameOnDisk($entity), $reference);
        }

        $this->listener->restoring($this->entities->flush(...));
        $this->refreshDerivatives($entity, $reference);

        return true;
    }

    /** @param ClassMetadata<object> $metadata */
    private function assign(ClassMetadata $metadata, object $entity, string $field, mixed $value): void
    {
        if (! $metadata->isCollectionValuedAssociation($field)) {
            $metadata->setFieldValue($entity, $field, $value);

            return;
        }

        // The mapped collection is refilled, not replaced, so Doctrine tracks the change.
        /** @var Collection<array-key, object> $collection */
        $collection = $metadata->getFieldValue($entity, $field);
        /** @var list<object> $value */
        $collection->clear();
        foreach ($value as $related) {
            $collection->add($related);
        }
    }

    /**
     * The row comes back under its own identifier, so its history and the links to it
     * hold again. An ORM insert would number it anew.
     */
    private function insertAgain(ChangeLog $log): bool
    {
        if (null !== $this->find($log)) {
            return false;
        }

        [$changes, $reference] = $this->splitFile($log);

        /** @var class-string $class */
        $class = $log->type;
        $metadata = $this->entities->getClassMetadata($class);
        $fileName = \is_string($changes['fileName'][0] ?? null) ? $changes['fileName'][0] : '';
        if (null !== $reference && ('' === $fileName || $this->mediaStorage->fileExists($fileName))) {
            return false;
        }

        try {
            // Not the entity manager's own transaction: it closes the manager on failure.
            $this->entities->getConnection()->transactional(fn () => $this->insertRow($metadata, $log->subjectId, $changes));
        } catch (ConstraintViolationException) {
            return false;
        }

        if (null !== $reference) {
            $this->putFile($fileName, $reference);
        }

        $actor = $this->journal->actor();
        if ($actor instanceof ChangeActor) {
            $this->journal->append($actor, [[
                'type' => $log->type, 'subject_id' => $log->subjectId, 'action' => ChangeLog::RESTORED, 'label' => $log->label, 'changes' => [],
            ]]);
        }

        $entity = $this->find($log);
        if (null !== $entity) {
            $this->announce($metadata, $entity);
            $this->refreshDerivatives($entity, $reference);
        }

        return true;
    }

    /**
     * @param ClassMetadata<object>              $metadata
     * @param array<string, array{mixed, mixed}> $changes
     */
    private function insertRow(ClassMetadata $metadata, string $id, array $changes): void
    {
        $connection = $this->entities->getConnection();
        $platform = $connection->getDatabasePlatform();
        $values = [];
        $types = [];
        $links = [];
        foreach ($changes as $field => [$stored]) {
            if (EntitySnapshot::OMITTED === $stored) {
                continue;
            }

            if (! $metadata->hasAssociation($field)) {
                // Dropped from the entity since: there is no column to fill.
                if ($metadata->hasField($field)) {
                    $column = $connection->quoteSingleIdentifier($metadata->getColumnName($field));
                    $values[$column] = $this->snapshot->databaseValue($stored);
                    $types[$column] = $this->snapshot->type($metadata, $field)->getBindingType();
                }

                continue;
            }

            $mapping = $metadata->getAssociationMapping($field);
            if ($mapping instanceof ManyToManyOwningSideMapping) {
                $links[] = [$mapping, \is_array($stored) ? $stored : []];
            } elseif ($mapping instanceof ToOneOwningSideMapping) {
                $values[$connection->quoteSingleIdentifier($metadata->getSingleAssociationJoinColumnName($field))] = $stored;
            }
        }

        if (! $metadata->isInheritanceTypeNone()) {
            \assert($metadata->discriminatorColumn instanceof DiscriminatorColumnMapping);
            $values[$connection->quoteSingleIdentifier($metadata->discriminatorColumn->name)] = $metadata->discriminatorValue;
        }

        $quotes = $this->entities->getConfiguration()->getQuoteStrategy();
        $connection->insert($quotes->getTableName($metadata, $platform), $values, $types);

        foreach ($links as [$mapping, $targets]) {
            foreach ($targets as $target) {
                $connection->insert($quotes->getJoinTableName($mapping, $metadata, $platform), [
                    $connection->quoteSingleIdentifier($mapping->joinTable->joinColumns[0]->name) => $id,
                    $connection->quoteSingleIdentifier($mapping->joinTable->inverseJoinColumns[0]->name) => $target,
                ], [ParameterType::STRING, ParameterType::STRING]);
            }
        }
    }

    /**
     * Listeners that export, index or invalidate never saw the insert: an update of the
     * date lets them run.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function announce(ClassMetadata $metadata, object $entity): void
    {
        if (! $metadata->hasField('updatedAt')) {
            return;
        }

        $previous = $metadata->getFieldValue($entity, 'updatedAt');
        $metadata->setFieldValue($entity, 'updatedAt', $previous instanceof DateTimeImmutable ? new DateTimeImmutable() : new DateTime());
        $this->entities->flush();
    }

    private function find(ChangeLog $log): ?object
    {
        /** @var class-string $class */
        $class = $log->type;

        return $this->entities->find($class, $log->subjectId);
    }

    /** @return array{array<string, array{mixed, mixed}>, ?string} the field changes, then the archived file */
    private function splitFile(ChangeLog $log): array
    {
        $changes = $log->changes();
        $reference = isset($changes[MediaArchive::CHANGE]) ? $this->reference($changes) : null;
        unset($changes[MediaArchive::CHANGE]);

        return [$changes, $reference];
    }

    /** @param array<string, array{mixed, mixed}> $changes */
    private function reference(array $changes): string
    {
        $reference = $changes[MediaArchive::CHANGE][0] ?? null;

        return \is_string($reference) ? $reference : '';
    }

    /** Restoring a name only moves the file once the row is flushed. */
    private function nameOnDisk(Media $media): string
    {
        $name = $this->entities->getUnitOfWork()->getOriginalEntityData($media)['fileName'] ?? null;

        return \is_string($name) ? $name : $media->getFileName();
    }

    /** The bytes it replaces are archived in turn, so a restoration can be undone too. */
    private function putFile(string $fileName, string $reference): void
    {
        $stream = fopen($this->archive->path($reference), 'r');
        \assert(\is_resource($stream));

        try {
            $this->mediaStorage->writeStream($fileName, $stream);
        } finally {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function refreshDerivatives(object $entity, ?string $reference): void
    {
        if (null === $reference || ! $entity instanceof Media) {
            return;
        }

        $this->imageCache->remove($entity);
        if (! $entity->isImage()) {
            $this->imageCache->ensurePublicSymlink($entity);

            return;
        }

        $this->imageGenerator->generateQuickPreview($entity);
        $this->imageGenerator->runBackgroundCacheGeneration($entity->getFileName());
    }
}
