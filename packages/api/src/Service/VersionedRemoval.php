<?php

declare(strict_types=1);

namespace Pushword\Api\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use LogicException;
use Pushword\Core\Entity\SharedTrait\IdInterface;

final readonly class VersionedRemoval
{
    public function __construct(private EntityManagerInterface $entities)
    {
    }

    public function remove(IdInterface $entity, int $version): void
    {
        $class = $entity::class;
        $versionField = $this->entities->getClassMetadata($class)->versionField;
        if (null === $versionField) {
            throw new LogicException('Versioned removal requires a versioned entity.');
        }

        $this->entities->wrapInTransaction(function () use ($entity, $version, $class, $versionField): void {
            // Claim the row before running ORM removal and its lifecycle listeners.
            $claimed = $this->entities->createQueryBuilder()
                ->update($class, 'row')
                ->set('row.'.$versionField, 'row.'.$versionField.' + 1')
                ->where('row.id = :id AND row.'.$versionField.' = :version')
                ->setParameter('id', $entity->id)
                ->setParameter('version', $version)
                ->getQuery()
                ->execute();
            if (1 !== $claimed) {
                throw OptimisticLockException::lockFailed($entity);
            }

            $this->entities->remove($entity);
        });
    }
}
