<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Contracts\Menu\MenuItemInterface;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Provider\AdminContextProviderInterface;
use PHPUnit\Framework\TestCase;
use Pushword\Admin\Controller\AdminMenu;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Template\TemplateResolver;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class AdminMenuApiAccessTest extends TestCase
{
    public function testShowsTheApiAccessLinkWhenTheApiBundleIsInstalled(): void
    {
        $sites = new SiteRegistry([], new TemplateResolver(new Environment(new ArrayLoader()), new ArrayAdapter()), new ParameterBag());
        $menu = new AdminMenu(
            $sites,
            self::createStub(AdminContextProviderInterface::class),
            new RequestStack(),
            new EventDispatcher(),
            self::createStub(Security::class),
        );

        $routes = array_map(
            static fn (MenuItemInterface $item): ?string => $item->getAsDto()->getRouteName(),
            iterator_to_array($menu->configureMenuItems()),
        );

        self::assertContains('admin_api_access', $routes);
    }
}
