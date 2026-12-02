<?php

declare(strict_types=1);

namespace Pushword\Conversation\Tests\Controller\Api;

use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Events;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Conversation\Entity\Message;
use Pushword\Conversation\Entity\Review;
use Pushword\Core\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class ConversationApiControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    private string $testToken = '';

    private string $testUserEmail = '';

    /** @var list<int> */
    private array $createdIds = [];

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $this->testToken = bin2hex(random_bytes(32));
        $this->testUserEmail = 'conv-api-test-'.uniqid().'@example.com';
        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $user = new $userClass();
        $user->email = $this->testUserEmail;
        $user->setPassword('hashed-password');
        $user->apiToken = $this->testToken;
        $user->setRoles(['ROLE_EDITOR']);

        $em->persist($user);
        $em->flush();
    }

    protected function tearDown(): void
    {
        $container = $this->client->getContainer();
        $em = $container->get('doctrine.orm.default_entity_manager');
        foreach ($this->createdIds as $id) {
            $message = $em->getRepository(Message::class)->find($id);
            if ($message instanceof Message) {
                $em->remove($message);
            }
        }

        /** @var class-string<User> $userClass */
        $userClass = $container->getParameter('pw.entity_user');
        $user = $em->getRepository($userClass)->findOneBy(['email' => $this->testUserEmail]);
        if (null !== $user) {
            $em->remove($user);
        }

        $em->flush();
        parent::tearDown();
    }

    public function testListRequiresToken(): void
    {
        $this->client->request(Request::METHOD_GET, '/api/conversation');
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function testCreateAndGet(): void
    {
        $response = $this->request('POST', '/api/conversation', [
            'content' => 'Hello via API '.uniqid(),
            'authorName' => 'Robin',
            'authorEmail' => 'robin@example.com',
            'host' => 'example.com',
            'referring' => 'https://example.com/post',
            'tags' => ['support'],
        ]);
        self::assertSame(201, $response->getStatusCode());
        $body = $this->decode();
        self::assertIsInt($body['id']);
        self::assertSame('Robin', $body['authorName']);
        $this->createdIds[] = $body['id'];

        $this->request('GET', '/api/conversation/'.$body['id']);
        self::assertResponseIsSuccessful();
        $fetched = $this->decode();
        self::assertSame($body['id'], $fetched['id']);
    }

    public function testCreateWithEmptyContentFailsValidation(): void
    {
        $response = $this->request('POST', '/api/conversation', [
            'content' => '',
            'host' => 'example.com',
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    }

    public function testPatchUpdatesAuthor(): void
    {
        $id = $this->seed();

        $response = $this->write('PATCH', '/api/conversation/'.$id, ['authorName' => 'Updated']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Updated', $this->decode()['authorName']);
    }

    public function testPatchPublishedAtIsWritten(): void
    {
        $id = $this->seed();

        // The column is DATETIME_MUTABLE: an immutable date made the flush throw.
        $response = $this->write('PATCH', '/api/conversation/'.$id, ['publishedAt' => '2026-09-15T10:00:00+00:00']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2026-09-15T10:00:00+00:00', $this->decode()['publishedAt']);

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();

        $message = $em->getRepository(Message::class)->find($id);
        self::assertInstanceOf(Message::class, $message);
        self::assertSame('2026-09-15 10:00:00', $message->publishedAt?->format('Y-m-d H:i:s'));
    }

    public function testAnOffsetPublishedAtIsStoredAtItsInstant(): void
    {
        $id = $this->seed();

        // Doctrine writes the wall clock and drops the offset: 12:00+02:00 used to land at 12:00 server time.
        $this->write('PATCH', '/api/conversation/'.$id, ['publishedAt' => '2026-09-15T12:00:00+02:00']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();

        $message = $em->getRepository(Message::class)->find($id);
        self::assertInstanceOf(Message::class, $message);
        self::assertSame(new DateTime('2026-09-15 10:00:00 UTC')->getTimestamp(), $message->publishedAt?->getTimestamp());
    }

    public function testCreateWithPublishedAt(): void
    {
        // Same DATETIME_MUTABLE column, reached through the insert this time.
        $id = $this->seed(['publishedAt' => '2026-09-15T10:00:00+00:00']);
        self::assertSame('2026-09-15T10:00:00+00:00', $this->decode()['publishedAt']);

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();

        $message = $em->getRepository(Message::class)->find($id);
        self::assertInstanceOf(Message::class, $message);
        self::assertSame('2026-09-15 10:00:00', $message->publishedAt?->format('Y-m-d H:i:s'));
    }

    public function testUnreadablePublishedAtIs422AndWritesNothing(): void
    {
        $id = $this->seed();

        $response = $this->write('PATCH', '/api/conversation/'.$id, ['authorName' => 'Never written', 'publishedAt' => 'pas une date']);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        $body = $this->decode();
        self::assertSame('validation', $body['error']);
        self::assertSame([[
            'path' => 'publishedAt',
            'message' => 'Unreadable date "pas une date": send an ISO 8601 date-time, e.g. "2026-09-15T10:00:00+02:00".',
        ]], $body['violations']);

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();

        $message = $em->getRepository(Message::class)->find($id);
        self::assertInstanceOf(Message::class, $message);
        self::assertSame('Seed', $message->authorName);
        self::assertNull($message->publishedAt);
    }

    public function testNonStringPublishedAtIs422AndCreatesNothing(): void
    {
        $content = 'Timestamp date '.uniqid();
        $response = $this->request('POST', '/api/conversation', ['content' => $content, 'host' => 'example.com', 'publishedAt' => 1726394400]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame([[
            'path' => 'publishedAt',
            'message' => 'Unreadable date 1726394400: send an ISO 8601 date-time, e.g. "2026-09-15T10:00:00+02:00".',
        ]], $this->decode()['violations']);

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        self::assertNull($em->getRepository(Message::class)->findOneBy(['content' => $content]));
    }

    public function testDateAndEntityViolationsAreReportedTogether(): void
    {
        $id = $this->seed();

        $response = $this->write('PATCH', '/api/conversation/'.$id, ['content' => '', 'publishedAt' => 'pas une date']);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        $violations = $this->decode()['violations'];
        self::assertIsArray($violations);
        $paths = array_column($violations, 'path');
        self::assertSame('publishedAt', $paths[0]);
        self::assertContains('content', $paths);

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();

        $message = $em->getRepository(Message::class)->find($id);
        self::assertInstanceOf(Message::class, $message);
        self::assertStringStartsWith('Seed ', $message->getContent());
    }

    public function testNullPublishedAtLeavesTheDateUnchanged(): void
    {
        $id = $this->seed(['publishedAt' => '2026-09-15T10:00:00+00:00']);

        $this->write('PATCH', '/api/conversation/'.$id, ['publishedAt' => null]);
        self::assertResponseIsSuccessful();
        self::assertSame('2026-09-15T10:00:00+00:00', $this->decode()['publishedAt']);
    }

    public function testBlankPublishedAtIs422InsteadOfPublishingNow(): void
    {
        $id = $this->seed(['publishedAt' => '2026-09-15T10:00:00+00:00']);

        // PHP reads a blank string as "now".
        $response = $this->write('PATCH', '/api/conversation/'.$id, ['publishedAt' => ' ']);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());

        $this->request('GET', '/api/conversation/'.$id);
        self::assertSame('2026-09-15T10:00:00+00:00', $this->decode()['publishedAt']);
    }

    public function testDeleteRemovesMessage(): void
    {
        $id = $this->seed();
        $response = $this->write('DELETE', '/api/conversation/'.$id);
        self::assertSame(204, $response->getStatusCode());

        $response = $this->request('GET', '/api/conversation/'.$id);
        self::assertSame(404, $response->getStatusCode());

        // Gone for the API, but the row must survive as a tombstone: it carries
        // the deletion to databases synced through the flat CSV.
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();

        $message = $em->getRepository(Message::class)->find($id);
        self::assertInstanceOf(Message::class, $message);
        self::assertNotNull($message->deletedAt);
    }

    public function testStaleWritesReturnTheCurrentConversationContent(): void
    {
        $id = $this->seed();
        $url = '/api/conversation/'.$id;
        $revision = $this->request('GET', $url)->headers->get('ETag');
        self::assertNotNull($revision);
        $updated = $this->request('PATCH', $url, ['content' => 'Saved text'], $revision);
        self::assertSame(200, $updated->getStatusCode());

        foreach (['PATCH', 'DELETE'] as $method) {
            $response = $this->request($method, $url, ['content' => 'Old copy']);
            self::assertSame(428, $response->getStatusCode());

            $response = $this->request($method, $url, ['content' => 'Old copy'], $revision);
            self::assertSame(409, $response->getStatusCode());
            $conflict = $this->decode();
            self::assertSame('revision_mismatch', $conflict['error']);
            self::assertSame($updated->headers->get('ETag'), $conflict['current_revision']);
            self::assertIsArray($conflict['current']);
            self::assertSame('Saved text', $conflict['current']['content']);
            self::assertSame($conflict['current_revision'], $conflict['current']['revision']);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPatchDetectsAnotherWriterAfterLoading(bool $deleted): void
    {
        $id = $this->seed();
        $url = '/api/conversation/'.$id;
        $revision = $this->request('GET', $url)->headers->get('ETag');
        self::assertNotNull($revision);
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $listener = new readonly class($em->getConnection(), $id, $deleted) {
            public function __construct(private Connection $connection, private int $id, private bool $deleted)
            {
            }

            public function preFlush(): void
            {
                if ($this->deleted) {
                    $this->connection->executeStatement(
                        'UPDATE message SET deleted_at = ?, write_version = write_version + 1 WHERE id = ?',
                        ['2025-01-15 10:00:00', $this->id],
                    );

                    return;
                }

                $this->connection->executeStatement(
                    'UPDATE message SET content = ?, write_version = write_version + 1 WHERE id = ?',
                    ['Saved concurrently', $this->id],
                );
            }
        };
        $events = $em->getEventManager();
        $events->addEventListener([Events::preFlush], $listener);

        try {
            $response = $this->request('PATCH', $url, ['content' => 'Agent edit'], $revision);
        } finally {
            $events->removeEventListener([Events::preFlush], $listener);
        }

        if ($deleted) {
            self::assertSame(404, $response->getStatusCode());

            return;
        }

        self::assertSame(409, $response->getStatusCode());
        $current = $this->decode()['current'];
        self::assertIsArray($current);
        self::assertSame('Saved concurrently', $current['content']);
    }

    public function testListFiltersByHost(): void
    {
        $host = 'conv-host-'.uniqid().'.example.com';
        $this->seed(['host' => $host]);

        $this->request('GET', '/api/conversation?host='.$host);
        self::assertResponseIsSuccessful();
        self::assertGreaterThanOrEqual(1, $this->decode()['total']);
    }

    public function testGetUnknownReturns404(): void
    {
        $response = $this->request('GET', '/api/conversation/9999999');
        self::assertSame(404, $response->getStatusCode());
    }

    public function testListOnlyReturnsPlainMessagesFromTheSharedTable(): void
    {
        $host = 'conv-window-'.uniqid().'.example.com';
        $olderId = $this->persistMessage($host, new DateTime('-2 minutes'));
        $reviewId = $this->persistReview($host, new DateTime('-1 minute'));
        $newerId = $this->persistMessage($host, new DateTime());

        $this->request('GET', '/api/conversation?host='.$host);
        self::assertResponseIsSuccessful();
        $body = $this->decode();
        self::assertSame(2, $body['total']);
        $ids = $this->listedIds($body);
        self::assertSame([$newerId, $olderId], $ids);
        self::assertNotContains($reviewId, $ids);
    }

    public function testPaginationWindowLandingOnAReviewRow(): void
    {
        // Sorted by createdAt DESC the review sits between the two messages:
        // with the table unrestricted, page 1 looked fine and this window
        // served the review through the message endpoint.
        $host = 'conv-window-'.uniqid().'.example.com';
        $olderId = $this->persistMessage($host, new DateTime('-2 minutes'));
        $this->persistReview($host, new DateTime('-1 minute'));
        $this->persistMessage($host, new DateTime());

        $this->request('GET', '/api/conversation?host='.$host.'&per_page=1&page=2');
        self::assertResponseIsSuccessful();
        $body = $this->decode();
        self::assertSame(2, $body['total']);
        self::assertSame([$olderId], $this->listedIds($body));
    }

    public function testAReviewIdIs404OnTheMessageEndpoint(): void
    {
        $reviewId = $this->persistReview('example.com', new DateTime());
        $response = $this->request('GET', '/api/conversation/'.$reviewId);
        self::assertSame(404, $response->getStatusCode());
    }

    public function testSearchFilterDoesNotLeakReviews(): void
    {
        $host = 'conv-q-'.uniqid().'.example.com';
        $messageId = $this->persistMessage($host, new DateTime('-1 minute'));
        $this->persistReview($host, new DateTime());

        // 'Windowed' matches both seeded contents: the review must not ride
        // in through the OR inside the search clause.
        $this->request('GET', '/api/conversation?host='.$host.'&q=Windowed');
        self::assertResponseIsSuccessful();
        $body = $this->decode();
        self::assertSame(1, $body['total']);
        self::assertSame([$messageId], $this->listedIds($body));
    }

    public function testDeleteAReviewViaTheMessageEndpointDoesNotTombstoneIt(): void
    {
        $reviewId = $this->persistReview('example.com', new DateTime());
        $response = $this->request('DELETE', '/api/conversation/'.$reviewId);
        self::assertSame(404, $response->getStatusCode());

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();

        $review = $em->getRepository(Review::class)->find($reviewId);
        self::assertInstanceOf(Review::class, $review);
        self::assertNull($review->deletedAt);
    }

    private function persistMessage(string $host, DateTime $createdAt): int
    {
        $message = new Message();
        $message->host = $host;
        $message->setContent('Windowed message '.uniqid());
        $message->createdAt = $createdAt;

        return $this->persistEntity($message);
    }

    private function persistReview(string $host, DateTime $createdAt): int
    {
        $review = new Review();
        $review->host = $host;
        $review->setContent('Windowed review '.uniqid());
        $review->createdAt = $createdAt;

        return $this->persistEntity($review);
    }

    private function persistEntity(Message $message): int
    {
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->persist($message);
        $em->flush();
        self::assertIsInt($message->id);
        $this->createdIds[] = $message->id;

        return $message->id;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<mixed>
     */
    private function listedIds(array $body): array
    {
        self::assertIsArray($body['items']);
        $ids = [];
        foreach ($body['items'] as $item) {
            self::assertIsArray($item);
            $ids[] = $item['id'];
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function seed(array $overrides = []): int
    {
        $payload = array_merge([
            'content' => 'Seed '.uniqid(),
            'host' => 'example.com',
            'authorName' => 'Seed',
        ], $overrides);
        $this->request('POST', '/api/conversation', $payload);
        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        $body = $this->decode();
        self::assertIsInt($body['id']);
        $this->createdIds[] = $body['id'];

        return $body['id'];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function write(string $method, string $url, array $body = []): Response
    {
        $revision = $this->request('GET', $url)->headers->get('ETag');
        self::assertNotNull($revision);

        return $this->request($method, $url, $body, $revision);
    }

    /** @param array<string, mixed> $body */
    private function request(string $method, string $url, array $body = [], ?string $revision = null): Response
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->testToken, 'CONTENT_TYPE' => 'application/json'];
        if (null !== $revision) {
            $server['HTTP_IF_MATCH'] = $revision;
        }
        $this->client->request($method, $url, [], [], $server, [] === $body ? '' : (string) json_encode($body));

        return $this->client->getResponse();
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(): array
    {
        $content = $this->client->getResponse()->getContent();
        self::assertIsString($content);
        $decoded = json_decode($content, true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
