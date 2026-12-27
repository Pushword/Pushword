<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Command;

use Override;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Service\BackgroundProcessManager;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\Service\FlatLockManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Cache\CacheInterface;

#[Group('integration')]
final class ConcurrentSyncTest extends KernelTestCase
{
    private BackgroundProcessManager $processManager;

    private FlatLockManager $lockManager;

    private Filesystem $filesystem;

    /** Unique host for lock tests to avoid parallel interference. */
    private string $lockTestHost;

    /** @var string[] */
    private array $cleanupFiles = [];

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->lockTestHost = 'concurrent-test-'.getmypid().'.dev';

        /** @var BackgroundProcessManager $processManager */
        $processManager = self::getContainer()->get(BackgroundProcessManager::class);
        $this->processManager = $processManager;

        /** @var FlatLockManager $lockManager */
        $lockManager = self::getContainer()->get(FlatLockManager::class);
        $this->lockManager = $lockManager;

        $this->filesystem = new Filesystem();
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanupFiles as $file) {
            @unlink($file);
        }

        // Release any locks
        $this->lockManager->releaseLock($this->lockTestHost);
        parent::tearDown();
    }

    /**
     * Test PID detection logic directly (not via command, to avoid parallel test interference).
     */
    public function testPidFileDetectsRunningProcess(): void
    {
        // Use a unique PID file path to avoid interfering with other tests
        $pidFile = sys_get_temp_dir().'/pushword-test-concurrent-'.getmypid().'.pid';
        $this->cleanupFiles[] = $pidFile;

        // Use PID 1 (init/systemd) — always running and not the current process
        $alivePid = 1;
        $pidData = json_encode(['pid' => $alivePid, 'startTime' => time(), 'commandPattern' => ''], \JSON_THROW_ON_ERROR);
        $this->filesystem->dumpFile($pidFile, $pidData);

        $info = $this->processManager->getProcessInfo($pidFile);
        self::assertTrue($info['isRunning'], 'Process with PID 1 should be detected as running');
        self::assertSame($alivePid, $info['pid']);
    }

    public function testStaleProcessDetected(): void
    {
        $pidFile = sys_get_temp_dir().'/pushword-test-stale-'.getmypid().'.pid';
        $this->cleanupFiles[] = $pidFile;

        // Dead PID
        $pidData = json_encode(['pid' => 99999999, 'startTime' => time(), 'commandPattern' => ''], \JSON_THROW_ON_ERROR);
        $this->filesystem->dumpFile($pidFile, $pidData);

        // cleanupStaleProcess should remove the file
        $this->processManager->cleanupStaleProcess($pidFile);
        self::assertFileDoesNotExist($pidFile, 'Stale PID file should be cleaned up');
    }

    public function testWebhookLockBlocksSync(): void
    {
        // Test at service level with unique host to avoid parallel test interference
        self::assertFalse($this->lockManager->isWebhookLocked($this->lockTestHost), 'No lock should be active initially');

        // Acquire webhook lock
        $result = $this->lockManager->acquireWebhookLock($this->lockTestHost, 'Testing webhook lock');
        self::assertTrue($result, 'Should successfully acquire webhook lock');
        self::assertTrue($this->lockManager->isWebhookLocked($this->lockTestHost), 'Lock should be active');

        // Verify lock info
        $lockInfo = $this->lockManager->getLockInfo($this->lockTestHost);
        self::assertNotNull($lockInfo);
        self::assertSame('webhook', $lockInfo['lockedBy']);
        self::assertSame('Testing webhook lock', $lockInfo['reason']);
        self::assertGreaterThan(0, $this->lockManager->getRemainingTime($this->lockTestHost));
    }

    public function testAWebhookLockTakenWithoutAHostBlocksTheSyncOfASite(): void
    {
        $this->lockManager->acquireWebhookLock(null, 'Deploy');
        $commandTester = new CommandTester(new Application(self::bootKernel())->find('pw:flat:sync'));

        try {
            $commandTester->execute(['host' => 'localhost.dev', '--format' => 'agent']);
        } finally {
            $this->lockManager->releaseLock();
        }

        self::assertSame(Command::FAILURE, $commandTester->getStatusCode());
        self::assertSame(
            ['tool' => 'pw:flat:sync', 'result' => 'blocked', 'message' => 'webhook lock active'],
            json_decode($commandTester->getDisplay(), true),
        );
    }

    /** Named, the locked site was refused; left unnamed, it was synced with the others. */
    public function testASyncOfEverySiteLeavesOutTheOneUnderAWebhookLock(): void
    {
        $commandTester = new CommandTester(new Application(self::bootKernel())->find('pw:flat:sync'));
        $this->lockManager->acquireWebhookLock('localhost.dev', 'Deploy', userEmail: 'ci@example.tld');
        $this->lockManager->acquireLock('admin-block-editor.test', 'flatFilesModified');
        $cache = self::getContainer()->get(CacheInterface::class);
        $keys = ['flat_changes_localhost_dev', 'flat_changes_admin-block-editor_test'];
        foreach ($keys as $key) {
            $cache->save($cache->getItem($key)->set('before the sync'));
        }

        try {
            $commandTester->execute(['--entity' => 'page', '--mode' => 'export', '--format' => 'text']);
            $output = $commandTester->getDisplay();
            $commandTester->execute(['--entity' => 'page', '--mode' => 'export', '--format' => 'agent']);

            self::assertTrue($this->lockManager->isWebhookLocked('localhost.dev'));
            self::assertFalse($this->lockManager->isLocked('admin-block-editor.test'));
            // Its changes are still to be synced: what was detected is not forgotten.
            self::assertTrue($cache->hasItem($keys[0]));
            self::assertFalse($cache->hasItem($keys[1]));
        } finally {
            $cache->deleteItems($keys);
            $this->lockManager->releaseLock('localhost.dev');
            $this->lockManager->releaseLock('admin-block-editor.test');
        }

        self::assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        self::assertStringNotContainsString('Syncing localhost.dev', $output);
        self::assertStringContainsString('Syncing admin-block-editor.test', $output);
        self::assertStringContainsString('localhost.dev left out, webhook lock active. Locked by: ci@example.tld | Reason: Deploy', $output);

        $summary = json_decode($commandTester->getDisplay(), true);
        self::assertIsArray($summary);
        self::assertSame('passed', $summary['result']);
        self::assertSame(['localhost.dev'], $summary['locked_hosts']);
    }

    public function testASyncOfEverySiteIsBlockedWhenAWebhookLockHoldsEachOfThem(): void
    {
        $commandTester = new CommandTester(new Application(self::bootKernel())->find('pw:flat:sync'));
        $hosts = self::getContainer()->get(SiteRegistry::class)->getHosts();
        foreach ($hosts as $host) {
            $this->lockManager->acquireWebhookLock($host, 'Deploy');
        }

        try {
            $commandTester->execute(['--format' => 'text']);
        } finally {
            array_map($this->lockManager->releaseLock(...), $hosts);
        }

        self::assertSame(Command::FAILURE, $commandTester->getStatusCode());
        self::assertStringContainsString('Sync blocked: webhook lock active.', $commandTester->getDisplay());
        self::assertSame(1, substr_count($commandTester->getDisplay(), 'Locked by: webhook | Reason: Deploy | Remaining: 3'));
    }

    public function testProcessRegistrationAndUnregistration(): void
    {
        // Use a unique PID file path to test register/unregister without racing
        $pidFile = sys_get_temp_dir().'/pushword-test-register-'.getmypid().'.pid';
        $this->cleanupFiles[] = $pidFile;

        $this->processManager->registerProcess($pidFile, 'test-command');
        self::assertFileExists($pidFile, 'PID file should be created after registerProcess');

        $info = $this->processManager->getProcessInfo($pidFile);
        // Current process PID is ignored by isProcessAlive, so isRunning will be false
        self::assertFalse($info['isRunning'], 'Own process should not be considered as "another running process"');

        $this->processManager->unregisterProcess($pidFile);
        self::assertFileDoesNotExist($pidFile, 'PID file should be removed after unregisterProcess');
    }
}
