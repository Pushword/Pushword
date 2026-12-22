<?php

declare(strict_types=1);

namespace Pushword\Version\Change;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;

/** Turns mapped values into the JSON-safe form the journal stores, and back. */
final readonly class EntitySnapshot
{
    /** Stored in place of a secret, or of bytes too large to keep: such a value cannot be restored. */
    public const array OMITTED = ['@omitted' => true];

    private const string BINARY = '@bin';

    private const int MAX_BINARY = 64;

    private const string SECRET = '/password|secret|token|authorIp|authorEmail/i';

    /** Bookkeeping that moves with every write and says nothing about it. */
    private const array NOISE = ['updatedAt', 'editedBy'];

    public function __construct(private EntityManagerInterface $entities)
    {
    }

    /**
     * @param ClassMetadata<object>              $metadata
     * @param array<string, array{mixed, mixed}> $changeSet
     *
     * @return array<string, array{mixed, mixed}>
     */
    public function differences(ClassMetadata $metadata, array $changeSet): array
    {
        $changes = [];
        foreach ($changeSet as $field => [$before, $after]) {
            // A replaced embeddable is listed whole, next to each of its mapped fields.
            if (! isset($metadata->fieldMappings[$field]) && ! $metadata->hasAssociation($field)) {
                continue;
            }

            if ($field === $metadata->versionField || \in_array($field, self::NOISE, true)) {
                continue;
            }

            $pair = [$this->encode($metadata, $field, $before), $this->encode($metadata, $field, $after)];
            if ($pair[0] !== $pair[1] || self::OMITTED === $pair[0]) {
                $changes[$field] = $pair;
            }
        }

        return $changes;
    }

    /**
     * Every column and owned relation of a row about to be deleted.
     *
     * @return array<string, array{mixed, null}>
     */
    public function row(object $entity): array
    {
        $metadata = $this->entities->getClassMetadata($entity::class);
        $row = [];
        foreach ([...$metadata->getFieldNames(), ...$metadata->getAssociationNames()] as $field) {
            if ($metadata->hasAssociation($field) && ! $metadata->isAssociationWithSingleJoinColumn($field)
                && ! $metadata->getAssociationMapping($field) instanceof ManyToManyOwningSideMapping) {
                continue;
            }

            $value = $this->encode($metadata, $field, $metadata->getFieldValue($entity, $field));
            if (null !== $value && [] !== $value) {
                $row[$field] = [$value, null];
            }
        }

        return $row;
    }

    /** @param ClassMetadata<object> $metadata */
    public function encode(ClassMetadata $metadata, string $field, mixed $value): mixed
    {
        if (null === $value) {
            return null;
        }

        if ($metadata->hasAssociation($field)) {
            return match (true) {
                is_iterable($value) => $this->identifiers($value),
                \is_object($value) => $this->identifier($value),
                default => null,
            };
        }

        if (1 === preg_match(self::SECRET, $field)) {
            return self::OMITTED;
        }

        // Doctrine hands binary columns over as streams once loaded, as strings before.
        if (\is_resource($value)) {
            $value = (string) stream_get_contents($value, self::MAX_BINARY + 1, 0);
        } else {
            $value = $this->type($metadata, $field)->convertToDatabaseValue($value, $this->platform());
        }

        if (! \is_string($value) || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return \strlen($value) > self::MAX_BINARY ? self::OMITTED : [self::BINARY => base64_encode($value)];
    }

    /** @param ClassMetadata<object> $metadata */
    public function decode(ClassMetadata $metadata, string $field, mixed $stored): mixed
    {
        if ($metadata->isCollectionValuedAssociation($field)) {
            $target = $metadata->getAssociationTargetClass($field);

            return array_values(array_filter(array_map(
                fn (mixed $id): ?object => $this->entities->find($target, $id),
                \is_array($stored) ? $stored : [],
            )));
        }

        if (null === $stored) {
            return null;
        }

        if ($metadata->hasAssociation($field)) {
            return $this->entities->find($metadata->getAssociationTargetClass($field), $stored);
        }

        return $this->type($metadata, $field)->convertToPHPValue($this->databaseValue($stored), $this->platform());
    }

    public function databaseValue(mixed $stored): mixed
    {
        return \is_array($stored) && \is_string($stored[self::BINARY] ?? null)
            ? base64_decode($stored[self::BINARY], true)
            : $stored;
    }

    /** @param ClassMetadata<object> $metadata */
    public function type(ClassMetadata $metadata, string $field): Type
    {
        return Type::getType($metadata->getFieldMapping($field)->type);
    }

    public function identifier(object $entity): string
    {
        return implode('-', array_map(
            static fn (mixed $id): string => \is_scalar($id) ? (string) $id : '',
            $this->entities->getClassMetadata($entity::class)->getIdentifierValues($entity),
        ));
    }

    private function platform(): AbstractPlatform
    {
        return $this->entities->getConnection()->getDatabasePlatform();
    }

    /**
     * @param iterable<mixed> $related
     *
     * @return list<string>
     */
    private function identifiers(iterable $related): array
    {
        $ids = [];
        foreach ($related as $entity) {
            if (\is_object($entity)) {
                $ids[] = $this->identifier($entity);
            }
        }

        return $ids;
    }
}
