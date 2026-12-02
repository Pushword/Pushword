<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\Security;

use PHPUnit\Framework\TestCase;
use Pushword\Admin\Controller\AdminFragmentController;
use Pushword\Admin\Controller\ApiAccessController;
use Pushword\Admin\Controller\MarkdownCheatsheetController;
use Pushword\Admin\Controller\PageCheatSheetCrudController;
use Pushword\Admin\Controller\PageRedirectionCrudController;
use Pushword\Admin\Controller\UserCrudController;
use Pushword\Api\Security\ApiTokenSections;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

final class ApiTokenSectionsTest extends TestCase
{
    public function testListsSectionsFromInstalledAdminAndApiRoutes(): void
    {
        $routes = new RouteCollection();
        $routes->add('public_reviews', new Route('/reviews/api/updates', ['_controller' => 'Pushword\\Reviews\\Controller\\ReviewsController::list']));
        $routes->add('pushword_switch_user', new Route('/admin/_switch-user'));
        $routes->add('admin_tokens', new Route('/admin/api-access', ['_controller' => ApiAccessController::class.'::access']));
        $routes->add('admin_cheatsheet', new Route('/admin/cheatsheet', ['_controller' => PageCheatSheetCrudController::class.'::index']));
        $routes->add('admin_redirections', new Route('/admin/redirections', ['_controller' => PageRedirectionCrudController::class.'::index']));
        $routes->add('editor', new Route('/admin/editor/preview', ['_controller' => 'Pushword\\AdminBlockEditor\\Controller\\BlockController::preview']));
        $routes->add('custom', new Route('/api/stock', ['_controller' => 'Acme\\StockBundle\\Controller\\StockController::list']));
        $routes->add('anonymous', new Route('/api/anonymous'));
        $routes->add('service_id', new Route('/api/service', ['_controller' => 'services.Acme\\Services\\Controller\\ServiceController::list']));
        $routes->add('framework', new Route('/admin/filters', ['_controller' => 'EasyCorp\\Bundle\\EasyAdminBundle\\Controller\\AdminController::filters']));

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);
        $sections = new ApiTokenSections($router);

        self::assertSame([
            'Acme · Stock Bundle' => 'section:Acme.StockBundle',
            'Admin Block Editor' => 'section:AdminBlockEditor',
            'adminLabelCheatsheet' => 'section:cheatsheet',
            'adminLabelRedirection' => 'section:redirections',
            'adminLabelUsers' => 'section:users',
        ], $sections->choices());
        self::assertSame('users', $sections->forRoute('admin_user_list', UserCrudController::class.'::index'));
        self::assertSame('pages', $sections->forRoute('admin_fragment', AdminFragmentController::class.'::render'));
        self::assertSame('cheatsheet', $sections->forRoute('admin_markdown_cheatsheet', MarkdownCheatsheetController::class.'::index'));
        self::assertNull($sections->forRoute('admin_api_access', ApiAccessController::class.'::access'));
    }
}
