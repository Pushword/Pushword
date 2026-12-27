<?php

declare(strict_types=1);

namespace Pushword\Admin\Menu;

use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\RouteMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\SubMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/** Pass the role the route asks for, so the item stays hidden from whoever it would refuse. */
#[AutoconfigureTag('kernel.event_subscriber')]
abstract readonly class AbstractRouteMenuWithHostsSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private SiteRegistry $siteRegistry,
        private string $label,
        private string $icon,
        private string $routeName,
        private int $weight,
        private ?string $permission = null,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            AdminMenuItemsEvent::NAME => 'onMenuItems',
        ];
    }

    public function onMenuItems(AdminMenuItemsEvent $event): void
    {
        $item = $this->menuItem();
        if (null !== $this->permission) {
            $item->setPermission($this->permission);
        }

        $event->addMenuItem($item, $this->weight);
    }

    private function menuItem(): RouteMenuItem|SubMenuItem
    {
        $hosts = $this->siteRegistry->getHosts();
        if (\count($hosts) <= 1) {
            return MenuItem::linkToRoute($this->label, $this->icon, $this->routeName);
        }

        $subItems = [
            MenuItem::linkToRoute('adminMenuAllHosts', 'fa fa-globe', $this->routeName)->setCssClass('pw-menu-all'),
        ];

        foreach ($hosts as $host) {
            $subItems[] = MenuItem::linkToRoute(
                $host,
                'fa fa-globe',
                $this->routeName,
                ['host' => $host],
            );
        }

        return MenuItem::subMenu($this->label, $this->icon)->setSubItems($subItems);
    }
}
