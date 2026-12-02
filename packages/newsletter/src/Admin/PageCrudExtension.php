<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface;
use Pushword\Admin\Crud\PageCrudExtensionInterface;
use Pushword\Core\Entity\Page;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class PageCrudExtension implements PageCrudExtensionInterface
{
    public function __construct(private UrlGeneratorInterface $urls)
    {
    }

    public function configureActions(Actions $actions): void
    {
        $actions->add(Crud::PAGE_EDIT, Action::new('newsletterFromPage', 'newsletter.campaign.action.fromPage', 'fa fa-envelope')
            ->displayIf(static fn (Page $page): bool => ! $page->hasRedirection())
            ->linkToUrl(fn (Page $page): string => $this->urls->generate('admin_newsletter_campaign_new', ['fromPage' => $page->id])));
    }

    public function configureFilters(Filters $filters): void
    {
    }

    /** @return iterable<FieldInterface|string> */
    public function configureFields(string $pageName): iterable
    {
        return [];
    }
}
