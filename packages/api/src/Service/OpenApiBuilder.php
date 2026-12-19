<?php

declare(strict_types=1);

namespace Pushword\Api\Service;

use Pushword\Api\Controller\ApiControllerInterface;
use Pushword\Api\EventListener\AdminListListener;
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
            $summary = match ($path) {
                '/api/flat/lock' => 'Acquire a sync lock with host, reason and ttl',
                '/api/flat/unlock' => 'Release the sync lock for host',
                '/api/flat/status' => 'Read the sync lock for the host query parameter',
                '/api/pages/{id}/draft', '/api/repurpose/{id}/draft', '/api/collaboration-poc/{room}/sync' => 'Synchronize a collaborative draft',
                default => \is_string($original) ? str_replace('_', ' ', $original) : null,
            };
            if (null === $summary) {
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

                $operation = [
                    'summary' => $summary,
                    'operationId' => $name.'_'.$method,
                    'parameters' => $parameters,
                    'responses' => [
                        '200' => ['description' => 'Action result, form, redirect target or download'],
                        '401' => ['description' => 'Missing or invalid bearer token'],
                        '403' => ['description' => 'Insufficient scope, role or invalid CSRF token'],
                        '422' => ['description' => 'Validation errors'],
                    ],
                ];
                if (\is_string($original)) {
                    $operation['tags'] = ['Admin'];
                    $operation['x-pushword-admin-route'] = $original;
                    $operation['x-pushword-section'] = $this->sections->forRoute($original, $route->getDefault('_controller'));
                    if ('GET' === $method && \in_array($original, AdminListListener::ROUTES, true)) {
                        $operation['parameters'][] = [
                            'name' => 'apiView', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['items']],
                            'description' => 'Return items, page, per_page and total without rendering forms or issuing action tokens.',
                        ];
                    }
                }

                if (\in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
                    $components['requestBodies']['Action'] ??= ['content' => ['application/json' => $body, 'multipart/form-data' => $body]];
                    $operation['requestBody'] = ['$ref' => '#/components/requestBodies/Action'];
                }

                $paths[$path][$key] = $operation;
            }
        }
    }
}
