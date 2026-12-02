<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\Controller;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class DocsApiControllerTest extends WebTestCase
{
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
}
