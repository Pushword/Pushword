<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\Security;

use PHPUnit\Framework\TestCase;
use Pushword\Admin\Controller\AdminFragmentController;
use Pushword\Admin\Controller\ApiAccessController;
use Pushword\Admin\Controller\MarkdownCheatsheetController;
use Pushword\Admin\Controller\PageCheatSheetCrudController;
use Pushword\Admin\Controller\PageRedirectionCrudController;
use Pushword\Admin\Controller\TranslationReviewController;
use Pushword\Admin\Controller\UserCrudController;
use Pushword\Api\Controller\MediaApiController;
use Pushword\Api\Controller\PageApiController;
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
        $routes->add('api_page_search', new Route('/api/page/search', ['_controller' => PageApiController::class.'::search']));
        $routes->add('api_media_list', new Route('/api/media', ['_controller' => MediaApiController::class.'::list']));
        $routes->add('catalog_v10', new Route('/api/catalog/v10', ['_controller' => 'Acme\\Catalog10\\Controller\\CatalogController::list']));
        $routes->add('catalog_v2', new Route('/api/catalog/v2', ['_controller' => 'Acme\\Catalog2\\Controller\\CatalogController::list']));
        $routes->add('custom', new Route('/api/stock', ['_controller' => 'Acme\\StockBundle\\Controller\\StockController::list']));
        $routes->add('anonymous', new Route('/api/anonymous'));
        $routes->add('service_id', new Route('/api/service', ['_controller' => 'services.Acme\\Services\\Controller\\ServiceController::list']));
        $routes->add('framework', new Route('/admin/filters', ['_controller' => 'EasyCorp\\Bundle\\EasyAdminBundle\\Controller\\AdminController::filters']));

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);
        $sections = new ApiTokenSections($router);

        self::assertSame([
            'Acme · Catalog2' => 'section:Acme.Catalog2',
            'Acme · Catalog10' => 'section:Acme.Catalog10',
            'Acme · Stock Bundle' => 'section:Acme.StockBundle',
            'Admin Block Editor' => 'section:AdminBlockEditor',
            'adminLabelCheatsheet' => 'section:cheatsheet',
            'adminLabelContent' => 'section:pages',
            'adminLabelMedias' => 'section:media',
            'adminLabelRedirection' => 'section:redirections',
            'adminLabelUsers' => 'section:users',
        ], $sections->choices());
        self::assertSame('users', $sections->forRoute('admin_user_list', UserCrudController::class.'::index'));
        self::assertSame('pages', $sections->forRoute('admin_fragment', AdminFragmentController::class.'::render'));
        self::assertSame('pages', $sections->forRoute('admin_translation_review', TranslationReviewController::class.'::index'));
        foreach (['pushword_page_toggle_publish', 'pushword_page_toggle_hold', 'pushword_page_inline_update'] as $action) {
            self::assertSame('pages', $sections->forRoute($action, PageRedirectionCrudController::class.'::inlineUpdate'));
        }
        self::assertSame('cheatsheet', $sections->forRoute('admin_markdown_cheatsheet', MarkdownCheatsheetController::class.'::index'));
        self::assertNull($sections->forRoute('admin_api_access', ApiAccessController::class.'::access'));
    }
}
