<?php

declare(strict_types=1);

namespace Pushword\Api\Service;

use EasyCorp\Bundle\EasyAdminBundle\Contracts\Controller\CrudControllerInterface;
use Pushword\Api\Controller\ApiControllerInterface;
use Pushword\Api\Routing\AdminRoutes;
use Pushword\Api\Security\ApiTokenSections;
use Pushword\Core\PropertySchema\PagePropertySchemaRegistry;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Component\Routing\RouterInterface;

/**
 * Assembles the /api/docs OpenAPI document from each controller's `describe()`
 * fragment. Controllers are discovered via the `pushword.api.controller` DI tag
 * (auto-applied because `AbstractApiController` implements
 * `ApiControllerInterface`).
 */
final readonly class OpenApiBuilder
{
    /**
     * @param iterable<ApiControllerInterface> $controllers
     */
    public function __construct(
        private iterable $controllers,
        private PagePropertySchemaRegistry $pageProperties,
        private SiteRegistry $apps,
        private RouterInterface $router,
        private ApiTokenSections $sections,
        private string $title = 'Pushword API',
        private string $version = '1.0.0',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        /** @var array<string, array<string, mixed>> $paths */
        $paths = [];
        /** @var array<string, array<string, mixed>> $schemas */
        $schemas = [];
        /** @var array<string, array<string, mixed>> $securitySchemes */
        $securitySchemes = [];

        foreach ($this->controllers as $controller) {
            $fragment = $controller::describe();

            if (isset($fragment['paths']) && \is_array($fragment['paths'])) {
                foreach ($fragment['paths'] as $path => $operations) {
                    if (! \is_string($path)) {
                        continue;
                    }

                    if (! \is_array($operations)) {
                        continue;
                    }

                    /** @var array<string, mixed> $existing */
                    $existing = $paths[$path] ?? [];
                    /** @var array<string, mixed> $operations */
                    $paths[$path] = array_merge($existing, $operations);
                }
            }

            $components = $fragment['components'] ?? null;
            if (! \is_array($components)) {
                continue;
            }

            if (isset($components['schemas']) && \is_array($components['schemas'])) {
                foreach ($components['schemas'] as $name => $schema) {
                    if (! \is_string($name)) {
                        continue;
                    }

                    if (! \is_array($schema)) {
                        continue;
                    }

                    /** @var array<string, mixed> $schema */
                    $schemas[$name] = $schema;
                }
            }

            if (isset($components['securitySchemes']) && \is_array($components['securitySchemes'])) {
                foreach ($components['securitySchemes'] as $name => $securityScheme) {
                    if (\is_string($name) && \is_array($securityScheme)) {
                        $securitySchemes[$name] = $securityScheme;
                    }
                }
            }
        }

        ksort($schemas);
        ksort($securitySchemes);
        $components = [
            'securitySchemes' => [
                'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'opaque'],
                ...$securitySchemes,
            ],
            'schemas' => $schemas,
        ];
        $this->addActions($paths, $components);
        ksort($paths);

        // Vendor extension: the per-host declared page properties, in the
        // `page_properties` config shape, so an agent reading /api/docs knows
        // which frontmatter keys are valid before writing a page.
        $pagePropertiesPerHost = [];
        foreach ($this->apps->getHosts() as $host) {
            $described = $this->pageProperties->describe($host);
            if ([] !== $described) {
                $pagePropertiesPerHost[$host] = $described;
            }
        }

        return [
            'x-pushword-page-properties' => $pagePropertiesPerHost,
            'openapi' => '3.1.0',
            'info' => [
                'title' => $this->title,
                'version' => $this->version,
                'description' => 'Send Authorization: Bearer <token>. For /api/admin use a named token on every request and retain cookies. Read forms[].values and csrf on GET, then submit JSON or multipart data. Follow redirect in the JSON result. Native JSON and downloads retain their original format.',
            ],
            'security' => [['bearerAuth' => []]],
            'paths' => $paths,
            'components' => $components,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $paths
     * @param array<string, array<string, mixed>> $components
     */
    private function addActions(array &$paths, array &$components): void
    {
        $body = ['schema' => ['type' => 'object', 'additionalProperties' => true]];
        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $path = $route->getPath();
            $original = $route->getDefault(AdminRoutes::ORIGINAL);
            $sync = self::describeSyncRoute($path);
            if (null === $sync && ! \is_string($original)) {
                continue;
            }

            $parameters = [];
            foreach ($route->compile()->getPathVariables() as $variable) {
                $parameters[] = ['name' => $variable, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
            }

            foreach ($route->getMethods() ?: ['GET', 'POST'] as $method) {
                $key = strtolower($method);
                if (isset($paths[$path][$key])) {
                    continue;
                }

                $operation = $sync ?? [];
                $operation['operationId'] = $name.'_'.$method;
                $operation['parameters'] = [...$parameters, ...($sync['parameters'] ?? [])];
                if (null === $sync) {
                    $operation['summary'] = str_replace('_', ' ', $original);
                    $operation['responses'] = [
                        '200' => ['description' => 'Action result, form, redirect target or download'],
                        '401' => ['description' => 'Missing or invalid bearer token'],
                        '403' => ['description' => 'Insufficient scope, role or invalid CSRF token'],
                        '422' => ['description' => 'Validation errors'],
                    ];
                    $operation['tags'] = ['Admin'];
                    $operation['x-pushword-admin-route'] = $original;
                    $operation['x-pushword-section'] = $this->sections->forRoute($original, $route->getDefault('_controller'));
                    if ('GET' === $method && self::isCrudIndex($route->getDefault('_controller'))) {
                        $operation['parameters'][] = [
                            'name' => 'apiView', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['items']],
                            'description' => 'Return items, page, per_page and total without rendering forms or issuing action tokens.',
                        ];
                    }

                    if (\in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
                        $components['requestBodies']['Action'] ??= ['content' => ['application/json' => $body, 'multipart/form-data' => $body]];
                        $operation['requestBody'] = ['$ref' => '#/components/requestBodies/Action'];
                    }
                }

                $paths[$path][$key] = $operation;
            }
        }
    }

    private static function isCrudIndex(mixed $controller): bool
    {
        return \is_string($controller) && str_ends_with($controller, '::index')
            && is_a(substr($controller, 0, -\strlen('::index')), CrudControllerInterface::class, true);
    }

    /**
     * @return array{summary: string, responses: array<int, array{description: string}>, parameters?: list<array<string, mixed>>, requestBody?: array<string, mixed>}|null
     */
    private static function describeSyncRoute(string $path): ?array
    {
        $host = ['type' => 'string', 'description' => 'Omit for the global sync lock.'];
        $after = ['type' => 'integer', 'minimum' => 0, 'description' => 'Cursor from the last response. Start with 0.'];
        $auth = [
            401 => ['description' => 'Missing or invalid bearer token'],
            403 => ['description' => 'Insufficient scope or role'],
        ];

        return match ($path) {
            '/api/flat/lock' => [
                'summary' => 'Acquire a sync lock',
                'requestBody' => self::jsonRequestBody([
                    'host' => $host,
                    'reason' => ['type' => 'string', 'default' => 'Webhook lock'],
                    'ttl' => ['type' => 'integer', 'description' => 'Lock lifetime in seconds.'],
                ]),
                'responses' => [200 => ['description' => 'Lock acquired']] + $auth + [
                    409 => ['description' => 'Lock already held'],
                ],
            ],
            '/api/flat/unlock' => [
                'summary' => 'Release a webhook sync lock',
                'requestBody' => self::jsonRequestBody(['host' => $host]),
                'responses' => [200 => ['description' => 'Lock released'], 403 => ['description' => 'Insufficient scope or role, or the lock is not a webhook lock']] + $auth,
            ],
            '/api/flat/status' => [
                'summary' => 'Read the sync lock status',
                'parameters' => [['name' => 'host', 'in' => 'query', 'schema' => $host]],
                'responses' => [200 => ['description' => 'Lock status and remaining lifetime']] + $auth,
            ],
            '/api/pages/{id}/draft', '/api/repurpose/{id}/draft' => [
                'summary' => 'Synchronize a collaborative draft',
                'parameters' => [[
                    'name' => 'If-Match', 'in' => 'header', 'schema' => ['type' => 'string'],
                    'description' => 'An earlier revision to join from. Send when joining without a room.',
                ]],
                'requestBody' => self::jsonRequestBody([
                    'after' => $after,
                    'room' => ['type' => 'string', 'description' => 'Room from the last response. Omit to join.'],
                    'snapshot' => ['type' => 'string', 'contentEncoding' => 'base64', 'description' => 'Full Yjs snapshot. Send with room and content to save.'],
                    'content' => ['type' => 'string', 'description' => 'Markdown or carousel JSON text from the snapshot.'],
                ], ['after']),
                'responses' => [
                    200 => ['description' => 'Draft state and synchronization cursor'],
                    400 => ['description' => 'Invalid draft update'],
                ] + $auth + [
                    404 => ['description' => 'Page or carousel not found'],
                    409 => ['description' => 'The room or revision is no longer usable'],
                    413 => ['description' => 'Draft update exceeds 4 MiB'],
                    422 => ['description' => 'Invalid Yjs state or carousel specification'],
                    503 => ['description' => 'Draft synchronization temporarily unavailable'],
                ],
            ],
            '/api/collaboration-poc/{room}/sync' => [
                'summary' => 'Exchange updates in a collaboration demo room',
                'requestBody' => self::jsonRequestBody([
                    'after' => $after,
                    'update' => ['type' => 'string', 'contentEncoding' => 'base64', 'description' => 'Optional Yjs update to append.'],
                ], ['after']),
                'responses' => [
                    200 => ['description' => 'Cursor and updates since the supplied cursor'],
                    400 => ['description' => 'Invalid cursor or update'],
                ] + $auth + [
                    409 => ['description' => 'The demo room was cleared'],
                    413 => ['description' => 'Update exceeds 256 KiB'],
                    503 => ['description' => 'Update storage temporarily unavailable'],
                ],
            ],
            default => null,
        };
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     * @param list<string>                        $required
     *
     * @return array<string, mixed>
     */
    private static function jsonRequestBody(array $properties, array $required = []): array
    {
        $schema = ['type' => 'object', 'properties' => $properties];
        if ([] !== $required) {
            $schema['required'] = $required;
        }

        return ['required' => [] !== $required, 'content' => ['application/json' => ['schema' => $schema]]];
    }
}
