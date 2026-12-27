<?php

declare(strict_types=1);

namespace Pushword\Admin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\ControllerMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\RouteMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Context\AdminContextInterface;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Menu\MenuItemInterface;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Provider\AdminContextProviderInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\CrudDto;
use Pushword\Admin\Menu\AdminMenuItemsEvent;
use Pushword\Api\Security\ApiTokenAuthenticator;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @docs to extend or modify AdminMenu, see https://pushword.com/docs/extension/admin-menu
 */
final readonly class AdminMenu
{
    public function __construct(
        private SiteRegistry $apps,
        private AdminContextProviderInterface $adminContextProvider,
        private RequestStack $requestStack,
        private EventDispatcherInterface $eventDispatcher,
        private Security $security,
    ) {
    }

    /**
     * @return iterable<int, array{weight: int, item: MenuItemInterface}>
     */
    private function collectMenuItems(): iterable
    {
        yield [
            'weight' => 1000,
            'item' => $this->buildPageMenu(),
        ];

        yield [
            'weight' => 900,
            'item' => $this->buildRedirectionMenu(),
        ];

        yield [
            'weight' => 800,
            'item' => MenuItem::linkTo(
                MediaCrudController::class,
                'adminLabelMedias',
                'fas fa-images',
            ),
        ];

        yield [
            'weight' => 750,
            'item' => $this->buildCheatSheetMenu(),
        ];

        if ($this->security->isGranted('ROLE_SUPER_ADMIN')) {
            yield [
                'weight' => 700,
                'item' => MenuItem::linkTo(
                    UserCrudController::class,
                    'adminLabelUsers',
                    'fas fa-users',
                ),
            ];
        }

        yield [
            'weight' => 500,
            'item' => MenuItem::section('adminLabelTools'),
        ];

        if (class_exists(ApiTokenAuthenticator::class)) {
            yield [
                'weight' => 460,
                'item' => MenuItem::linkToRoute('adminApiAccessTitle', 'fas fa-key', 'admin_api_access'),
            ];
        }
    }

    /**
     * Configure the admin menu items.
     *
     * This method dispatches the {@see AdminMenuItemsEvent} event to allow bundles and end users
     * to customize the menu items. You can listen to this event in two ways:
     *
     * ## Adding an item
     *
     * Create an EventSubscriber that listens to `AdminMenuItemsEvent::NAME` and use `addMenuItem()`:
     *
     * ```php
     * use Pushword\Admin\Menu\AdminMenuItemsEvent;
     * use Symfony\Component\EventDispatcher\EventSubscriberInterface;
     *
     * class MyMenuSubscriber implements EventSubscriberInterface
     * {
     *     public static function getSubscribedEvents(): array
     *     {
     *         return [AdminMenuItemsEvent::NAME => 'onMenuItems'];
     *     }
     *
     *     public function onMenuItems(AdminMenuItemsEvent $event): void
     *     {
     *         $event->addMenuItem(
     *             MenuItem::linkToRoute('My Custom Page', 'fa fa-star', 'my_route'),
     *             500 // weight (higher = appears first)
     *         );
     *     }
     * }
     * ```
     *
     * ## Editing the full menu
     *
     * To completely replace the menu, use `setItems()` in your subscriber:
     *
     * ```php
     * public function onMenuItems(AdminMenuItemsEvent $event): void
     * {
     *     $items = $event->getItems();
     *     // Modify $items array as needed
     *     $event->setItems($items);
     * }
     * ```
     *
     * @return iterable<int, MenuItemInterface>
     */
    public function configureMenuItems(): iterable
    {
        $items = iterator_to_array($this->collectMenuItems());

        // Dispatcher l'événement pour permettre aux bundles et utilisateurs de personnaliser le menu
        $event = new AdminMenuItemsEvent();
        foreach ($items as $entry) {
            $event->addMenuItem($entry['item'], $entry['weight']);
        }

        $this->eventDispatcher->dispatch($event, AdminMenuItemsEvent::NAME);

        // Récupérer les items depuis l'événement (peuvent avoir été modifiés par les listeners)
        $items = $event->getItems();

        // Trier par poids (ordre décroissant : poids élevé = affiché en premier)
        usort($items, static fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);

        // Retourner les items triés
        foreach ($items as $entry) {
            yield $entry['item'];
        }
    }

    private function buildPageMenu(): MenuItemInterface
    {
        $hosts = $this->apps->getHosts();
        $hasMultipleHostsOrLocales = $this->hasMultipleHostsOrLocales();

        if (! $hasMultipleHostsOrLocales) {
            return MenuItem::linkTo(
                PageCrudController::class,
                'adminLabelContent',
                'fas fa-file',
            );
        }

        $listItem = MenuItem::linkTo(
            PageCrudController::class,
            'adminLabelList',
            'fas fa-list',
        )->setCssClass('d-none');
        $subItems = [$listItem];

        foreach ($hosts as $host) {
            $subItems = [
                ...$subItems,
                ...$this->createHostMenuItems($host, PageCrudController::class),
            ];
        }

        $subItems[] = MenuItem::linkToRoute(
            'adminTranslationReviewTitle',
            'fas fa-language',
            'admin_translation_review',
        );

        return MenuItem::subMenu('adminLabelContent', 'fas fa-file')->setSubItems($subItems);
    }

    private function buildCheatSheetMenu(): RouteMenuItem
    {
        $cheatSheetItem = MenuItem::linkToRoute(
            'adminLabelCheatsheet',
            'fa fa-book',
            'cheatsheetEditRoute',
        );

        if ($this->isCheatSheetActive()) {
            $cheatSheetItem->getAsDto()->setSelected(true);
        }

        return $cheatSheetItem;
    }

    private function buildRedirectionMenu(): MenuItemInterface
    {
        $hosts = $this->apps->getHosts();
        $hasMultipleHostsOrLocales = $this->hasMultipleHostsOrLocales();

        if (! $hasMultipleHostsOrLocales) {
            return MenuItem::linkTo(
                PageRedirectionCrudController::class,
                'adminLabelRedirection',
                'fa fa-random',
            );
        }

        $listItem = MenuItem::linkTo(
            PageRedirectionCrudController::class,
            'adminLabelList',
            'fas fa-list',
        )->setCssClass('d-none');
        $subItems = [$listItem];

        foreach ($hosts as $host) {
            $subItems = [
                ...$subItems,
                ...$this->createHostMenuItems($host, PageRedirectionCrudController::class),
            ];
        }

        return MenuItem::subMenu('adminLabelRedirection', 'fa fa-random')->setSubItems(
            $subItems,
        );
    }

    private function hasMultipleHostsOrLocales(): bool
    {
        $hosts = $this->apps->getHosts();
        if (\count($hosts) > 1) {
            return true;
        }

        foreach ($hosts as $host) {
            $locales = $this->apps->get($host)->getLocales();
            if (\count($locales) > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return ControllerMenuItem[]
     */
    private function createHostMenuItems(string $host, string $controller): array
    {
        $app = $this->apps->get($host);
        $locales = $app->getLocales();

        if (\count($locales) <= 1) {
            return [$this->createHostLocaleMenuItem($host, null, $controller)];
        }

        $items = [];
        foreach ($locales as $locale) {
            $items[] = $this->createHostLocaleMenuItem($host, $locale, $controller);
        }

        return $items;
    }

    private function createHostLocaleMenuItem(
        string $host,
        ?string $locale,
        string $controller,
    ): ControllerMenuItem {
        $label = null !== $locale ? $host.' ('.$locale.')' : $host;

        $menuItem = MenuItem::linkTo($controller, $label)->setQueryParameter(
            'filters[host]',
            [
                'comparison' => '=',
                'value' => $host,
            ],
        );

        if (null !== $locale) {
            $menuItem->setQueryParameter('filters[locale]', [
                'comparison' => '=',
                'value' => $locale,
            ]);
        }

        if ($this->isHostLocaleActive($host, $locale, $controller)) {
            $menuItem->getAsDto()->setSelected(true);
        }

        return $menuItem;
    }

    private function isHostLocaleActive(
        string $host,
        ?string $locale,
        string $controller,
    ): bool {
        $context = $this->adminContextProvider->getContext();

        if (! $context instanceof AdminContextInterface) {
            return false;
        }

        $crud = $context->getCrud();
        if (! $crud instanceof CrudDto || $crud->getControllerFqcn() !== $controller) {
            return false;
        }

        /** @var array<string, mixed> $filters */
        $filters = $context->getRequest()->query->all(EA::FILTERS);
        $filteredHost = \is_array($filters['host'] ?? null)
          ? $filters['host']['value'] ?? null
          : null;
        $filteredLocale = \is_array($filters['locale'] ?? null)
          ? $filters['locale']['value'] ?? null
          : null;

        if (\is_string($filteredHost)) {
            if ($filteredHost !== $host) {
                return false;
            }

            if (null !== $locale) {
                return $filteredLocale === $locale;
            }

            return null === $filteredLocale;
        }

        $entityDto = $context->getEntity();
        $entity = $entityDto->getInstance();
        if (! \is_object($entity) || ! property_exists($entity, 'host')) {
            return false;
        }

        if ($entity->host !== $host) {
            return false;
        }

        if (null !== $locale && property_exists($entity, 'locale')) {
            return $entity->locale === $locale;
        }

        return true;
    }

    private function isCheatSheetActive(): bool
    {
        $context = $this->adminContextProvider->getContext();
        if ($context instanceof AdminContextInterface) {
            $crud = $context->getCrud();
            if (
                $crud instanceof CrudDto
                && PageCheatSheetCrudController::class === $crud->getControllerFqcn()
            ) {
                return true;
            }
        }

        $request = $this->requestStack->getCurrentRequest();
        if (! $request instanceof Request) {
            return false;
        }

        if (\in_array($request->attributes->get('_route'), ['cheatsheetEditRoute', 'admin_cheatsheet_create'], true)) {
            return true;
        }

        $path = $request->getPathInfo();

        return str_starts_with($path, '/admin/page-cheat-sheet');
    }
}
