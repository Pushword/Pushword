<?php

declare(strict_types=1);

namespace Pushword\Version\Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Collaboration\LivePresence;
use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Core\Security\ApiTokenStore;
use Pushword\Version\Entity\VersionLog;
use Pushword\Version\Versionner;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class PageVersionApiControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    private Versionner $versionner;

    private string $token;

    private string $email;

    private int $id;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->versionner = self::getContainer()->get(Versionner::class);
        $this->token = bin2hex(random_bytes(32));
        $this->email = 'version-api-'.bin2hex(random_bytes(4)).'@example.com';

        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $user = new $userClass();
        $user->email = $this->email;
        $user->setPassword('hashed-password');
        $user->apiToken = $this->token;
        $user->setRoles(['ROLE_EDITOR']);

        $page = new Page();
        $page->host = 'localhost.dev';
        $page->slug = 'version-api-'.bin2hex(random_bytes(4));
        $page->mainContent = 'seed';

        $em = $this->entities();
        $em->persist($user);
        $em->persist($page);
        $em->flush();
        $this->id = (int) $page->id;
        $this->versionner->reset('page', $this->id);
        $this->connection()->executeStatement('DELETE FROM version_log WHERE type = ? AND entity_id = ?', ['page', $this->id]);
        foreach (['A', 'B'] as $content) {
            $page->mainContent = $content;
            $page->editMessage = 'message of '.$content;
            $em->flush();
        }
    }

    protected function tearDown(): void
    {
        $this->versionner->reset('page', $this->id);
        $this->connection()->executeStatement('DELETE FROM version_log WHERE type = ? AND entity_id = ?', ['page', $this->id]);
        $this->connection()->executeStatement('DELETE FROM page WHERE id = ?', [$this->id]);
        $user = $this->entities()->getRepository(User::class)->findOneBy(['email' => $this->email]);
        if (null !== $user) {
            $this->entities()->remove($user);
            $this->entities()->flush();
        }
        parent::tearDown();
    }

    public function testAVersionIsRestoredAndTheHistorySaysSo(): void
    {
        $list = $this->get();
        self::assertSame(2, $list['total']);
        self::assertSame(['message of B', 'message of A'], array_column($list['items'], 'editMessage'));
        self::assertSame([true, false], array_column($list['items'], 'current'));
        self::assertSame([VersionLog::ACTION_UPDATED, VersionLog::ACTION_UPDATED], array_column($list['items'], 'action'));
        self::assertSame([null, null], array_column($list['items'], 'restoredFrom'));
        $source = $list['items'][1];
        self::assertIsString($source['version']);
        self::assertIsString($source['savedAt']);
        self::assertEqualsWithDelta(time(), strtotime($source['savedAt']), 60);

        $answer = $this->restore($source['version'], $this->revision());
        self::assertResponseIsSuccessful();
        self::assertSame('A', $this->content());
        self::assertSame($answer['revision'], $this->client->getResponse()->headers->get('ETag'));
        self::assertIsString($answer['updatedAt']);
        self::assertEqualsWithDelta(time(), strtotime($answer['updatedAt']), 60);

        $list = $this->get();
        self::assertSame($answer['revision'], $this->revision());
        self::assertSame(3, $list['total']);
        self::assertSame([
            'version' => $answer['version'],
            'editor' => $this->email.' (Global API)',
            'action' => VersionLog::ACTION_RESTORED,
            'editMessage' => '',
            'current' => true,
            'restoredFrom' => ['version' => $source['version'], 'savedAt' => $source['savedAt']],
        ], array_diff_key($list['items'][0], ['savedAt' => true]));

        $page = $this->get('?per_page=1&page=3');
        self::assertSame([$source], $page['items']);
    }

    public function testAPageWithoutHistoryListsNothing(): void
    {
        $this->versionner->reset('page', $this->id);

        $list = $this->get();

        self::assertSame([[], 0], [$list['items'], $list['total']]);
        self::assertNotSame('', $this->revision());
    }

    public function testARestorationLoggedByAnOlderReleaseDoesNotRelabelItsSource(): void
    {
        $source = $this->get()['items'][1]['version'];
        self::assertIsString($source);
        $page = $this->entities()->find(Page::class, $this->id);
        self::assertInstanceOf(Page::class, $page);
        $this->versionner->logActivity('page', $page, $source, VersionLog::ACTION_RESTORED, 'admin@example.tld');

        self::assertSame(VersionLog::ACTION_UPDATED, $this->get()['items'][1]['action']);
    }

    public function testARestorationAsksForTheCurrentRevision(): void
    {
        $source = $this->get()['items'][1]['version'];
        self::assertIsString($source);
        $revision = $this->revision();

        $this->restore($source, null);
        self::assertResponseStatusCodeSame(Response::HTTP_PRECONDITION_REQUIRED);
        $conflict = $this->restore($source, 'stale');
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame($revision, $conflict['current_revision']);
        $this->restore(str_repeat('0', 13), $revision);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        self::assertSame('B', $this->content());
        self::assertSame(2, $this->get()['total']);
    }

    public function testAPageBeingCoEditedIsNotReplaced(): void
    {
        $source = $this->get()['items'][1]['version'];
        self::assertIsString($source);
        $revision = $this->revision();
        $join = Request::create('/draft', Request::METHOD_POST, server: ['HTTP_X_COLLABORATION_TAB' => str_repeat('a', 32)]);
        $presence = self::getContainer()->get(LivePresence::class);
        $presence->sync($join, 'page:'.$this->id, static fn (): JsonResponse => new JsonResponse([]));

        try {
            $this->restore($source, $revision);
            self::assertResponseStatusCodeSame(Response::HTTP_LOCKED);
            self::assertSame('B', $this->content());
        } finally {
            $join->setMethod(Request::METHOD_DELETE);
            $presence->sync($join, 'page:'.$this->id, static fn (): JsonResponse => new JsonResponse([]));
        }
    }

    public function testAVersionWhoseAddressIsTakenIsRefused(): void
    {
        $source = $this->get()['items'][1]['version'];
        self::assertIsString($source);
        $slug = $this->connection()->fetchOne('SELECT slug FROM page WHERE id = ?', [$this->id]);
        self::assertIsString($slug);
        $this->connection()->update('page', ['slug' => $slug.'-moved'], ['id' => $this->id]);
        self::getContainer()->get('security.token_storage')->setToken(null);
        $this->entities()->clear();
        $other = new Page();
        $other->host = 'localhost.dev';
        $other->slug = $slug;

        $this->entities()->persist($other);
        $this->entities()->flush();
        $this->get();

        try {
            $answer = $this->restore($source, $this->revision());
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
            self::assertSame(['error' => 'Slug already exists'], $answer);
            self::assertSame('B', $this->content());
        } finally {
            // The refused write closed the manager, which tearDown needs.
            self::getContainer()->get('doctrine')->resetManager();
            $this->versionner->reset('page', (int) $other->id);
            $this->connection()->executeStatement('DELETE FROM page WHERE id = ?', [$other->id]);
        }
    }

    public function testASaveThatLandsDuringTheRestorationWins(): void
    {
        $source = $this->get()['items'][1]['version'];
        self::assertIsString($source);
        $revision = $this->revision();
        $save = new readonly class($this->id) {
            public function __construct(private int $id)
            {
            }

            public function onFlush(OnFlushEventArgs $event): void
            {
                $event->getObjectManager()->getConnection()->executeStatement("UPDATE page SET main_content = 'Saved by a colleague', write_version = write_version + 1 WHERE id = ?", [$this->id]);
            }
        };
        $events = $this->entities()->getEventManager();
        $events->addEventListener([Events::onFlush], $save);

        try {
            $answer = $this->restore($source, $revision);
        } finally {
            $events->removeEventListener([Events::onFlush], $save);
        }

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('Saved by a colleague', $this->content());
        self::assertNotSame($revision, $answer['current_revision']);
        self::assertSame(2, $this->get()['total']);
        self::assertSame($answer['current_revision'], $this->revision());
    }

    public function testTheHistoryIsForEditorsAndTokensOfItsSection(): void
    {
        $path = '/api/pages/'.$this->id.'/versions';
        $this->client->request(Request::METHOD_GET, $path);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        foreach (['section:Version' => Response::HTTP_OK, ApiAccessToken::READ => Response::HTTP_FORBIDDEN, 'section:pages' => Response::HTTP_FORBIDDEN] as $permission => $status) {
            $user = $this->entities()->getRepository(User::class)->findOneBy(['email' => $this->email]);
            self::assertInstanceOf(User::class, $user);
            $secret = self::getContainer()->get(ApiTokenStore::class)->issue($user, $permission, null, [$permission], new DateTimeImmutable('tomorrow'));
            $this->client->request(Request::METHOD_GET, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
            self::assertResponseStatusCodeSame($status, $permission);
        }
    }

    public function testTheEndpointsAreDocumented(): void
    {
        $this->client->request(Request::METHOD_GET, '/api/docs', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        self::assertResponseIsSuccessful();
        /** @var array{paths: array<string, array<string, array{parameters?: list<array{name: string}>}>>} $docs */
        $docs = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['page', 'per_page'], array_column($docs['paths']['/api/pages/{id}/versions']['get']['parameters'] ?? [], 'name'));
        self::assertSame(['If-Match'], array_column($docs['paths']['/api/pages/{id}/versions/{version}/restore']['post']['parameters'] ?? [], 'name'));
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    private function get(string $query = ''): array
    {
        $this->client->request(Request::METHOD_GET, '/api/pages/'.$this->id.'/versions'.$query, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        self::assertResponseIsSuccessful();

        /** @var array{items: list<array<string, mixed>>, total: int} */
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function revision(): string
    {
        return (string) $this->client->getResponse()->headers->get('ETag');
    }

    /** @return array<string, mixed> */
    private function restore(string $version, ?string $revision): array
    {
        $this->client->request(Request::METHOD_POST, '/api/pages/'.$this->id.'/versions/'.$version.'/restore', server: array_filter([
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'HTTP_IF_MATCH' => $revision,
        ], is_string(...)));

        /** @var array<string, mixed> */
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @phpstan-impure */
    private function content(): mixed
    {
        return $this->connection()->fetchOne('SELECT main_content FROM page WHERE id = ?', [$this->id]);
    }

    private function connection(): Connection
    {
        return $this->entities()->getConnection();
    }

    private function entities(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine.orm.default_entity_manager');
    }
}
