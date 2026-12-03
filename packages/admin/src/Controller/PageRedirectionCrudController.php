<?php

declare(strict_types=1);

namespace Pushword\Admin\Controller;

use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use LogicException;
use Override;
use Pushword\Admin\FormField\AbstractField;
use Pushword\Core\Entity\Page;

class PageRedirectionCrudController extends PageCrudController
{
    protected const string FORM_FIELD_KEY = 'admin_redirection_form_fields';

    protected const bool CALENDAR_AVAILABLE = false;

    private ?AdminUrlGenerator $adminUrlGenerator = null;

    #[Override]
    public function configureCrud(Crud $crud): Crud
    {
        $crud = parent::configureCrud($crud);

        return $crud
            ->setEntityLabelInSingular('adminLabelRedirection')
            ->setEntityLabelInPlural('adminLabelRedirection')
            ->showEntityActionsInlined();
    }

    #[Override]
    public function configureFields(string $pageName): iterable
    {
        if (Crud::PAGE_INDEX === $pageName) {
            return [
                TextField::new('slug', 'adminPageRedirectionFrom')
                    ->setSortable(false)
                    ->renderAsHtml()
                    ->formatValue(fn (?string $value, Page $page): string => $this->formatFromColumn($page)),
                TextField::new('mainContent', 'adminPageRedirectionTo')
                    ->setSortable(false)
                    ->renderAsHtml()
                    ->formatValue(fn (?string $value, Page $page): string => $this->formatToColumn($page)),
            ];
        }

        return parent::configureFields($pageName);
    }

    #[Override]
    public function createIndexQueryBuilder(
        SearchDto $searchDto,
        EntityDto $entityDto,
        FieldCollection $fields,
        FilterCollection $filters,
    ): QueryBuilder {
        $queryBuilder = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);
        $alias = $queryBuilder->getRootAliases()[0] ?? 'entity';

        return $queryBuilder
            ->andWhere(sprintf('%s.mainContent LIKE :redirectionPrefix', $alias))
            ->setParameter('redirectionPrefix', 'Location:%');
    }

    #[Override]
    protected function hideRedirectionsFromIndex(): bool
    {
        return false;
    }

    /** @return iterable<FieldInterface|string> */
    #[Override]
    protected function getFormFieldsDefinition(): iterable
    {
        foreach (parent::getFormFieldsDefinition() as $field) {
            if ($field instanceof FieldInterface && 'h1' === $field->getAsDto()->getProperty()) {
                continue;
            }

            yield $field;
        }
    }

    /** @param array<int|string, mixed>|class-string<AbstractField<Page>> $block */
    #[Override]
    protected function buildSettingsFieldset(string $groupName, array|string $block): FormField
    {
        if ('adminPagePermanlienLabel' === $groupName) {
            return FormField::addFieldset('adminPageRedirectionFrom');
        }

        return parent::buildSettingsFieldset($groupName, $block);
    }

    private function formatFromColumn(Page $page): string
    {
        $path = trim(sprintf('%s/%s', $page->host, $page->slug), '/');
        $editUrl = $this->buildEditUrl($page);

        return sprintf(
            '<a href="%s" class="pw-list-title d-flex align-items-center gap-2">'
            .'<span class="text-truncate">%s</span>'
            .'<i class="fa fa-edit opacity-50" aria-hidden="true"></i>'
            .'</a>',
            htmlspecialchars($editUrl, \ENT_QUOTES),
            htmlspecialchars($path, \ENT_QUOTES),
        );
    }

    private function formatToColumn(Page $page): string
    {
        if (! $page->hasRedirection()) {
            return '';
        }

        $target = $page->getRedirectionUrl();
        $truncated = mb_strlen($target) > 40 ? mb_substr($target, 0, 40).'...' : $target;

        return sprintf(
            '<a href="%s" target="_blank" rel="noopener noreferrer" title="%s">%s</a>',
            htmlspecialchars($target, \ENT_QUOTES),
            htmlspecialchars($target, \ENT_QUOTES),
            htmlspecialchars($truncated, \ENT_QUOTES),
        );
    }

    private function buildEditUrl(Page $page): string
    {
        $generator = clone $this->getAdminUrlGenerator();

        return $generator
            ->setController(static::class)
            ->setAction(Action::EDIT)
            ->setEntityId($page->id)
            ->generateUrl();
    }

    private function getAdminUrlGenerator(): AdminUrlGenerator
    {
        if ($this->adminUrlGenerator instanceof AdminUrlGenerator) {
            return $this->adminUrlGenerator;
        }

        if (! isset($this->container)) {
            throw new LogicException('Container not available to generate admin URLs.');
        }

        /** @var AdminUrlGenerator $adminUrlGenerator */
        $adminUrlGenerator = $this->container->get(AdminUrlGenerator::class);

        $this->adminUrlGenerator = $adminUrlGenerator;

        return $this->adminUrlGenerator;
    }
}
