<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Menu;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Admin\Menu\AdminMenuItemsEvent;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('integration')]
final class AbstractRouteMenuWithHostsSubscriberTest extends KernelTestCase
{
    public function testMultipleHostsYieldSubMenuWithAllAndPerHost(): void
    {
        self::bootKernel();

        /** @var SiteRegistry $siteRegistry */
        $siteRegistry = self::getContainer()->get(SiteRegistry::class);
        $hosts = $siteRegistry->getHosts();

        $subscriber = new TestMenuSubscriber($siteRegistry);
        $event = new AdminMenuItemsEvent();
        $subscriber->onMenuItems($event);

        $items = $event->getItems();
        self::assertCount(1, $items);
        self::assertSame(300, $items[0]['weight']);

        $dto = $items[0]['item']->getAsDto();
        self::assertSame('Test Menu', $dto->getLabel());

        if (\count($hosts) <= 1) {
            self::assertEmpty($dto->getSubItems());

            return;
        }

        $subItems = $dto->getSubItems();
        self::assertCount(\count($hosts) + 1, $subItems); // "All" + each host
        self::assertSame('adminMenuAllHosts', $subItems[0]->getLabel());
        self::assertSame('pw-menu-all', $subItems[0]->getCssClass());

        foreach ($hosts as $i => $host) {
            self::assertSame($host, $subItems[$i + 1]->getLabel());
        }
    }

    #[TestWith([null])]
    #[TestWith(['ROLE_PUSHWORD_ADMIN'])]
    public function testThePermissionReachesTheItem(?string $permission): void
    {
        self::bootKernel();

        $event = new AdminMenuItemsEvent();
        new TestMenuSubscriber(self::getContainer()->get(SiteRegistry::class), $permission)->onMenuItems($event);

        self::assertSame($permission, $event->getItems()[0]['item']->getAsDto()->getPermission());
    }

    public function testGetSubscribedEventsReturnsAdminMenuEvent(): void
    {
        $events = TestMenuSubscriber::getSubscribedEvents();
        self::assertArrayHasKey(AdminMenuItemsEvent::NAME, $events);
        self::assertSame('onMenuItems', $events[AdminMenuItemsEvent::NAME]);
    }
}
