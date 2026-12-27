<?php

declare(strict_types=1);

namespace Pushword\Version\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Pushword\Version\Entity\VersionLog;

/**
 * @extends ServiceEntityRepository<VersionLog>
 */
class VersionLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VersionLog::class);
    }

    /**
     * What wrote each version of an entity. Older releases logged a restoration on the
     * version it took back, which something else had written.
     *
     * @return array<string, string> version => VersionLog::ACTION_*
     */
    public function actionsOf(string $type, int $entityId): array
    {
        /** @var list<array{version: string, action: string}> $rows */
        $rows = $this->createQueryBuilder('l')
            ->select('l.version, l.action')
            ->where('l.type = :type AND l.entityId = :id AND l.version IS NOT NULL')
            ->andWhere('l.action != :restored OR l.restoredFrom IS NOT NULL')
            ->setParameter('type', $type)
            ->setParameter('id', $entityId)
            ->setParameter('restored', VersionLog::ACTION_RESTORED)
            ->getQuery()->getArrayResult();

        return array_column($rows, 'action', 'version');
    }
}
