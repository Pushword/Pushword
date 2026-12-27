<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Command;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Service\BackgroundProcessManager;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\Service\FlatLockManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('integration')]
final class FlatFileWatchCommandTest extends KernelTestCase
{
    public function testWatchRunsAndExitsWithMaxCycles(): void
    {
        $kernel = self::createKernel();
        $application = new Application($kernel);

        /** @var BackgroundProcessManager $processManager */
        $processManager = self::getContainer()->get(BackgroundProcessManager::class);
        $pidFile = $processManager->getPidFilePath('flat-sync');
        @unlink($pidFile);

        $command = $application->find('pw:flat:watch');
        $commandTester = new CommandTester($command);
        $commandTester->execute([
            '--max-cycles' => 2,
            '--interval' => '0.1',
        ]);

        $output = $commandTester->getDisplay();
        self::assertStringContainsString('Watching', $output);
        self::assertSame(0, $commandTester->getStatusCode());
    }

    public function testWatchWithLiveReloadCreatesSignalFile(): void
    {
        $kernel = self::createKernel();
        $application = new Application($kernel);

        /** @var BackgroundProcessManager $processManager */
        $processManager = self::getContainer()->get(BackgroundProcessManager::class);
        $pidFile = $processManager->getPidFilePath('flat-sync');
        @unlink($pidFile);

        $signalFile = $kernel->getProjectDir().'/public/_flat-reload.txt';
        @unlink($signalFile);

        $command = $application->find('pw:flat:watch');
        $commandTester = new CommandTester($command);
        $commandTester->execute([
            '--max-cycles' => 1,
            '--interval' => '0.1',
            '--live-reload' => true,
        ]);

        self::assertFileExists($signalFile);

        @unlink($signalFile);
    }

    /** A lock without a host covers every site: the watcher imported under it all the same. */
    #[TestWith([FlatLockManager::LOCK_TYPE_MANUAL])]
    #[TestWith([FlatLockManager::LOCK_TYPE_WEBHOOK])]
    public function testWatchLeavesTheSitesAloneUnderALockTakenWithoutAHost(string $type): void
    {
        $application = new Application(self::bootKernel());
        $lockManager = self::getContainer()->get(FlatLockManager::class);
        $file = self::getContainer()->get(FlatFileContentDirFinder::class)->get('localhost.dev').'/flat-watch-locked.md';
        file_put_contents($file, 'changed');
        touch($file, time() + 3600);
        $lockManager->acquireLock(null, $type);

        $commandTester = new CommandTester($application->find('pw:flat:watch'));

        try {
            $commandTester->execute(['--max-cycles' => 1]);
        } finally {
            unlink($file);
            $lockManager->releaseLock();
        }

        self::assertStringNotContainsString('Changes detected', $commandTester->getDisplay());
    }
}
