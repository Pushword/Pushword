<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Service;

use PHPUnit\Framework\TestCase;
use Pushword\Flat\Service\FlatLockManager;
use Symfony\Component\Filesystem\Filesystem;

final class FlatLockManagerTest extends TestCase
{
    private string $tempDir;

    private FlatLockManager $manager;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/flat-lock-test-'.uniqid();
        mkdir($this->tempDir, 0755, true);
        $this->manager = new FlatLockManager($this->tempDir, 60);
    }

    protected function tearDown(): void
    {
        $fs = new Filesystem();
        if (is_dir($this->tempDir)) {
            $fs->remove($this->tempDir);
        }
    }

    public function testAcquireLockCreatesLockFile(): void
    {
        $host = 'test.example.com';

        $result = $this->manager->acquireLock($host, 'manual');

        self::assertTrue($result);
        self::assertTrue($this->manager->isLocked($host));
    }

    public function testIsLockedReturnsTrueWhenLocked(): void
    {
        $host = 'test.example.com';

        self::assertFalse($this->manager->isLocked($host));

        $this->manager->acquireLock($host, 'manual');

        self::assertTrue($this->manager->isLocked($host));
    }

    public function testIsLockedReturnsFalseAfterTtlExpired(): void
    {
        // Create manager with very short TTL
        $manager = new FlatLockManager($this->tempDir, 1);
        $host = 'test.example.com';

        $manager->acquireLock($host, 'manual', 1);
        self::assertTrue($manager->isLocked($host));

        // Backdate the lock to simulate TTL expiry instead of sleeping
        $lockFile = $this->tempDir.'/flat-sync/test_example_com_lock.json';
        /** @var array{locked: bool, lockedAt: int, lockedBy: string, ttl: int, reason: string} $lockData */
        $lockData = json_decode((string) file_get_contents($lockFile), true);
        $lockData['lockedAt'] = time() - 10;
        file_put_contents($lockFile, json_encode($lockData, \JSON_PRETTY_PRINT));

        self::assertFalse($manager->isLocked($host));
    }

    public function testReleaseLockDeletesLockFile(): void
    {
        $host = 'test.example.com';

        $this->manager->acquireLock($host, 'manual');
        self::assertTrue($this->manager->isLocked($host));

        $this->manager->releaseLock($host);
        self::assertFalse($this->manager->isLocked($host));
    }

    public function testRefreshAutoLockUpdatesTimestamp(): void
    {
        $host = 'test.example.com';

        $this->manager->acquireLock($host, FlatLockManager::LOCK_TYPE_AUTO);
        $initialLockInfo = $this->manager->getLockInfo($host);

        usleep(100000); // 100ms
        $this->manager->refreshAutoLock($host);

        $refreshedLockInfo = $this->manager->getLockInfo($host);

        self::assertNotNull($initialLockInfo);
        self::assertNotNull($refreshedLockInfo);
        self::assertGreaterThanOrEqual($initialLockInfo['lockedAt'], $refreshedLockInfo['lockedAt']);
    }

    public function testManualLockNotOverriddenByAutoLock(): void
    {
        $host = 'test.example.com';

        // Acquire manual lock
        $this->manager->acquireLock($host, FlatLockManager::LOCK_TYPE_MANUAL);

        // Try to acquire auto lock
        $result = $this->manager->acquireLock($host, 'some reason');

        self::assertFalse($result);
        self::assertTrue($this->manager->isManualLock($host));
    }

    public function testGetLockInfoReturnsCorrectData(): void
    {
        $host = 'test.example.com';
        $reason = 'Test reason';

        $this->manager->acquireLock($host, $reason, 120);

        $lockInfo = $this->manager->getLockInfo($host);

        self::assertNotNull($lockInfo);
        self::assertTrue($lockInfo['locked']);
        self::assertSame(FlatLockManager::LOCK_TYPE_AUTO, $lockInfo['lockedBy']);
        self::assertSame(120, $lockInfo['ttl']);
        self::assertSame($reason, $lockInfo['reason']);
    }

    public function testGetRemainingTime(): void
    {
        $host = 'test.example.com';
        $ttl = 60;

        $this->manager->acquireLock($host, 'manual', $ttl);

        $remaining = $this->manager->getRemainingTime($host);

        self::assertGreaterThan(0, $remaining);
        self::assertLessThanOrEqual($ttl, $remaining);
    }

    public function testIsManualLock(): void
    {
        $host = 'test.example.com';

        $this->manager->acquireLock($host, FlatLockManager::LOCK_TYPE_MANUAL);

        self::assertTrue($this->manager->isManualLock($host));
    }

    public function testAutoLockIsNotManualLock(): void
    {
        $host = 'test.example.com';

        $this->manager->acquireLock($host, 'some reason');

        self::assertFalse($this->manager->isManualLock($host));
    }

    public function testReleaseAutoLockReleasesAutoLock(): void
    {
        $host = 'test.example.com';

        $this->manager->acquireLock($host, 'some reason'); // auto lock
        self::assertTrue($this->manager->isLocked($host));

        $this->manager->releaseAutoLock($host);
        self::assertFalse($this->manager->isLocked($host));
    }

    public function testReleaseAutoLockPreservesManualLock(): void
    {
        $host = 'test.example.com';

        $this->manager->acquireLock($host, FlatLockManager::LOCK_TYPE_MANUAL);
        self::assertTrue($this->manager->isLocked($host));

        $this->manager->releaseAutoLock($host);
        self::assertTrue($this->manager->isLocked($host));
        self::assertTrue($this->manager->isManualLock($host));
    }

    public function testReleaseAutoLockPreservesWebhookLock(): void
    {
        $host = 'test.example.com';

        $this->manager->acquireWebhookLock($host, 'deploy in progress');
        self::assertTrue($this->manager->isLocked($host));

        $this->manager->releaseAutoLock($host);
        self::assertTrue($this->manager->isLocked($host));
        self::assertTrue($this->manager->isWebhookLocked($host));
    }

    public function testReleaseAutoLockNoopWhenNoLock(): void
    {
        // Should not throw
        $this->manager->releaseAutoLock('nonexistent.example.com');
        self::assertFalse($this->manager->isLocked('nonexistent.example.com'));
    }

    public function testAManualLockKeepsItsReasonAndTheDefaultTtl(): void
    {
        self::assertTrue($this->manager->acquireManualLock('test.example.com', 'Migration'));

        $lockInfo = $this->manager->getLockInfo('test.example.com');
        self::assertNotNull($lockInfo);
        self::assertTrue($lockInfo['locked']);
        self::assertEqualsWithDelta(time(), $lockInfo['lockedAt'], 2);
        self::assertSame(FlatLockManager::LOCK_TYPE_MANUAL, $lockInfo['lockedBy']);
        self::assertSame('Migration', $lockInfo['reason']);
        self::assertSame(60, $lockInfo['ttl']);
    }

    public function testAManualLockReplacesAnAutoLock(): void
    {
        $this->manager->acquireLock('test.example.com', 'flatFilesModified');

        self::assertTrue($this->manager->acquireManualLock('test.example.com', 'Migration'));
        self::assertTrue($this->manager->isManualLock('test.example.com'));
    }

    public function testAManualLockReplacesAWebhookLockOnlyOnceExpired(): void
    {
        $this->manager->acquireWebhookLock('test.example.com', 'Deploy', 60);
        self::assertFalse($this->manager->acquireManualLock('test.example.com', 'Migration'));
        self::assertTrue($this->manager->isWebhookLocked('test.example.com'));

        $this->manager->releaseLock('test.example.com');
        $this->manager->acquireWebhookLock('test.example.com', 'Deploy', -1);
        self::assertTrue($this->manager->acquireManualLock('test.example.com', 'Migration'));
        self::assertTrue($this->manager->isManualLock('test.example.com'));
    }

    /** Without a host, the API promises to lock them all. */
    public function testALockTakenWithoutAHostCoversEveryHost(): void
    {
        $this->manager->acquireWebhookLock(null, 'Deploy', 120);

        self::assertTrue($this->manager->isWebhookLocked('test.example.com'));
        self::assertFalse($this->manager->isManualLock('test.example.com'));
        self::assertSame('Deploy', $this->activeLockReason());
        self::assertEqualsWithDelta(120, $this->manager->getRemainingTime('test.example.com'), 2);

        $this->manager->releaseLock();
        $this->manager->acquireManualLock(null, 'Migration');

        self::assertTrue($this->manager->isManualLock('test.example.com'));
        self::assertFalse($this->manager->isWebhookLocked('test.example.com'));
    }

    public function testOnlyALockTakenOnPurposeHoldsTheAutomaticSyncs(): void
    {
        self::assertFalse($this->manager->holdsAutomaticSync('test.example.com'));

        $this->manager->acquireLock('test.example.com', 'flatFilesModified');
        self::assertFalse($this->manager->holdsAutomaticSync('test.example.com'));

        $this->manager->acquireManualLock('test.example.com', 'Migration');
        self::assertTrue($this->manager->holdsAutomaticSync('test.example.com'));
        self::assertFalse($this->manager->holdsAutomaticSync('other.example.com'));

        $this->manager->acquireWebhookLock(null, 'Deploy');
        self::assertTrue($this->manager->holdsAutomaticSync('other.example.com'));
    }

    public function testTheLockOfAHostCoversNoOther(): void
    {
        $this->manager->acquireWebhookLock('test.example.com', 'Deploy');

        self::assertFalse($this->manager->isWebhookLocked('other.example.com'));
        self::assertFalse($this->manager->isWebhookLocked());
        self::assertNull($this->manager->getActiveLock('other.example.com'));
        self::assertSame(0, $this->manager->getRemainingTime('other.example.com'));
    }

    public function testTheActiveLockIsTheStrictestThenTheClosest(): void
    {
        $this->manager->acquireManualLock(null, 'Everywhere');
        $this->manager->acquireLock('test.example.com', 'flatFilesModified');
        self::assertSame('flatFilesModified', $this->activeLockReason());

        $this->manager->releaseLock();
        $this->manager->acquireWebhookLock(null, 'Deploy');
        self::assertSame('Deploy', $this->activeLockReason());

        $this->manager->acquireWebhookLock('test.example.com', 'Its own');
        self::assertSame('Its own', $this->activeLockReason());
    }

    public function testAnExpiredLockCoversNothing(): void
    {
        $this->manager->acquireWebhookLock(null, 'Deploy', -1);
        $this->manager->acquireManualLock('test.example.com', 'Migration', -1);

        self::assertFalse($this->manager->isManualLock('test.example.com'));
        self::assertFalse($this->manager->isWebhookLocked('test.example.com'));
        self::assertNull($this->manager->getActiveLock('test.example.com'));
    }

    public function testNullHostUsesDefault(): void
    {
        $this->manager->acquireLock(null, 'manual');

        self::assertTrue($this->manager->isLocked());
    }

    private function activeLockReason(): ?string
    {
        return $this->manager->getActiveLock('test.example.com')['reason'] ?? null;
    }
}
