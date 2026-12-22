<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Repository;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use Pushword\Newsletter\Entity\Audience;

/**
 * @extends ServiceEntityRepository<Audience>
 */
#[AsDoctrineListener(event: Events::onClear)]
#[AsEntityListener(event: Events::postPersist, method: 'onClear', entity: Audience::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'onClear', entity: Audience::class)]
#[AsEntityListener(event: Events::postRemove, method: 'onClear', entity: Audience::class)]
class AudienceRepository extends ServiceEntityRepository
{
    /**
     * A page usually holds the same form several times (body, footer, pop-up), and
     * findOneBy() queries each time. Misses are kept too, until an audience is written.
     *
     * @var array<string, Audience|null>
     */
    private array $bySlug = [];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Audience::class);
    }

    public function findOneBySlug(string $slug): ?Audience
    {
        $slug = trim(strtolower($slug));
        if (! \array_key_exists($slug, $this->bySlug)) {
            $this->bySlug[$slug] = $this->findOneBy(['slug' => $slug]);
        }

        return $this->bySlug[$slug];
    }

    public function onClear(): void
    {
        $this->bySlug = [];
    }

    /** @return list<Audience> */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['slug' => 'ASC']);
    }
}
