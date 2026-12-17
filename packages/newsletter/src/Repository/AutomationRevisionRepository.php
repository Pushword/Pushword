<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Repository;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\AbstractQuery;
use Doctrine\Persistence\ManagerRegistry;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\AutomationRevision;
use Pushword\Newsletter\Entity\AutomationStep;

/**
 * @extends ServiceEntityRepository<AutomationRevision>
 *
 * @phpstan-import-type Step from AutomationRevision
 */
final class AutomationRevisionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AutomationRevision::class);
    }

    /** Read the persisted sequence even when Doctrine already holds edited or removed steps. */
    public function snapshot(Automation $automation): AutomationRevision
    {
        $manager = $this->getEntityManager();
        /** @var array{audience: ?int, name: string, enabled: bool, transactional: bool, omitPostalAddress: bool, source: string, triggerWhen: array<mixed>, hosts: string[], recipientWhen: array<mixed>, stopWhen: array<mixed>, activeFrom: DateTimeImmutable, updatedAt: DateTimeInterface} $settings */
        $settings = $manager->createQueryBuilder()
            ->select('IDENTITY(a.audience) AS audience, a.name, a.enabled, a.transactional, a.omitPostalAddress')
            ->addSelect('a.source, a.triggerWhen, a.hosts, a.recipientWhen, a.stopWhen, a.activeFrom, a.updatedAt')
            ->from(Automation::class, 'a')
            ->where('a.id = :id')
            ->setParameter('id', $automation->id)
            ->getQuery()->getSingleResult(AbstractQuery::HYDRATE_ARRAY);
        $savedAt = DateTimeImmutable::createFromInterface($settings['updatedAt']);
        unset($settings['updatedAt']);
        $settings['activeFrom'] = $settings['activeFrom']->format('Y-m-d H:i:s');

        /** @var list<Step> $steps */
        $steps = $manager->createQueryBuilder()
            ->select('s.id, s.utmId, s.position, s.delayMinutes, s.subject, s.bodyMarkdown')
            ->from(AutomationStep::class, 's')
            ->where('s.automation = :automation')
            ->setParameter('automation', $automation)
            ->orderBy('s.position', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()->getArrayResult();

        return new AutomationRevision($automation, $automation->version, $savedAt, $settings, $steps);
    }

    /** @return array<int, DateTimeImmutable> */
    public function datesFor(Automation $automation): array
    {
        /** @var list<array{version: int, savedAt: DateTimeImmutable}> $rows */
        $rows = $this->createQueryBuilder('r')
            ->select('r.version, r.savedAt')
            ->where('r.automation = :automation AND r.version < :version')
            ->setParameter('automation', $automation)
            ->setParameter('version', $automation->version)
            ->orderBy('r.version', 'DESC')
            ->getQuery()->getArrayResult();

        return array_column($rows, 'savedAt', 'version');
    }

    public function findFor(Automation $automation, int $version): ?AutomationRevision
    {
        return $version < $automation->version ? $this->findOneBy(['automation' => $automation, 'version' => $version]) : null;
    }
}
