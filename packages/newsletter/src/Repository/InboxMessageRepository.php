<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Pushword\Newsletter\Entity\InboxMessage;

/**
 * @extends ServiceEntityRepository<InboxMessage>
 */
class InboxMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InboxMessage::class);
    }

    /** @return list<InboxMessage> */
    public function findAwaitingPreview(): array
    {
        /** @var list<InboxMessage> $messages */
        $messages = $this->createQueryBuilder('m')
            ->innerJoin('m.campaign', 'c')
            ->andWhere('m.previewedAt IS NULL')
            ->orderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $messages;
    }
}
