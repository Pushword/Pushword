<?php

declare(strict_types=1);

namespace Pushword\Version\Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\RevisionCalculator;
use Pushword\Version\Entity\ChangeLog;
use Pushword\Version\HistoryPruner;
use Pushword\Version\Versionner;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\SerializerInterface;

#[Group('integration')]
final class HistoryPrunerTest extends KernelTestCase
{
    private const int GONE = 900000001;

    private const int ALSO_GONE = 900000004;

    private const int RESTORABLE = 900000002;

    private const int RECENT = 900000003;

    private const array IDS = [self::GONE, self::ALSO_GONE, self::RESTORABLE, self::RECENT];

    private const string OLD = '-40 days';

    private const string ACTOR = 'history-pruner@example.test';

    private string $storageDir;

    private EntityManagerInterface $entityManager;

    private Versionner $versionner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->storageDir = sys_get_temp_dir().'/pw-history-'.uniqid();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $serializer = self::getContainer()->get(SerializerInterface::class);
        $this->versionner = new Versionner($this->storageDir, $this->entityManager, $serializer, new RevisionCalculator($serializer));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->storageDir);
        $ids = implode(',', self::IDS);
        $this->connection()->executeStatement('DELETE FROM version_log WHERE entity_id IN ('.$ids.')');
        $this->connection()->executeStatement("DELETE FROM change_log WHERE actor = '".self::ACTOR."'");
        parent::tearDown();
    }

    public function testDropsTheHistoryOfDeletedPagesUnlessTheyCanBeRestored(): void
    {
        $live = $this->livePageId();
        foreach ([$live => self::OLD, self::GONE => self::OLD, self::ALSO_GONE => self::OLD, self::RESTORABLE => self::OLD, self::RECENT => '-2 days'] as $id => $age) {
            $this->version($id, $age);
            $this->log($id, $age);
        }

        $this->journalDeletion(Page::class, self::RESTORABLE);
        // Another entity under the same identifier protects nothing.
        $this->journalDeletion(Media::class, self::GONE);

        $deleted = new HistoryPruner($this->versionner, $this->entityManager)->prune();

        self::assertSame(2, $deleted['entities']);
        self::assertSame(2, $deleted['versions']);
        self::assertGreaterThanOrEqual(2, $deleted['logs']);
        foreach ([self::GONE, self::ALSO_GONE] as $id) {
            self::assertDirectoryDoesNotExist($this->storageDir.'/'.$id);
            self::assertSame(0, $this->logCount($id));
        }

        foreach ([$live, self::RESTORABLE, self::RECENT] as $id) {
            self::assertCount(1, $this->versionner->getVersions('page', $id), (string) $id);
            self::assertGreaterThanOrEqual(1, $this->logCount($id), (string) $id);
        }
    }

    public function testAppliesRetentionAndCompressesTheVersionsOfALivePage(): void
    {
        $live = $this->livePageId();
        $day = intdiv(time() - 45 * 86400, 86400) * 86400;
        $this->version($live, '@'.($day + 10));
        $newest = $this->version($live, '@'.($day + 20), '{"h1":"Kept"}');

        $deleted = new HistoryPruner($this->versionner, $this->entityManager)->prune();

        self::assertSame(1, $deleted['versions']);
        self::assertSame([$newest], $this->versionner->getVersions('page', $live));
        self::assertStringStartsWith("\x1f\x8b", (string) file_get_contents($this->storageDir.'/'.$live.'/'.$newest));
        self::assertSame(['h1' => 'Kept'], $this->versionner->metadataOf('page', $live, $newest));
    }

    /** Pointed at an empty or half-restored database, the command must not erase everything. */
    public function testKeepsEveryHistoryWhenTheTableIsEmpty(): void
    {
        $this->version(self::GONE, self::OLD);
        $this->connection()->beginTransaction();

        try {
            // Hidden rather than deleted: the pages have dependent rows.
            $this->entityManager->getClassMetadata(Page::class)->setPrimaryTable(['name' => 'empty_page']);
            $this->connection()->executeStatement('CREATE TEMPORARY TABLE empty_page (id INTEGER)');
            new HistoryPruner($this->versionner, $this->entityManager)->prune();
        } finally {
            $this->entityManager->getClassMetadata(Page::class)->setPrimaryTable(['name' => 'page']);
            $this->connection()->rollBack();
        }

        self::assertCount(1, $this->versionner->getVersions('page', self::GONE));
    }

    #[Group('sqlite')]
    public function testCompactsASqliteDatabaseOnlyOnceMostlyEmpty(): void
    {
        $connection = $this->connection();
        $pruner = new HistoryPruner($this->versionner, $this->entityManager);
        $connection->executeStatement('CREATE TABLE history_filler (body BLOB)');
        $connection->executeStatement('INSERT INTO history_filler VALUES (zeroblob(65536))');
        $connection->executeStatement('DROP TABLE history_filler');
        $pruner->prune();
        self::assertGreaterThan(0, $this->freePages(), 'not worth a lock');

        $connection->executeStatement('CREATE TABLE history_filler (body BLOB)');
        $connection->executeStatement('INSERT INTO history_filler VALUES (zeroblob(20000000))');
        $connection->executeStatement('DROP TABLE history_filler');
        $pruner->prune();
        self::assertSame(0, $this->freePages());
    }

    private function freePages(): int
    {
        /** @var int|string $free */
        $free = $this->connection()->fetchOne('PRAGMA freelist_count');

        return (int) $free;
    }

    /** @param class-string $class */
    private function journalDeletion(string $class, int $id): void
    {
        $this->connection()->insert('change_log', [
            'type' => $class,
            'subject_id' => (string) $id,
            'action' => ChangeLog::DELETED,
            'actor' => self::ACTOR,
            'created_at' => new DateTimeImmutable(self::OLD),
        ], ['created_at' => Types::DATETIME_IMMUTABLE]);
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    private function livePageId(): int
    {
        $page = $this->entityManager->getRepository(Page::class)->findOneBy([]);
        self::assertNotNull($page?->id);

        return $page->id;
    }

    private function version(int $id, string $age, string $json = '{}'): string
    {
        $name = dechex(new DateTimeImmutable($age)->getTimestamp()).'00000_'.sha1($json);
        new Filesystem()->dumpFile($this->storageDir.'/'.$id.'/'.$name, $json);

        return $name;
    }

    private function log(int $id, string $age): void
    {
        $this->connection()->insert('version_log', [
            'type' => 'page', 'entity_id' => $id, 'action' => 'updated', 'title' => 'History', 'created_at' => new DateTimeImmutable($age),
        ], ['created_at' => Types::DATETIME_IMMUTABLE]);
    }

    private function logCount(int $id): int
    {
        /** @var int|string $count */
        $count = $this->connection()->fetchOne("SELECT COUNT(*) FROM version_log WHERE type = 'page' AND entity_id = ?", [$id]);

        return (int) $count;
    }
}
