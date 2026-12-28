<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Command;

use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Service\BackgroundProcessManager;
use Pushword\Flat\Service\DeferredExportProcessor;
use Pushword\Flat\Service\FlatLockManager;
use Pushword\Flat\Tests\OwnVarDirTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[Group('integration')]
final class ConsumePendingTest extends KernelTestCase
{
    use OwnVarDirTrait;

    private Application $application;

    #[Override]
    protected function setUp(): void
    {
        $this->useOwnVarDir();
        $kernel = self::bootKernel();
        $this->application = new Application($kernel);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreSharedVarDir();
    }

    public function testConsumePendingWithNoFlagDoesNothing(): void
    {
        $command = $this->application->find('pw:flat:sync');
        $tester = new CommandTester($command);

        // Ensure no pending flag exists
        $processor = self::getContainer()->get(DeferredExportProcessor::class);
        $processor->clearPendingFlag();

        $tester->execute(['--consume-pending' => true, '--format' => 'text']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('No pending export flag found', $tester->getDisplay());
    }

    public function testConsumePendingReadsFlagAndRunsExport(): void
    {
        $command = $this->application->find('pw:flat:sync');
        $tester = new CommandTester($command);

        // Write a pending flag manually
        $processor = self::getContainer()->get(DeferredExportProcessor::class);
        $flagPath = $processor->getPendingFlagPath();
        $flagDir = \dirname($flagPath);
        if (! is_dir($flagDir)) {
            mkdir($flagDir, 0o755, true);
        }

        file_put_contents($flagPath, json_encode([
            'entityTypes' => ['page'],
            'hosts' => [],
        ]));

        $tester->execute(['--consume-pending' => true, '--format' => 'text']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Consuming pending export', $tester->getDisplay());

        // Flag should be cleared after consumption
        self::assertNull($processor->readPendingFlag());
    }

    public function testConsumePendingAgentEmitsSingleJsonLine(): void
    {
        $command = $this->application->find('pw:flat:sync');
        $tester = new CommandTester($command);

        $processor = self::getContainer()->get(DeferredExportProcessor::class);
        $flagPath = $processor->getPendingFlagPath();
        $flagDir = \dirname($flagPath);
        if (! is_dir($flagDir)) {
            mkdir($flagDir, 0o755, true);
        }

        file_put_contents($flagPath, json_encode([
            'entityTypes' => ['page'],
            'hosts' => [],
        ]));

        $tester->execute(['--consume-pending' => true, '--format' => 'agent']);

        self::assertSame(0, $tester->getStatusCode());

        // The nested export must stay silent: exactly one JSON line, no human noise.
        $output = trim($tester->getDisplay());
        self::assertStringNotContainsString("\n", $output);
        self::assertStringNotContainsString('Consuming pending export', $output);
        self::assertStringNotContainsString('PID:', $output);

        $decoded = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('pw:flat:sync', $decoded['tool']);
        self::assertSame('consume-pending', $decoded['mode']);
    }

    /** Cleared before the refused export, the flag took the saves made just before the lock with it. */
    public function testAWebhookLockLeavesThePendingExportForLater(): void
    {
        $processor = self::getContainer()->get(DeferredExportProcessor::class);
        new Filesystem()->dumpFile($processor->getPendingFlagPath(), (string) json_encode([
            'entityTypes' => ['page'],
            'hosts' => ['localhost.dev'],
        ]));
        $lockManager = self::getContainer()->get(FlatLockManager::class);
        $lockManager->acquireWebhookLock(null, 'Deploy', userEmail: 'ci@example.tld');

        $tester = new CommandTester($this->application->find('pw:flat:sync'));

        try {
            $tester->execute(['--consume-pending' => true, '--format' => 'text']);

            self::assertSame(1, $tester->getStatusCode());
            self::assertStringContainsString('Export postponed: lock active.', $tester->getDisplay());
            self::assertStringContainsString('Locked by: ci@example.tld | Reason: Deploy | Remaining: 3', $tester->getDisplay());
            self::assertSame(['localhost.dev'], $processor->readPendingFlag()['hosts'] ?? null);
        } finally {
            $lockManager->releaseLock();
            $processor->clearPendingFlag();
        }
    }

    /**
     * The export is forced: under a manual lock, it would write over the files being edited.
     *
     * @param string[] $pendingHosts
     */
    #[TestWith([[], FlatLockManager::LOCK_TYPE_WEBHOOK])]
    #[TestWith([['localhost.dev', 'admin-block-editor.test'], FlatLockManager::LOCK_TYPE_MANUAL])]
    public function testOnlyTheExportOfALockedSiteWaits(array $pendingHosts, string $lockType): void
    {
        $processor = self::getContainer()->get(DeferredExportProcessor::class);
        new Filesystem()->dumpFile($processor->getPendingFlagPath(), (string) json_encode([
            'entityTypes' => ['page'],
            'hosts' => $pendingHosts,
        ]));
        $lockManager = self::getContainer()->get(FlatLockManager::class);
        $lockManager->acquireLock('localhost.dev', $lockType);

        $tester = new CommandTester($this->application->find('pw:flat:sync'));

        try {
            $tester->execute(['--consume-pending' => true, '--format' => 'agent']);

            $summary = json_decode($tester->getDisplay(), true);
            self::assertIsArray($summary);
            self::assertSame('passed', $summary['result']);
            self::assertIsArray($summary['hosts']);
            self::assertContains('admin-block-editor.test', $summary['hosts']);
            self::assertNotContains('localhost.dev', $summary['hosts']);
            self::assertSame(['localhost.dev'], $summary['locked_hosts']);

            $pending = $processor->readPendingFlag();
            self::assertSame(['localhost.dev'], $pending['hosts'] ?? null);
            self::assertSame(['page'], $pending['entityTypes']);
        } finally {
            $lockManager->releaseLock('localhost.dev');
            $processor->clearPendingFlag();
        }
    }

    public function testTheSiteWhoseExportWaitsIsNamed(): void
    {
        $processor = self::getContainer()->get(DeferredExportProcessor::class);
        new Filesystem()->dumpFile($processor->getPendingFlagPath(), (string) json_encode([
            'entityTypes' => ['page'],
            'hosts' => ['localhost.dev', 'admin-block-editor.test'],
        ]));
        $lockManager = self::getContainer()->get(FlatLockManager::class);
        $lockManager->acquireManualLock('localhost.dev', 'Migration');

        $tester = new CommandTester($this->application->find('pw:flat:sync'));

        try {
            $tester->execute(['--consume-pending' => true, '--format' => 'text']);
        } finally {
            $lockManager->releaseLock('localhost.dev');
            $processor->clearPendingFlag();
        }

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('localhost.dev left out, lock active. Locked by: manual | Reason: Migration', $tester->getDisplay());
        self::assertStringNotContainsString('admin-block-editor.test left out', $tester->getDisplay());
    }

    /** Cleared before the export another sync refuses, the flag took the saves with it. */
    #[TestWith(['text', 'Export postponed: localhost.dev, admin-block-editor.test.'])]
    #[TestWith(['agent', '"postponed_hosts":["localhost.dev","admin-block-editor.test"]'])]
    public function testARunningSyncLeavesThePendingExportForLater(string $format, string $expected): void
    {
        $processor = self::getContainer()->get(DeferredExportProcessor::class);
        new Filesystem()->dumpFile($processor->getPendingFlagPath(), (string) json_encode([
            'entityTypes' => ['page'],
            'hosts' => ['localhost.dev', 'admin-block-editor.test'],
        ]));
        $processManager = self::getContainer()->get(BackgroundProcessManager::class);
        $pidFile = $processManager->getPidFilePath('flat-sync');
        $otherSync = new Process(['sleep', '30']);
        $otherSync->start();
        $processManager->registerProcess($pidFile, 'sleep', $otherSync->getPid());

        $tester = new CommandTester($this->application->find('pw:flat:sync'));

        try {
            $tester->execute(['--consume-pending' => true, '--format' => $format]);

            self::assertSame(1, $tester->getStatusCode());
            $pending = $processor->readPendingFlag();
            self::assertSame(['localhost.dev', 'admin-block-editor.test'], $pending['hosts'] ?? null);
            self::assertSame(['page'], $pending['entityTypes']);
            self::assertStringContainsString($expected, $tester->getDisplay());
        } finally {
            $otherSync->stop(0);
            $processManager->unregisterProcess($pidFile);
            $processor->clearPendingFlag();
        }
    }

    /** The site exported before the refusal is done: only the others wait. */
    public function testAWebhookLockTakenDuringTheExportPostponesTheSitesLeft(): void
    {
        $processor = self::getContainer()->get(DeferredExportProcessor::class);
        new Filesystem()->dumpFile($processor->getPendingFlagPath(), (string) json_encode([
            'entityTypes' => ['page'],
            'hosts' => ['localhost.dev', 'admin-block-editor.test'],
        ]));
        $lockManager = self::getContainer()->get(FlatLockManager::class);
        $output = new class($lockManager) extends BufferedOutput {
            public function __construct(private readonly FlatLockManager $lockManager)
            {
                parent::__construct();
            }

            #[Override]
            protected function doWrite(string $message, bool $newline): void
            {
                parent::doWrite($message, $newline);
                if (str_contains($message, 'Sync completed')) {
                    $this->lockManager->acquireWebhookLock('admin-block-editor.test', 'Deploy');
                }
            }
        };

        try {
            $status = $this->application->find('pw:flat:sync')
                ->run(new ArrayInput(['--consume-pending' => true, '--format' => 'text']), $output);

            self::assertSame(1, $status);
            self::assertSame(['admin-block-editor.test'], $processor->readPendingFlag()['hosts'] ?? null);
        } finally {
            $lockManager->releaseLock('admin-block-editor.test');
            $processor->clearPendingFlag();
        }
    }
}
