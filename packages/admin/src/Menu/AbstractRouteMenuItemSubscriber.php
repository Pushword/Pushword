<?php

declare(strict_types=1);

namespace Pushword\Admin\Menu;

use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/** Pass the role the route asks for, so the item stays hidden from whoever it would refuse. */
#[AutoconfigureTag('kernel.event_subscriber')]
abstract readonly class AbstractRouteMenuItemSubscriber implements EventSubscriberInterface
{
    public function __construct(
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
        $item = MenuItem::linkToRoute($this->label, $this->icon, $this->routeName);
        if (null !== $this->permission) {
            $item->setPermission($this->permission);
        }

        $event->addMenuItem($item, $this->weight);
    }
}
