<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Pushword\Api\Controller\ApiControllerInterface;
use Pushword\Api\Controller\DocsApiController;
use Pushword\Api\PushwordApiBundle;
use Pushword\Api\Routing\AdminRoutes;
use Pushword\Api\Security\ApiTokenSections;
use Pushword\Api\Service\OpenApiBuilder;
use Pushword\Core\PropertySchema\PagePropertySchemaRegistry;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Template\TemplateResolver;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class AdminRoutesTest extends TestCase
{
    public function testBundleAppendsAProcessorAfterTheExistingOnes(): void
    {
        $container = new ContainerBuilder();
        $loader = $container->register('routing.loader')->setArguments([null, [], [], ['first', 'second']]);
        new PushwordApiBundle()->build($container);
        foreach ($container->getCompilerPassConfig()->getBeforeOptimizationPasses() as $pass) {
            if ($pass instanceof AdminRoutes) {
                $pass->process($container);
            }
        }

        $processors = $loader->getArgument(3);
        self::assertIsArray($processors);
        self::assertCount(3, $processors);
        self::assertSame(['first', 'second'], array_slice($processors, 0, 2));
        self::assertInstanceOf(Definition::class, $processors[2]);
        self::assertSame(AdminRoutes::class, $processors[2]->getClass());
    }

    public function testOnlyAdminRoutesAreMirroredWhenApiRoutingIsImported(): void
    {
        $routes = new RouteCollection();
        $routes->add('home', new Route('/admin'));
        $routes->add('site', new Route('/administrator'));
        $routes->add('other', new Route('/shop/admin/42'));
        $edit = new Route('/admin/item/{id}', ['_controller' => 'App\Controller\Item::update'], ['id' => '\d+'], host: 'cms.test', schemes: ['https'], methods: ['PATCH']);
        $routes->add('edit_item', $edit, 42);
        $processor = new AdminRoutes();
        $processor($routes);
        self::assertCount(4, $routes);
        $routes->add('pushword_api_docs', new Route('/api/docs'));
        $processor($routes);
        self::assertCount(7, $routes);
        self::assertSame('/api/admin', $routes->get('pushword_api_admin_home')?->getPath());
        self::assertNull($routes->getPriority('pushword_api_admin_home'));
        self::assertSame('/admin/item/{id}', $edit->getPath());
        self::assertFalse($edit->hasDefault(AdminRoutes::ORIGINAL));
        $action = $routes->get('pushword_api_admin_edit_item');
        self::assertNotNull($action);
        self::assertSame('/api/admin/item/{id}', $action->getPath());
        self::assertSame('edit_item', $action->getDefault(AdminRoutes::ORIGINAL));
        self::assertSame(['PATCH'], $action->getMethods());
        self::assertSame(['https'], $action->getSchemes());
        self::assertSame('cms.test', $action->getHost());
        self::assertSame(42, $routes->getPriority('pushword_api_admin_edit_item'));

        $spec = $this->describe($routes);
        $paths = $spec['paths'];
        self::assertIsArray($paths);
        self::assertSame(['/api/admin', '/api/admin/item/{id}'], array_keys($paths));
        self::assertIsArray($paths['/api/admin']);
        self::assertSame(['get', 'post'], array_keys($paths['/api/admin']));
        self::assertIsArray($paths['/api/admin']['get']);
        self::assertArrayNotHasKey('requestBody', $paths['/api/admin']['get']);
        self::assertIsArray($paths['/api/admin/item/{id}']);
        $operation = $paths['/api/admin/item/{id}']['patch'];
        self::assertIsArray($operation);
        self::assertSame(['Admin'], $operation['tags']);
        self::assertSame('edit item', $operation['summary']);
        self::assertSame('pushword_api_admin_edit_item_PATCH', $operation['operationId']);
        self::assertSame('App.Controller', $operation['x-pushword-section']);
        self::assertSame('edit_item', $operation['x-pushword-admin-route']);
        self::assertSame([['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], $operation['parameters']);
        self::assertIsArray($operation['responses']);
        self::assertSame([200, 401, 403, 422], array_keys($operation['responses']));
        foreach ($operation['responses'] as $response) {
            self::assertIsArray($response);
            self::assertNotEmpty($response['description']);
        }

        $body = ['schema' => ['type' => 'object', 'additionalProperties' => true]];
        self::assertSame(['content' => ['application/json' => $body, 'multipart/form-data' => $body]], $operation['requestBody']);
    }

    public function testInstalledSyncActionsComplementControllerDescriptions(): void
    {
        $routes = new RouteCollection();
        $sync = ['/api/flat/lock', '/api/flat/unlock', '/api/flat/status', '/api/pages/{id}/draft', '/api/repurpose/{id}/draft', '/api/collaboration-poc/{room}/sync'];
        foreach ($sync as $path) {
            $routes->add($path, new Route($path, methods: ['/api/flat/status' === $path ? 'GET' : 'POST']));
        }

        $controller = new class implements ApiControllerInterface {
            public static function describe(): array
            {
                return [
                    'paths' => ['/api/site' => ['get' => ['summary' => 'Site details']]],
                    'components' => [
                        'schemas' => ['Site' => ['type' => 'object']],
                        'securitySchemes' => ['siteKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key']],
                    ],
                ];
            }
        };
        $extension = new class implements ApiControllerInterface {
            public static function describe(): array
            {
                return ['paths' => [
                    '/api/site' => ['post' => ['summary' => 'Add site']],
                    '/api/flat/status' => ['get' => ['summary' => 'Custom status']],
                ]];
            }
        };
        $defaults = $this->describe($routes)['paths'];
        self::assertIsArray($defaults);
        self::assertArrayHasKey('/api/flat/status', $defaults);
        $spec = $this->describe($routes, $controller, $extension);
        self::assertIsArray($spec['info']);
        self::assertSame('Pushword API', $spec['info']['title']);
        self::assertSame('1.0.0', $spec['info']['version']);
        self::assertSame([['bearerAuth' => []]], $spec['security']);
        self::assertSame([
            'securitySchemes' => [
                'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'opaque'],
                'siteKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key'],
            ],
            'schemas' => ['Site' => ['type' => 'object']],
        ], $spec['components']);
        $paths = $spec['paths'];
        self::assertIsArray($paths);
        self::assertSame(['get' => ['summary' => 'Site details'], 'post' => ['summary' => 'Add site']], $paths['/api/site']);
        self::assertSame(['get' => ['summary' => 'Custom status']], $paths['/api/flat/status']);
        foreach ($sync as $path) {
            self::assertArrayHasKey($path, $paths);
            self::assertIsArray($paths[$path]);
            $operation = $paths[$path]['/api/flat/status' === $path ? 'get' : 'post'];
            self::assertIsArray($operation);
            self::assertArrayNotHasKey('x-pushword-admin-route', $operation);
            self::assertNotEmpty($operation['summary']);
        }
    }

    public function testCompactViewIsAdvertisedOnlyForListReads(): void
    {
        $routes = new RouteCollection();
        foreach (['page', 'media', 'user'] as $name) {
            $routes->add($name, new Route('/api/admin/'.$name, [AdminRoutes::ORIGINAL => 'admin_'.$name.'_index'], methods: ['GET', 'POST']));
        }

        $paths = $this->describe($routes)['paths'];
        self::assertIsArray($paths);
        self::assertSame(['/api/admin/media', '/api/admin/page', '/api/admin/user'], array_keys($paths));
        foreach ($paths as $path => $operations) {
            self::assertIsArray($operations);
            self::assertIsArray($operations['post']);
            self::assertSame([], $operations['post']['parameters']);
            self::assertIsArray($operations['get']);
            $parameters = $operations['get']['parameters'];
            if ('/api/admin/user' === $path) {
                self::assertSame([], $parameters);

                continue;
            }

            self::assertIsArray($parameters);
            self::assertCount(1, $parameters);
            self::assertIsArray($parameters[0]);
            self::assertSame('apiView', $parameters[0]['name']);
            self::assertSame('query', $parameters[0]['in']);
            self::assertSame(['type' => 'string', 'enum' => ['items']], $parameters[0]['schema']);
            self::assertNotEmpty($parameters[0]['description']);
        }
    }

    public function testProductionDocsReuseEncodedRoutesUntilSystemCacheIsCleared(): void
    {
        $routes = new RouteCollection();
        $routes->add('index', new Route('/api/admin/page', [AdminRoutes::ORIGINAL => 'admin_page_index']));
        $builder = $this->builder($routes);
        $cache = new ArrayAdapter();
        $docs = new DocsApiController($builder, $cache, false);
        $response = $docs->index();
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame(60, $response->getMaxAge());
        $first = $response->getContent();
        self::assertIsString($first);
        self::assertSame(new JsonResponse($builder->build())->getContent(), $first);
        $routes->remove('index');
        self::assertSame($first, new DocsApiController($builder, $cache, false)->index()->getContent());
        $live = new DocsApiController($builder, $cache, true)->index()->getContent();
        self::assertNotSame($first, $live);
        self::assertSame($first, $docs->index()->getContent());
        $cache->clear();
        self::assertSame($live, $docs->index()->getContent());
    }

    public function testDocumentationEndpointIsPublicAndDescribesItself(): void
    {
        self::assertSame(['paths' => ['/api/docs' => ['get' => [
            'summary' => 'Self-describing OpenAPI 3.1 document',
            'security' => [],
            'responses' => ['200' => ['description' => 'OpenAPI document', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]], DocsApiController::describe());
    }

    /** @return array<string, mixed> */
    private function describe(RouteCollection $routes, ApiControllerInterface ...$controllers): array
    {
        return $this->builder($routes, ...$controllers)->build();
    }

    private function builder(RouteCollection $routes, ApiControllerInterface ...$controllers): OpenApiBuilder
    {
        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);
        $templates = new TemplateResolver(new Environment(new ArrayLoader()), self::createStub(CacheInterface::class));
        $sites = new SiteRegistry([], $templates, new ParameterBag());

        return new OpenApiBuilder($controllers, new PagePropertySchemaRegistry($sites, []), $sites, $router, new ApiTokenSections($router));
    }
}
