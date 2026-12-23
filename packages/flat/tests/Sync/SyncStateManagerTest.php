<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Sync;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pushword\Flat\Sync\SyncStateManager;
use ReflectionMethod;
use Symfony\Component\Filesystem\Filesystem;

final class SyncStateManagerTest extends TestCase
{
    private string $tempDir;

    private SyncStateManager $manager;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/flat-sync-test-'.uniqid();
        mkdir($this->tempDir, 0755, true);
        $this->manager = new SyncStateManager($this->tempDir);
    }

    protected function tearDown(): void
    {
        $fs = new Filesystem();
        if (is_dir($this->tempDir)) {
            $fs->remove($this->tempDir);
        }
    }

    public function testRecordImportUpdatesTimestamp(): void
    {
        $host = 'test.example.com';

        $before = time();
        $this->manager->recordImport('page', $host);
        $after = time();

        $lastSyncTime = $this->manager->getLastSyncTime('page', $host);

        self::assertGreaterThanOrEqual($before, $lastSyncTime);
        self::assertLessThanOrEqual($after, $lastSyncTime);
    }

    public function testRecordExportUpdatesTimestamp(): void
    {
        $host = 'test.example.com';

        $before = time();
        $this->manager->recordExport('media', $host);
        $after = time();

        $lastSyncTime = $this->manager->getLastSyncTime('media', $host);

        self::assertGreaterThanOrEqual($before, $lastSyncTime);
        self::assertLessThanOrEqual($after, $lastSyncTime);
    }

    public function testGetLastSyncTimeReturnsZeroWhenNoState(): void
    {
        $lastSyncTime = $this->manager->getLastSyncTime('page', 'nonexistent.host');

        self::assertSame(0, $lastSyncTime);
    }

    public function testGetLastDirectionReturnsCorrectValue(): void
    {
        $host = 'test.example.com';

        $this->manager->recordImport('page', $host);
        self::assertSame('import', $this->manager->getLastDirection($host));

        $this->manager->recordExport('page', $host);
        self::assertSame('export', $this->manager->getLastDirection($host));
    }

    public function testRecordConflictAppendsToLog(): void
    {
        $host = 'test.example.com';

        $this->manager->recordConflict([
            'entityType' => 'page',
            'entityId' => 42,
            'winner' => 'flat',
        ], $host);

        $conflicts = $this->manager->getConflicts($host);

        self::assertCount(1, $conflicts);
        self::assertSame('page', $conflicts[0]['entityType']);
        self::assertSame(42, $conflicts[0]['entityId']);
        self::assertSame('flat', $conflicts[0]['winner']);
        self::assertArrayHasKey('conflictId', $conflicts[0]);
        self::assertArrayHasKey('conflictDate', $conflicts[0]);
    }

    public function testConflictLogLimitedTo100Entries(): void
    {
        $host = 'test.example.com';

        // Add 105 conflicts
        for ($i = 0; $i < 105; ++$i) {
            $this->manager->recordConflict([
                'entityType' => 'page',
                'entityId' => $i,
                'winner' => 'flat',
            ], $host);
        }

        $conflicts = $this->manager->getConflicts($host);

        self::assertCount(100, $conflicts);
        // The first 5 entries should have been removed, so IDs should start from 5
        self::assertSame(5, $conflicts[0]['entityId']);
    }

    public function testClearConflictsRemovesAllConflicts(): void
    {
        $host = 'test.example.com';

        $this->manager->recordConflict([
            'entityType' => 'page',
            'entityId' => 1,
            'winner' => 'flat',
        ], $host);

        self::assertCount(1, $this->manager->getConflicts($host));

        $this->manager->clearConflicts($host);

        self::assertCount(0, $this->manager->getConflicts($host));
    }

    public function testResetStateRemovesAllState(): void
    {
        $host = 'test.example.com';

        $this->manager->recordImport('page', $host);
        self::assertGreaterThan(0, $this->manager->getLastSyncTime('page', $host));

        $this->manager->resetState($host);

        self::assertSame(0, $this->manager->getLastSyncTime('page', $host));
    }

    public function testTheLatestSyncOfSeveralHostsCounts(): void
    {
        self::assertSame(0, $this->manager->getLatestSyncTime('media', ['a.test', 'b.test']));
        self::assertSame(0, $this->manager->getLatestSyncTime('media', []));

        new ReflectionMethod($this->manager, 'saveState')->invoke($this->manager, ['media' => 20, 'page' => 40], 'a.test');
        new ReflectionMethod($this->manager, 'saveState')->invoke($this->manager, ['media' => 10], 'b.test');

        self::assertSame(20, $this->manager->getLatestSyncTime('media', ['a.test', 'b.test']));
    }

    /** Neither before the first sync, which nothing precedes, nor from a file dated in the future. */
    #[TestWith([100, 101, true])]
    #[TestWith([100, 100, false])]
    #[TestWith([100, 99, false])]
    #[TestWith([0, 101, false])]
    #[TestWith([100, \PHP_INT_MAX, false])]
    public function testTellsWhatAppearedSinceTheLastSync(int $lastSyncTime, int $createdAt, bool $expected): void
    {
        self::assertSame($expected, SyncStateManager::isNewSince($lastSyncTime, new DateTimeImmutable()->setTimestamp($createdAt)));
        self::assertFalse(SyncStateManager::isNewSince($lastSyncTime, null));
    }

    public function testAWorkerReadsAgainWhatOtherProcessesRecorded(): void
    {
        self::assertSame(0, $this->manager->getLastSyncTime('page', 'test.example.com'));
        new SyncStateManager($this->tempDir)->recordImport('page', 'test.example.com');

        $this->manager->reset();

        self::assertGreaterThan(0, $this->manager->getLastSyncTime('page', 'test.example.com'));
    }

    public function testNullHostUsesDefault(): void
    {
        $this->manager->recordImport('page');
        $lastSyncTime = $this->manager->getLastSyncTime('page');

        self::assertGreaterThan(0, $lastSyncTime);
    }
}
