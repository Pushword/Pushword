<?php

declare(strict_types=1);

namespace Pushword\Admin\Crud;

use Doctrine\ORM\Query\Expr\OrderBy;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Orm\EntityRepositoryInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use Override;
use Pushword\Core\Entity\User;
use SortDirection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

#[AsDecorator(decorates: EntityRepositoryInterface::class)]
final readonly class PinnedEntityRepository implements EntityRepositoryInterface
{
    public function __construct(
        #[AutowireDecorated]
        private EntityRepositoryInterface $inner,
        private Security $security,
    ) {
    }

    #[Override]
    public function createQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        $query = $this->inner->createQueryBuilder($searchDto, $entityDto, $fields, $filters);
        $user = $this->security->getUser();
        if (! $user instanceof User || [] !== $searchDto->getCustomSort()) {
            return $query;
        }

        $request = $searchDto->getRequest();
        $list = $request->attributes->getString('_route');
        // After upload the picker can only select a card rendered on the first page.
        $pins = 'admin_media_index' === $list && $request->query->has('pwMediaPickerSelect')
            ? [$request->query->getInt('pwMediaPickerSelect')]
            : $user->getListPins($list);
        if ([] === $pins || 'calendar' === $request->query->get('view')) {
            return $query;
        }

        // Rank before pagination, keeping the list's own order within each group.
        /** @var list<OrderBy> $defaultOrder */
        $defaultOrder = $query->getDQLPart('orderBy');
        $query->addSelect('CASE WHEN entity.id IN (:pinnedIds) THEN 1 ELSE 0 END AS HIDDEN pinRank')
            ->setParameter('pinnedIds', $pins)
            ->orderBy('pinRank', SortDirection::Descending);
        foreach ($defaultOrder as $order) {
            $query->addOrderBy($order);
        }

        return $query;
    }
}
