<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Enum\CampaignCounter;
use Pushword\Newsletter\Enum\CampaignStatus;
use Pushword\Newsletter\Enum\EditorialStage;

/**
 * @extends ServiceEntityRepository<Campaign>
 */
class CampaignRepository extends ServiceEntityRepository
{
    /** Not armed yet: nothing has been frozen and nobody has received anything. */
    private const array PENDING = [CampaignStatus::Draft->value, CampaignStatus::Scheduled->value];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Campaign::class);
    }

    public function deleteAtVersion(Campaign $campaign): bool
    {
        // Doctrine's entity DELETE does not check the version.
        $deleted = $this->createQueryBuilder('c')
            ->delete()
            ->where('c.id = :id AND c.version = :version')
            ->setParameter('id', $campaign->id)
            ->setParameter('version', $campaign->version)
            ->getQuery()
            ->execute();
        $this->getEntityManager()->detach($campaign);

        return 1 === $deleted;
    }

    /**
     * Add one to a tally in the database, past the entity's version. That version
     * guards what editors write: were a click to move it while the campaign is
     * going out, the sender's own copy would be stale and its next write refused
     * — with the mail already delivered and nothing to show for it.
     */
    public function increment(Campaign $campaign, CampaignCounter $counter): void
    {
        $field = $counter->value;
        $this->createQueryBuilder('c')
            ->update()
            ->set('c.'.$field, 'c.'.$field.' + 1')
            ->where('c.id = :id')
            ->setParameter('id', $campaign->id)
            ->getQuery()
            ->execute();

        match ($counter) {
            CampaignCounter::Sent => $campaign->incrementSent(),
            CampaignCounter::Failed => $campaign->incrementFailed(),
            CampaignCounter::Unsubscribed => $campaign->incrementUnsub(),
            CampaignCounter::Bounced => $campaign->incrementBounce(),
            CampaignCounter::Clicked => $campaign->incrementClick(),
        };

        // Already written: the next flush must neither save it again nor bump the version for it.
        $this->getEntityManager()->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($campaign), $field, $campaign->{$field});
    }

    /** @return list<array{id: int, subject: string, workingTitle: string, editorialStage: EditorialStage, version: int, automationId: int|null, status: CampaignStatus, scheduledAt: DateTimeImmutable|null, sentAt: DateTimeImmutable|null, audience: string|null, mainHost: string|null}> */
    public function indexRows(): array
    {
        /** @var list<array{id: int, subject: string, workingTitle: string, editorialStage: EditorialStage, version: int, automationId: int|null, status: CampaignStatus, scheduledAt: DateTimeImmutable|null, sentAt: DateTimeImmutable|null, audience: string|null, mainHost: string|null}> $rows */
        $rows = $this->createQueryBuilder('c')
            ->select('c.id, c.subject, c.workingTitle, c.editorialStage, c.version, IDENTITY(c.automation) AS automationId, c.status, c.scheduledAt, c.sentAt, a.name AS audience, a.mainHost')
            ->leftJoin('c.audience', 'a')
            ->orderBy('c.id', 'DESC')
            ->getQuery()
            ->getArrayResult();

        return $rows;
    }

    /**
     * Scheduled campaigns whose date has passed — the tick materialises them.
     *
     * @return list<Campaign>
     */
    public function findDue(DateTimeImmutable $now): array
    {
        /** @var list<Campaign> $campaigns */
        $campaigns = $this->createQueryBuilder('c')
            ->andWhere('c.status = :scheduled')
            ->andWhere('c.scheduledAt <= :now')
            ->setParameter('scheduled', CampaignStatus::Scheduled->value)
            ->setParameter('now', $now)
            ->orderBy('c.scheduledAt', 'ASC')
            ->getQuery()
            ->getResult();

        return $campaigns;
    }

    /**
     * The campaigns an automation produced that have not gone out yet: still
     * editable, still cancellable, and still worth asking the source about.
     *
     * @return list<Campaign>
     */
    public function findPendingTriggered(): array
    {
        /** @var list<Campaign> $campaigns */
        $campaigns = $this->createQueryBuilder('c')
            ->andWhere('c.status IN (:pending)')
            ->andWhere('c.automation IS NOT NULL')
            ->setParameter('pending', self::PENDING)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $campaigns;
    }

    /**
     * Has any campaign for this subject already been armed? Past that point the
     * subject has been announced, whatever became of the steps after it.
     */
    public function hasArmed(Automation $automation, int $subjectId): bool
    {
        $count = (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.automation = :automation')
            ->andWhere('c.triggerSubjectId = :subjectId')
            ->andWhere('c.status NOT IN (:pending)')
            ->setParameter('automation', $automation)
            ->setParameter('subjectId', $subjectId)
            ->setParameter('pending', self::PENDING)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /** @return list<Campaign> */
    public function findSending(): array
    {
        /** @var list<Campaign> $campaigns */
        $campaigns = $this->createQueryBuilder('c')
            ->andWhere('c.status = :sending')
            ->setParameter('sending', CampaignStatus::Sending->value)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $campaigns;
    }
}
