<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\Controller;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

#[Group('integration')]
final class DocsApiControllerTest extends WebTestCase
{
    public function testPublicDiscoverySeparatesPageContractsFromAdminActions(): void
    {
        $client = self::createClient();
        $index = $this->getDocs($client, ['format' => 'agent', 'section' => 'pages']);
        self::assertIsArray($index['paths']);
        self::assertSame('GET PUT PATCH DELETE', $index['paths']['/api/page/{host}/{slug}']);
        self::assertSame('POST', $index['paths']['/api/pages/{id}/draft']);
        self::assertArrayNotHasKey('/api/admin/page', $index['paths']);
        self::assertArrayNotHasKey('/api/page-scan', $index['paths']);

        $spec = $this->getDocs($client, ['section' => 'pages']);
        self::assertSame('3.1.0', $spec['openapi']);
        self::assertIsArray($spec['paths']);
        self::assertSame(array_keys($index['paths']), array_keys($spec['paths']));
        self::assertIsArray($spec['x-pushword-page-properties']);
        self::assertArrayHasKey('localhost.dev', $spec['x-pushword-page-properties']);
        self::assertIsArray($spec['components']);
        self::assertIsArray($spec['components']['securitySchemes']);
        self::assertSame(['bearerAuth'], array_keys($spec['components']['securitySchemes']));

        $snapshot = $this->getDocs($client, ['operation' => 'GET /api/content/snapshot.tar.gz']);
        self::assertIsArray($snapshot['components']);
        self::assertIsArray($snapshot['components']['securitySchemes']);
        self::assertSame(['bearerAuth', 'snapshotKey'], array_keys($snapshot['components']['securitySchemes']));
    }

    public function testEveryInstalledAdminActionHasTheSameRouteAndAnApiContract(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/docs');
        self::assertResponseIsSuccessful();
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $spec = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        $paths = $spec['paths'];
        self::assertIsArray($paths);
        $router = self::getContainer()->get(RouterInterface::class);
        $routes = $router->getRouteCollection();
        self::assertNotNull($routes->get('admin_page_index'));
        foreach ($routes->all() as $name => $route) {
            $path = $route->getPath();
            $admin = '/admin' === $path || str_starts_with($path, '/admin/');
            if ($admin) {
                $api = $routes->get('pushword_api_admin_'.$name);
                self::assertNotNull($api, $name);
                $path = '/api'.$path;
                self::assertSame($path, $api->getPath());
                self::assertSame($route->getMethods(), $api->getMethods());
                self::assertSame($route->getRequirements(), $api->getRequirements());
                self::assertSame($route->getDefaults() + ['_pushword_admin_route' => $name], $api->getDefaults());
            } elseif (! str_starts_with($path, '/api/') || str_starts_with($path, '/api/admin')) {
                continue;
            }

            $operations = $paths[$path] ?? null;
            self::assertIsArray($operations, $path);
            foreach ($route->getMethods() ?: ['GET', 'POST'] as $method) {
                $operation = $operations[strtolower($method)] ?? null;
                self::assertIsArray($operation, $method.' '.$path);
                if ($admin) {
                    self::assertSame($name, $operation['x-pushword-admin-route']);
                }
            }
        }
    }

