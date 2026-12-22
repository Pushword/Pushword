<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Pushword\Admin\Controller\PageCrudController;
use Pushword\Api\Controller\ApiControllerInterface;
use Pushword\Api\Controller\DocsApiController;
use Pushword\Api\Controller\PageApiController;
use Pushword\Api\PushwordApiBundle;
use Pushword\Api\Routing\AdminRoutes;
use Pushword\Api\Security\ApiTokenSections;
use Pushword\Api\Service\OpenApiBuilder;
use Pushword\Core\PropertySchema\PagePropertySchemaRegistry;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Template\TemplateResolver;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapterEvent;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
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

        self::assertSame(['$ref' => '#/components/requestBodies/Action'], $operation['requestBody']);
        $body = ['schema' => ['type' => 'object', 'additionalProperties' => true]];
        self::assertIsArray($spec['components']);
        self::assertSame(['Action' => ['content' => ['application/json' => $body, 'multipart/form-data' => $body]]], $spec['components']['requestBodies']);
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
                    '/api/flat/lock' => ['post' => ['summary' => 'Custom lock']],
                ]];
            }
        };
        $defaults = $this->describe($routes)['paths'];
        self::assertIsArray($defaults);
        self::assertArrayHasKey('/api/flat/lock', $defaults);
        self::assertArrayHasKey('/api/flat/status', $defaults);
        $spec = $this->describe($routes, $extension, $controller);
        self::assertIsArray($spec['info']);
        self::assertSame('Pushword API', $spec['info']['title']);
        self::assertSame('1.0.0', $spec['info']['version']);
        self::assertSame([['bearerAuth' => []]], $spec['security']);
        self::assertIsArray($spec['components']);
        self::assertSame([
            'securitySchemes' => [
                'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'opaque'],
                'siteKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key'],
            ],
            'schemas' => ['Site' => ['type' => 'object']],
        ], $spec['components']);
        $paths = $spec['paths'];
        self::assertIsArray($paths);
        self::assertSame(['post' => ['summary' => 'Add site'], 'get' => ['summary' => 'Site details']], $paths['/api/site']);
        self::assertSame(['get' => ['summary' => 'Custom status']], $paths['/api/flat/status']);
        $custom = new RouteCollection();
        $custom->add('lock', new Route('/api/flat/lock', methods: ['POST']));
        $components = $this->describe($custom, $extension)['components'];
        self::assertIsArray($components);
        self::assertArrayNotHasKey('requestBodies', $components);
        foreach ($sync as $path) {
            self::assertArrayHasKey($path, $paths);
            self::assertIsArray($paths[$path]);
            $operation = $paths[$path]['/api/flat/status' === $path ? 'get' : 'post'];
            self::assertIsArray($operation);
            self::assertArrayNotHasKey('x-pushword-admin-route', $operation);
            self::assertNotEmpty($operation['summary']);
        }
    }

    public function testNativeSyncOperationsExposeTheirJsonContracts(): void
    {
        $routes = new RouteCollection();
        $requests = [
            '/api/flat/lock' => ['host', 'reason', 'ttl'],
            '/api/flat/unlock' => ['host'],
            '/api/pages/{id}/draft' => ['after', 'room', 'snapshot', 'content'],
            '/api/repurpose/{id}/draft' => ['after', 'room', 'snapshot', 'content'],
            '/api/collaboration-poc/{room}/sync' => ['after', 'update'],
        ];
        foreach (array_keys($requests) as $path) {
            $routes->add($path, new Route($path, methods: ['POST']));
        }

        $routes->add('status', new Route('/api/flat/status', methods: ['GET']));
        $docs = new DocsApiController($this->builder($routes), new ArrayAdapter(), false);
        $full = $this->requestDocs($docs, []);
        self::assertIsArray($full['paths']);
        foreach ($requests as $path => $properties) {
            $spec = $this->requestDocs($docs, ['operation' => 'POST '.$path]);
            self::assertSame([$path => $full['paths'][$path]], $spec['paths']);
            self::assertIsArray($full['paths'][$path]);
            $operation = $full['paths'][$path]['post'];
            self::assertIsArray($operation);
            $request = $operation['requestBody'];
            self::assertIsArray($request);
            $required = 'after' === $properties[0];
            self::assertArrayHasKey('required', $request);
            self::assertSame($required, $request['required']);
            self::assertIsArray($request['content']);
            self::assertSame(['application/json'], array_keys($request['content']));
            self::assertIsArray($request['content']['application/json']);
            $schema = $request['content']['application/json']['schema'];
            self::assertIsArray($schema);
            self::assertIsArray($schema['properties']);
            self::assertSame($properties, array_keys($schema['properties']));
            self::assertSame($required ? ['after'] : [], $schema['required'] ?? []);
            if ($required) {
                $cursor = $schema['properties']['after'];
                self::assertIsArray($cursor);
                self::assertSame('integer', $cursor['type']);
                self::assertSame(0, $cursor['minimum']);
            }

            if (str_ends_with($path, '/draft')) {
                self::assertIsArray($operation['parameters']);
                self::assertSame(['id', 'If-Match'], array_column($operation['parameters'], 'name'));
                self::assertIsArray($schema['properties']['snapshot']);
                self::assertSame('base64', $schema['properties']['snapshot']['contentEncoding']);
            }

            if ('/api/flat/lock' === $path || $required) {
                self::assertIsArray($operation['responses']);
                self::assertArrayHasKey(409, $operation['responses']);
            }
        }

        $status = $this->requestDocs($docs, ['operation' => 'status_GET']);
        self::assertIsArray($status['paths']);
        self::assertIsArray($status['paths']['/api/flat/status']);
        $operation = $status['paths']['/api/flat/status']['get'];
        self::assertIsArray($operation);
        self::assertArrayNotHasKey('requestBody', $operation);
        self::assertIsArray($operation['parameters']);
        self::assertSame(['host'], array_column($operation['parameters'], 'name'));
    }

    public function testCompactViewIsAdvertisedOnlyForListReads(): void
    {
        $routes = new RouteCollection();
        foreach (['page', 'media', 'user'] as $name) {
            $controller = 'Pushword\\Admin\\Controller\\'.ucfirst($name).'CrudController::index';
            $routes->add($name, new Route('/api/admin/'.$name, [AdminRoutes::ORIGINAL => 'admin_'.$name.'_index', '_controller' => $controller], methods: ['GET', 'POST']));
        }

        $routes->add('tool', new Route('/api/admin/tool', [AdminRoutes::ORIGINAL => 'admin_tool_index'], methods: ['GET', 'POST']));

        $paths = $this->describe($routes)['paths'];
        self::assertIsArray($paths);
        self::assertSame(['/api/admin/media', '/api/admin/page', '/api/admin/tool', '/api/admin/user'], array_keys($paths));
        foreach ($paths as $path => $operations) {
            self::assertIsArray($operations);
            self::assertIsArray($operations['post']);
            self::assertSame([], $operations['post']['parameters']);
            self::assertIsArray($operations['get']);
            $parameters = $operations['get']['parameters'];
            if ('/api/admin/tool' === $path) {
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
        $response = $docs->index(new Request());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame(60, $response->getMaxAge());
        $first = $response->getContent();
        self::assertIsString($first);
        self::assertSame($builder->build(), json_decode($first, true, flags: \JSON_THROW_ON_ERROR));
        self::assertStringContainsString('"/api/admin/page"', $first);
        $routes->remove('index');
        self::assertSame($first, new DocsApiController($builder, $cache, false)->index(new Request())->getContent());
        $live = new DocsApiController($builder, $cache, true)->index(new Request())->getContent();
        self::assertNotSame($first, $live);
        self::assertSame($first, $docs->index(new Request())->getContent());
        $cache->clear();
        self::assertSame($live, $docs->index(new Request())->getContent());
    }

    public function testCachedViewsServeEncodedJsonWithoutReadingTheFullDocument(): void
    {
        $routes = new RouteCollection();
        $routes->add('status', new Route('/api/flat/status', methods: ['GET']));
        $routes->add('home', new Route('/api/admin', [AdminRoutes::ORIGINAL => 'home']));
        $builder = $this->builder($routes);
        $pool = new ArrayAdapter();
        $cache = new TraceableAdapter($pool);
        $docs = new DocsApiController($builder, $cache, false);
        $reader = new DocsApiController($builder, $cache, false);
        $live = new DocsApiController($builder, $cache, true);
        $queries = [
            ['format' => 'agent'],
            ['format' => 'agent', 'section' => 'flat'],
            ['section' => 'flat'],
            ['section' => 'admin.full'],
            ['operation' => 'GET /api/admin'],
            ['operation' => 'POST /api/admin'],
            ['format' => 'agent', 'operation' => 'status_GET'],
        ];

        foreach ($queries as $query) {
            $request = new Request($query);
            $expected = $live->index($request)->getContent();
            self::assertIsString($expected);
            $response = $docs->index($request);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame($expected, $response->getContent());

            $cache->clearCalls();
            $hit = $reader->index(new Request($query + ['ignored' => 'extra']));
            self::assertSame($expected, $hit->getContent());
            self::assertTrue($hit->headers->hasCacheControlDirective('public'));
            self::assertSame(60, $hit->getMaxAge());
            $calls = $cache->getCalls();
            self::assertCount(1, $calls);
            self::assertInstanceOf(TraceableAdapterEvent::class, $calls[0]);
            self::assertSame(1, $calls[0]->hits);
            self::assertIsArray($calls[0]->result);
            $key = array_key_first($calls[0]->result);
            self::assertIsString($key);
            self::assertSame($expected, $pool->getItem($key)->get());
        }

        $cache->clearCalls();
        $routes->remove('status');
        $this->requestDocs($live, ['section' => 'flat'], 404);
        self::assertSame([], $cache->getCalls());
        $this->requestDocs($docs, ['section' => 'flat']);
        $cache->clear('pushword.api.openapi.');
        self::assertSame(['pushword.api.openapi'], array_keys($pool->getValues()));
        $this->requestDocs($docs, ['section' => 'flat']);
        $cache->clear('pushword.api.openapi');
        $this->requestDocs($docs, ['section' => 'flat'], 404);
    }

    public function testInvalidFiltersDoNotPopulateTheSystemCache(): void
    {
        $routes = new RouteCollection();
        $routes->add('status', new Route('/api/flat/status', methods: ['GET']));
        $cache = new ArrayAdapter(maxItems: 20);
        $docs = new DocsApiController($this->builder($routes), $cache, false);
        $this->requestDocs($docs, ['format' => 'html'], 400);
        self::assertSame([], $cache->getValues());

        $this->requestDocs($docs, ['operation' => 'status_GET']);
        $stored = array_keys($cache->getValues());
        $this->requestDocs($docs, ['operation' => 'status_GET', 'section' => 'wrong'], 404);
        $this->requestDocs($docs, ['operation' => ''], 404);
        $this->requestDocs($docs, ['format' => 'agent', 'section' => 'missing'], 404);
        $this->requestDocs($docs, ['operation' => 'GET /api/unknown'], 404);
        self::assertEqualsCanonicalizing($stored, array_keys($cache->getValues()));
    }

    public function testDiscoveryUsesTheSameCachedRoutesAsTheFullSpec(): void
    {
        $routes = new RouteCollection();
        $routes->add('index', new Route('/api/admin/page', [AdminRoutes::ORIGINAL => 'admin_page_index', '_controller' => PageCrudController::class.'::index']));
        $routes->add('home', new Route('/api/admin', [AdminRoutes::ORIGINAL => 'home'], methods: ['GET']));
        $routes->add('other', new Route('/api/admin/other', [AdminRoutes::ORIGINAL => 'other', '_controller' => 'App\\Controller\\Other::view'], methods: ['GET']));
        $routes->add('sync', new Route('/api/pages/{id}/draft', methods: ['POST']));
        $docs = new DocsApiController($this->builder($routes), new ArrayAdapter(), false);
        $full = $this->requestDocs($docs, []);
        $routes->remove('index');

        $index = $this->requestDocs($docs, ['format' => 'agent']);
        self::assertSame(['admin.App.Controller' => 1, 'admin.full' => 1, 'admin.pages' => 2, 'pages' => 1], $index['sections'] ?? null);
        self::assertIsString($index['usage']);
        self::assertStringContainsString('section', $index['usage']);
        self::assertArrayNotHasKey('paths', $index);
        self::assertArrayNotHasKey('components', $index);
        $list = $this->requestDocs($docs, ['format' => 'agent', 'section' => 'admin.pages']);
        self::assertSame(['/api/admin/page' => 'GET POST'], $list['paths']);
        self::assertIsString($list['usage']);
        self::assertStringContainsString('operation', $list['usage']);
        self::assertArrayNotHasKey('components', $list);

        self::assertIsArray($full['paths']);
        self::assertIsArray($full['paths']['/api/admin/page']);
        $item = $full['paths']['/api/admin/page'];
        $section = $this->requestDocs($docs, ['section' => 'admin.pages']);
        self::assertSame(['/api/admin/page' => $item], $section['paths']);
        $read = $this->requestDocs($docs, ['operation' => 'index_GET']);
        self::assertSame(['/api/admin/page' => ['get' => $item['get']]], $read['paths']);
        self::assertIsArray($read['components']);
        self::assertArrayNotHasKey('requestBodies', $read['components']);
        self::assertArrayNotHasKey('schemas', $read['components']);
        self::assertArrayNotHasKey('x-pushword-page-properties', $read);
        $write = $this->requestDocs($docs, ['operation' => 'POST /api/admin/page']);
        self::assertSame(['/api/admin/page' => ['post' => $item['post']]], $write['paths']);
        self::assertIsArray($full['components']);
        self::assertIsArray($write['components']);
        self::assertSame($full['components']['requestBodies'], $write['components']['requestBodies']);
        self::assertSame($full, $this->requestDocs($docs, ['format' => 'openapi']));
    }

    public function testPagePatchKeepsOnlyReferencedSchemasAndPathParameters(): void
    {
        $controller = new class implements ApiControllerInterface {
            public static function describe(): array
            {
                return PageApiController::describe();
            }
        };
        $docs = new DocsApiController($this->builder(new RouteCollection(), $controller), new ArrayAdapter(), true);
        $path = '/api/page/{host}/{slug}';
        $list = $this->requestDocs($docs, ['format' => 'agent', 'section' => 'pages']);
        self::assertIsArray($list['paths']);
        self::assertSame('GET PUT PATCH DELETE', $list['paths'][$path]);
        $spec = $this->requestDocs($docs, ['section' => 'pages', 'operation' => 'PATCH '.$path]);
        $full = $this->requestDocs($docs, []);
        self::assertIsArray($full['paths']);
        self::assertIsArray($full['paths'][$path]);
        self::assertSame([$path => array_intersect_key($full['paths'][$path], ['parameters' => true, 'patch' => true])], $spec['paths']);
        self::assertIsArray($full['components']);
        self::assertIsArray($full['components']['schemas']);
        self::assertIsArray($spec['components']);
        self::assertSame(array_intersect_key($full['components']['schemas'], ['PagePatch' => true, 'PageEdit' => true]), $spec['components']['schemas']);
        self::assertSame($full['security'], $spec['security']);
        self::assertSame($full['components']['securitySchemes'], $spec['components']['securitySchemes']);
        self::assertSame(['cms.test' => ['priority' => ['type' => 'int']]], $spec['x-pushword-page-properties']);
    }

    public function testCustomReadDoesNotHideTheGeneratedWriteInAnotherSection(): void
    {
        $routes = new RouteCollection();
        $routes->add('page', new Route('/api/admin/page', [AdminRoutes::ORIGINAL => 'admin_page_index', '_controller' => PageCrudController::class.'::index']));
        $controller = new class implements ApiControllerInterface {
            public static function describe(): array
            {
                return ['paths' => ['/api/admin/page' => ['get' => [
                    'x-pushword-admin-route' => 'custom_list',
                    'x-pushword-section' => 'App.Controller',
                    'summary' => 'Custom list',
                ]]]];
            }
        };
        $docs = new DocsApiController($this->builder($routes, $controller), new ArrayAdapter(), true);
        $read = $this->requestDocs($docs, ['format' => 'agent', 'section' => 'admin.App.Controller']);
        $write = $this->requestDocs($docs, ['format' => 'agent', 'section' => 'admin.pages']);
        self::assertSame(['/api/admin/page' => 'GET'], $read['paths']);
        self::assertSame(['/api/admin/page' => 'POST'], $write['paths']);
    }

    public function testSectionKeepsRecursiveSchemasAndOperationSecurityFromAnExtension(): void
    {
        $controller = new class implements ApiControllerInterface {
            public static function describe(): array
            {
                $node = ['$ref' => '#/components/schemas/Node'];

                return [
                    'paths' => [
                        '/api/tree' => ['get' => [
                            'x-example' => '#/components/schemas/Other',
                            'security' => [['treeKey' => []]],
                            'responses' => ['200' => ['description' => 'Root', 'content' => ['application/json' => ['schema' => $node]]]],
                        ]],
                        '/api/trees' => ['get' => ['summary' => 'All trees']],
                    ],
                    'components' => [
                        'schemas' => [
                            'Other' => ['type' => 'string'],
                            'Node' => ['type' => 'object', 'properties' => ['parent' => $node]],
                        ],
                        'securitySchemes' => [
                            'treeKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Tree'],
                            'otherKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Other'],
                        ],
                    ],
                ];
            }
        };
        $docs = new DocsApiController($this->builder(new RouteCollection(), $controller), new ArrayAdapter(), true);
        $full = $this->requestDocs($docs, []);
        self::assertIsArray($full['components']);
        self::assertIsArray($full['components']['schemas']);
        self::assertIsArray($full['components']['securitySchemes']);
        self::assertSame(['Node', 'Other'], array_keys($full['components']['schemas']));
        self::assertSame(['bearerAuth', 'otherKey', 'treeKey'], array_keys($full['components']['securitySchemes']));
        $spec = $this->requestDocs($docs, ['section' => 'tree']);
        self::assertIsArray($spec['paths']);
        self::assertSame(['/api/tree'], array_keys($spec['paths']));
        self::assertIsArray($spec['components']);
        self::assertIsArray($spec['components']['schemas']);
        self::assertSame(['Node'], array_keys($spec['components']['schemas']));
        self::assertIsArray($spec['components']['securitySchemes']);
        self::assertSame(['bearerAuth', 'treeKey'], array_keys($spec['components']['securitySchemes']));
    }

    public function testFilteredOpenApiPreservesJsonObjectsAndArrays(): void
    {
        $controller = new class implements ApiControllerInterface {
            public static function describe(): array
            {
                return ['paths' => ['/api/example' => ['get' => [
                    'responses' => ['200' => [
                        'description' => 'An unconstrained response',
                        'content' => ['application/json' => [
                            'schema' => (object) [],
                            'example' => ['map' => (object) ['zero'], 'list' => []],
                        ]],
                    ]],
                ]]]];
            }
        };
        $docs = new DocsApiController($this->builder(new RouteCollection(), $controller), new ArrayAdapter(), false);
        $content = $docs->index(new Request(['operation' => 'GET /api/example']))->getContent();

        self::assertIsString($content);
        self::assertStringContainsString('"schema":{}', $content);
        self::assertStringContainsString('"example":{"map":{"0":"zero"},"list":[]}', $content);
    }

    public function testDiscoveryErrorsNeverReturnTheFullSpec(): void
    {
        $routes = new RouteCollection();
        $routes->add('index', new Route('/api/admin', [AdminRoutes::ORIGINAL => 'home']));
        $docs = new DocsApiController($this->builder($routes), new ArrayAdapter(), true);
        self::assertSame(['error' => 'Invalid format'], $this->requestDocs($docs, ['format' => 'html'], 400));
        foreach ([['section' => 'missing'], ['operation' => 'GET /api/missing'], ['operation' => ''], ['section' => 'pages', 'operation' => 'index_GET'], ['format' => 'agent', 'section' => 'missing']] as $query) {
            self::assertSame(['error' => 'No matching operation'], $this->requestDocs($docs, $query, 404));
        }
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<mixed>
     */
    private function requestDocs(DocsApiController $docs, array $query, int $status = 200): array
    {
        $response = $docs->index(new Request($query));
        self::assertSame($status, $response->getStatusCode());
        $content = $response->getContent();
        self::assertIsString($content);
        $document = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }

    public function testDocumentationEndpointIsPublicAndDescribesItself(): void
    {
        $paths = DocsApiController::describe()['paths'];
        self::assertIsArray($paths);
        self::assertIsArray($paths['/api/docs']);
        $get = $paths['/api/docs']['get'];
        self::assertIsArray($get);
        self::assertSame('Self-describing OpenAPI 3.1 document', $get['summary']);
        self::assertSame([], $get['security']);
        self::assertIsArray($get['parameters']);
        self::assertSame(['format', 'section', 'operation'], array_column($get['parameters'], 'name'));
        self::assertSame(['query', 'query', 'query'], array_column($get['parameters'], 'in'));
        self::assertSame([['type' => 'string', 'enum' => ['openapi', 'agent']], ['type' => 'string'], ['type' => 'string']], array_column($get['parameters'], 'schema'));
        self::assertSame(['pages', 'PATCH /api/page/{host}/{slug}'], array_column($get['parameters'], 'example'));
        self::assertSame([
            200 => ['description' => 'OpenAPI document or compact index', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            400 => ['description' => 'Invalid format'],
            404 => ['description' => 'No matching operation'],
        ], $get['responses']);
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
        $sites = new SiteRegistry([
            'cms.test' => ['locale' => 'en', 'page_properties' => ['priority' => ['type' => 'int']]],
        ], $templates, new ParameterBag());

        return new OpenApiBuilder($controllers, new PagePropertySchemaRegistry($sites, []), $sites, $router, new ApiTokenSections($router));
    }
}
