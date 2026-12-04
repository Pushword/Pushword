<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Admin\Filter;

use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Filter\FilterInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FieldDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FilterDataDto;
use EasyCorp\Bundle\EasyAdminBundle\Filter\FilterTrait;
use Symfony\Component\Form\Extension\Core\Type\TextType;

final class ContactTagFilter implements FilterInterface
{
    use FilterTrait;

    public static function new(): self
    {
        return new self()
            ->setFilterFqcn(self::class)
            ->setProperty('tags')
            ->setLabel('newsletter.contact.field.tags')
            ->setFormType(TextType::class)
            ->setFormTypeOption('required', false)
            ->setFormTypeOption('label_attr', ['id' => 'newsletter-contact-tag-filter-label'])
            ->setFormTypeOption('attr', ['aria-labelledby' => 'newsletter-contact-tag-filter-label']);
    }

    public function apply(QueryBuilder $queryBuilder, FilterDataDto $filterDataDto, ?FieldDto $fieldDto, EntityDto $entityDto): void
    {
        $tag = $filterDataDto->getValue();
        if (! \is_string($tag) || '' === $tag) {
            return;
        }

        $alias = $filterDataDto->getEntityAlias();
        $parameter = $filterDataDto->getParameterName();
        $queryBuilder
            ->andWhere("JSON_ARRAY_HAS($alias.tags, :$parameter) = 1")
            ->setParameter($parameter, $tag);
    }
}
