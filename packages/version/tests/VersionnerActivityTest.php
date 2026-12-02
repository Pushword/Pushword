<?php

declare(strict_types=1);

namespace Pushword\Version\Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Core\Security\ApiTokenCredentials;
use Pushword\Core\Service\RevisionCalculator;
use Pushword\Version\Entity\VersionLog;
use Pushword\Version\Versionner;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\SerializerInterface;

final class VersionnerActivityTest extends TestCase
{
    /** @param array<string, array{?DateTimeImmutable, ?DateTimeImmutable}> $changes */
    #[TestWith([false, false, ['publishedAt' => [new DateTimeImmutable('2020-01-01'), null]], VersionLog::ACTION_UPDATED], 'withdrawn page')]
    #[TestWith([true, true, ['publishedAt' => [null, new DateTimeImmutable('2020-01-01')]], VersionLog::ACTION_UPDATED], 'publication date set while held')]
    #[TestWith([true, false, [], VersionLog::ACTION_UPDATED], 'published edit')]
    #[TestWith([true, false, ['publishedAt' => [new DateTimeImmutable('2019-01-01'), new DateTimeImmutable('2020-01-01')]], VersionLog::ACTION_UPDATED], 'changed date of a published page')]
    #[TestWith([true, false, ['publishedAt' => [null, new DateTimeImmutable('2020-01-01')]], VersionLog::ACTION_PUBLISHED], 'first publication')]
    #[TestWith([true, false, ['holdPublicationAt' => [new DateTimeImmutable('2020-01-01'), null]], VersionLog::ACTION_PUBLISHED], 'release from hold')]
    public function testPageUpdateRecordsItsActionAndApiActor(bool $published, bool $held, array $changes, string $action): void
    {
        $page = new Page(false);
        new ReflectionProperty(Page::class, 'id')->setValue($page, 42);
        $page->publishedAt = $published ? new DateTimeImmutable('2020-01-01') : null;
        $page->holdPublicationAt = $held ? new DateTimeImmutable('2020-01-01') : null;
        $page->editedBy = new User();
        $page->editedBy->email = 'editor@example.test';

        $actor = new User();
        $actor->email = 'automation@example.test';

        $token = new ApiAccessToken($actor, 'Publisher', null, [], new DateTimeImmutable('tomorrow'), 'example-token');
        new ReflectionProperty(ApiAccessToken::class, 'id')->setValue($token, 7);

        $request = Request::create('/admin');
        new ApiTokenCredentials($actor, $token)->remember($request);
        $requests = new RequestStack([$request]);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('insert')->with('version_log', self::callback(
            static fn (array $row): bool => [
                $row['entity_id'], $row['action'], $row['editor'], $row['api_actor'], $row['api_token_id'],
            ] === [42, $action, 'automation@example.test', 'automation@example.test (Publisher)', 7],
        ));
        $unitOfWork = self::createStub(UnitOfWork::class);
        $unitOfWork->method('getEntityChangeSet')->willReturn($changes);
        $entities = self::createStub(EntityManagerInterface::class);
        $entities->method('getConnection')->willReturn($connection);
        $entities->method('getUnitOfWork')->willReturn($unitOfWork);
        $serializer = self::createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturn('{}');

        $filesystem = new Filesystem();
        $storage = $filesystem->tempnam(sys_get_temp_dir(), 'pw-version-');
        $filesystem->remove($storage);

        try {
            $versionner = new Versionner($storage, $entities, $serializer, new RevisionCalculator($serializer), requests: $requests);
            $versionner->postUpdate(new PostUpdateEventArgs($page, $entities));

            $version = $versionner->getLatestVersion('page', 42);
            self::assertNotNull($version);
            self::assertSame('automation@example.test (Publisher)', $versionner->editorOf('page', 42, $version));
        } finally {
            $filesystem->remove($storage);
        }
    }
}