    public function testDocsIsPublicAndListsKnownRoutes(): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, '/api/docs');

        self::assertResponseIsSuccessful();
        $body = $client->getResponse()->getContent();
        self::assertIsString($body);

        $doc = json_decode($body, true);
        self::assertIsArray($doc);
        self::assertSame('3.1.0', $doc['openapi'] ?? null);
        self::assertArrayHasKey('paths', $doc);
        self::assertIsArray($doc['paths']);
        $paths = array_keys($doc['paths']);
        foreach ([
            '/api/page/{host}/{slug}',
            '/api/page/preview',
            '/api/page/search',
            '/api/media',
            '/api/media/{filename}',
            '/api/media/{filename}/replace',
            '/api/redirection',
            '/api/snippet',
            '/api/newsletter/block/{id}/draft',
            '/api/conversation',
            '/api/notification',
            '/api/static/{host}',
            '/api/static/{host}/{slug}',
        ] as $expected) {
            self::assertContains($expected, $paths, 'Missing path: '.$expected);
        }

        self::assertArrayHasKey('components', $doc);
        self::assertIsArray($doc['components']);
        self::assertArrayHasKey('schemas', $doc['components']);
        self::assertIsArray($doc['components']['schemas']);
        self::assertArrayHasKey('Page', $doc['components']['schemas']);
        self::assertArrayHasKey('Media', $doc['components']['schemas']);

        $campaigns = $doc['paths']['/api/newsletter/campaign'] ?? null;
        self::assertIsArray($campaigns);
        $list = $campaigns['get'] ?? null;
        self::assertIsArray($list);
        $filters = $list['parameters'] ?? null;
        self::assertIsArray($filters);
        $status = array_column($filters, 'schema', 'name')['status'] ?? null;
        self::assertSame(['type' => 'string', 'enum' => ['draft', 'scheduled', 'sending', 'paused', 'sent']], $status);

        $delivery = $doc['paths']['/api/newsletter/campaign/{id}/delivery/{operation}'] ?? null;
        self::assertIsArray($delivery);
        $parameters = $delivery['parameters'] ?? null;
        self::assertIsArray($parameters);
        $operation = array_column($parameters, 'schema', 'name')['operation'] ?? null;
        self::assertSame(['type' => 'string', 'enum' => ['pause', 'resume']], $operation);

        $writes = [
            '/api/newsletter/campaign/{id}' => ['patch', 'delete'],
            '/api/newsletter/campaign/{id}/delivery/{operation}' => ['post'],
            '/api/page/{host}/{slug}' => ['delete'],
            '/api/redirection/{host}/{slug}' => ['put', 'delete'],
            '/api/snippet/{host}/{slug}' => ['put', 'delete'],
            '/api/conversation/{id}' => ['patch', 'delete'],
            '/api/review/{id}' => ['patch', 'delete'],
        ];
        foreach ($writes as $path => $methods) {
            $resource = $doc['paths'][$path] ?? null;
            self::assertIsArray($resource);
            foreach ($methods as $method) {
                $operation = $resource[$method] ?? null;
                self::assertIsArray($operation);
                self::assertSame(
                    [['name' => 'If-Match', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']]],
                    $operation['parameters'] ?? null,
                );
                $responses = $operation['responses'] ?? null;
                self::assertIsArray($responses);
                foreach ([409, 428] as $status) {
                    $response = $responses[$status] ?? null;
                    self::assertIsArray($response);
                    self::assertIsString($response['description'] ?? null);
                }
            }
        }

        $campaign = $doc['paths']['/api/newsletter/campaign/{id}'] ?? null;
        self::assertIsArray($campaign);
        $campaignRead = $campaign['get'] ?? null;
        self::assertIsArray($campaignRead);
        $readResponses = $campaignRead['responses'] ?? null;
        self::assertIsArray($readResponses);
        $readResponse = $readResponses[200] ?? null;
        self::assertIsArray($readResponse);
        $headers = $readResponse['headers'] ?? null;
        self::assertIsArray($headers);
        $etag = $headers['ETag'] ?? null;
        self::assertIsArray($etag);
        self::assertSame(['type' => 'string'], $etag['schema'] ?? null);

        $securitySchemes = $doc['components']['securitySchemes'] ?? null;
        self::assertIsArray($securitySchemes);
        self::assertSame(
            [
                'type' => 'apiKey',
                'in' => 'header',
                'name' => 'X-Pushword-Snapshot-Key',
            ],
            $securitySchemes['snapshotKey'] ?? null,
        );

        $snapshotPath = $doc['paths']['/api/content/snapshot.tar.gz'] ?? null;
        self::assertIsArray($snapshotPath);
        $snapshotGet = $snapshotPath['get'] ?? null;
        self::assertIsArray($snapshotGet);
        self::assertSame(
            [['bearerAuth' => []], ['snapshotKey' => []]],
            $snapshotGet['security'] ?? null,
        );

        // Declared page properties are exposed per host so an agent knows the
        // valid frontmatter keys before writing a page.
        self::assertArrayHasKey('x-pushword-page-properties', $doc);
        self::assertIsArray($doc['x-pushword-page-properties']);
        $devApp = $doc['x-pushword-page-properties']['localhost.dev'] ?? null;
        self::assertIsArray($devApp);
        $priority = $devApp['priority'] ?? null;
        self::assertIsArray($priority);
        self::assertSame('int', $priority['type'] ?? null);
        self::assertArrayHasKey('subtitle', $devApp, 'root-declared properties fall through to the app');
        self::assertArrayHasKey('toc', $devApp, 'bundle-declared properties are exposed');
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<mixed>
     */
    private function getDocs(KernelBrowser $client, array $query): array
    {
        $client->request('GET', '/api/docs', $query);
        self::assertResponseIsSuccessful();
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $document = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }
}
