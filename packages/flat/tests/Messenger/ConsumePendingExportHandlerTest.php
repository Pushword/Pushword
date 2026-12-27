<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Messenger;

use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\Messenger\ConsumePendingExportHandler;
use Pushword\Flat\Messenger\ConsumePendingExportMessage;
use Pushword\Flat\Service\DeferredExportProcessor;
use Pushword\Flat\Service\FlatLockManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

#[Group('integration')]
final class ConsumePendingExportHandlerTest extends KernelTestCase
{
    private const string LOCKED_HOST = 'localhost.dev';

    private const string FREE_HOST = 'admin-block-editor.test';

    private Filesystem $filesystem;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->filesystem = new Filesystem();
        // What an earlier test left behind is not the matter here.
        $this->processor()->clearPendingFlag();
        $this->releaseLocks();
    }

    protected function tearDown(): void
    {
        $this->releaseLocks();
        $this->processor()->clearPendingFlag();
        $this->filesystem->remove([$this->draftOf(self::LOCKED_HOST), $this->draftOf(self::FREE_HOST)]);

        parent::tearDown();
    }

    /** The export is forced and deletes the files no page stands for: those being written, first of all. */
    #[TestWith([FlatLockManager::LOCK_TYPE_MANUAL])]
    #[TestWith([FlatLockManager::LOCK_TYPE_WEBHOOK])]
    public function testTheExportOfALockedSiteWaitsForTheLockToEnd(string $lockType): void
    {
        $this->filesystem->dumpFile($this->draftOf(self::LOCKED_HOST), 'being written');
        $this->filesystem->dumpFile($this->draftOf(self::FREE_HOST), 'being written');
        $this->lockManager()->acquireLock(self::LOCKED_HOST, $lockType);

        $this->consume([self::LOCKED_HOST, self::FREE_HOST]);

        self::assertFileExists($this->draftOf(self::LOCKED_HOST));
        self::assertFileDoesNotExist($this->draftOf(self::FREE_HOST));
        $pending = $this->processor()->readPendingFlag();
        self::assertNotNull($pending);
        self::assertSame([self::LOCKED_HOST], $pending['hosts']);
        self::assertSame(['page'], $pending['entityTypes']);
        self::assertGreaterThan(time(), $pending['dispatchAt']);

        $this->lockManager()->releaseLock(self::LOCKED_HOST);
        $this->consume([self::LOCKED_HOST]);

        self::assertFileDoesNotExist($this->draftOf(self::LOCKED_HOST));
        self::assertNull($this->processor()->readPendingFlag());
    }

    /** A flag naming no site, left by a media, stands for all of them. */
    public function testALockTakenWithoutAHostPostponesEverything(): void
    {
        $this->filesystem->dumpFile($this->draftOf(self::FREE_HOST), 'being written');
        $this->lockManager()->acquireWebhookLock(null, 'Deploy');

        $this->consume([]);

        self::assertFileExists($this->draftOf(self::FREE_HOST));
        $hosts = $this->processor()->readPendingFlag()['hosts'] ?? [];
        self::assertContains(self::LOCKED_HOST, $hosts);
        self::assertContains(self::FREE_HOST, $hosts);
    }

    /** The lock put when a file changes holds nothing: it only warns the editors. */
    public function testAnAutoLockPostponesNothing(): void
    {
        $this->lockManager()->acquireLock(self::LOCKED_HOST, 'flatFilesModified');

        $this->consume([self::LOCKED_HOST]);

        self::assertNull($this->processor()->readPendingFlag());
    }

    /** @param string[] $hosts */
    private function consume(array $hosts): void
    {
        $this->filesystem->dumpFile($this->processor()->getPendingFlagPath(), (string) json_encode([
            'entityTypes' => ['page'],
            'hosts' => $hosts,
            'dispatchAt' => time() - 1,
        ]));

        self::getContainer()->get(ConsumePendingExportHandler::class)(new ConsumePendingExportMessage());
    }

    private function draftOf(string $host): string
    {
        return self::getContainer()->get(FlatFileContentDirFinder::class)->get($host).'/flat-deferred-export-draft.md';
    }

    private function processor(): DeferredExportProcessor
    {
        return self::getContainer()->get(DeferredExportProcessor::class);
    }

    private function lockManager(): FlatLockManager
    {
        return self::getContainer()->get(FlatLockManager::class);
    }

    private function releaseLocks(): void
    {
        foreach ([null, self::LOCKED_HOST, self::FREE_HOST] as $host) {
            $this->lockManager()->releaseLock($host);
        }
    }
}
