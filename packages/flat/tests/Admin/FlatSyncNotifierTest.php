<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Admin;

use Override;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\Admin\FlatSyncNotifier;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\Service\FlatChangeDetector;
use Pushword\Flat\Service\FlatLockManager;
use Pushword\Flat\Sync\ConflictResolver;
use Pushword\Flat\Sync\SyncStateManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('integration')]
final class FlatSyncNotifierTest extends KernelTestCase
{
    private const string TEST_HOST = 'localhost.dev';

    /** Unique host for lock tests to avoid parallel test interference. */
    private string $lockTestHost;

    private Session $session;

    private string $contentDir;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->lockTestHost = 'lock-test-'.getmypid().'.dev';

        $request = new Request();
        $this->session = new Session(new MockArraySessionStorage());
        $request->setSession($this->session);

        /** @var RequestStack $requestStack */
        $requestStack = self::getContainer()->get(RequestStack::class);
        $requestStack->push($request);

        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $this->contentDir = $contentDirFinder->get(self::TEST_HOST);

        /** @var FlatChangeDetector $changeDetector */
        $changeDetector = self::getContainer()->get(FlatChangeDetector::class);
        $changeDetector->invalidateCache(self::TEST_HOST);
    }

    protected function tearDown(): void
    {
        $this->unlockedHosts();
        $this->lockManager()->releaseLock($this->lockTestHost);
        // Clean up conflict files
        $conflictFiles = [
            ...(glob($this->contentDir.'/*~conflict-*') ?: []),
            ...(glob($this->contentDir.'/**/*~conflict-*') ?: []),
        ];
        $fs = new Filesystem();
        foreach ($conflictFiles as $file) {
            $fs->remove($file);
        }

        parent::tearDown();
    }

    private function getNotifier(?bool $autoLock = null, ?FlatFileContentDirFinder $contentDirFinder = null): FlatSyncNotifier
    {
        $container = self::getContainer();
        if (null === $autoLock) {
            return $container->get(FlatSyncNotifier::class);
        }

        $contentDirFinder ??= $container->get(FlatFileContentDirFinder::class);
        $apps = $container->get(SiteRegistry::class);
        $stateManager = $container->get(SyncStateManager::class);
        $changeDetector = new FlatChangeDetector($contentDirFinder, $stateManager, $this->lockManager(), new ArrayAdapter(), $apps, autoLockOnChanges: $autoLock);

        return new FlatSyncNotifier(
            $changeDetector,
            $this->lockManager(),
            new ConflictResolver($contentDirFinder, $stateManager),
            $container->get('translator'),
            $container->get(RequestStack::class),
            $apps,
            $contentDirFinder,
        );
    }

    private function lockManager(): FlatLockManager
    {
        return self::getContainer()->get(FlatLockManager::class);
    }

    /** @return string[] every host, once freed from the locks an earlier test of the worker may have left */
    private function unlockedHosts(): array
    {
        $hosts = self::getContainer()->get(SiteRegistry::class)->getHosts();
        foreach ([null, ...$hosts] as $host) {
            $this->lockManager()->releaseLock($host);
        }

        return $hosts;
    }

    private function withAChangedFile(callable $notify): void
    {
        $file = $this->contentDir.'/flat-alert-changed.md';
        file_put_contents($file, 'changed');
        touch($file, time() + 3600);

        try {
            $notify();
        } finally {
            unlink($file);
        }
    }

    public function testNotifyIfLockedAddsWarningFlash(): void
    {
        $this->lockManager()->acquireLock($this->lockTestHost, 'manual');

        $this->getNotifier()->notifyIfLocked($this->lockTestHost);

        $flashes = $this->session->getFlashBag()->get('warning');
        self::assertNotEmpty($flashes);
    }

    public function testNotifyIfLockedDoesNothingWhenNotLocked(): void
    {
        $this->getNotifier()->notifyIfLocked($this->lockTestHost);

        self::assertSame([], $this->session->getFlashBag()->peekAll());
    }

    public function testTheLocksOfSeveralSitesMakeOneWarningNamingThem(): void
    {
        [$first, $second] = $this->unlockedHosts();
        $this->lockManager()->acquireLock($first);
        $this->lockManager()->acquireLock($second);
        $this->getNotifier()->notifyIfLocked();

        self::assertSame(
            [$first.', '.$second.' – Flat editing in progress (manual lock) - Risk of conflict if you save.'],
            $this->session->getFlashBag()->get('warning'),
        );
    }

    /** `pw:flat:lock` without a host wrote a lock no screen ever read. */
    public function testALockTakenWithoutAHostCoversEverySite(): void
    {
        [$first] = $this->unlockedHosts();
        $this->lockManager()->acquireLock(null, 'Migration');
        $this->getNotifier()->notifyIfLocked();

        self::assertSame(
            ['Flat editing in progress (Migration) - Risk of conflict if you save.'],
            $this->session->getFlashBag()->get('warning'),
        );

        $this->lockManager()->acquireLock($first, 'Its own');
        $this->getNotifier()->notifyIfLocked($first);

        self::assertSame(
            [$first.' – Flat editing in progress (Its own) - Risk of conflict if you save.'],
            $this->session->getFlashBag()->get('warning'),
        );
    }

    /** That lock refuses to save: speaking of a risk would be wrong. */
    public function testAWebhookLockSaysThatEditingIsLocked(): void
    {
        $this->lockManager()->acquireWebhookLock($this->lockTestHost, 'Deploy', userEmail: 'ci@example.tld');
        $this->getNotifier()->notifyIfLocked($this->lockTestHost);

        self::assertSame(
            [$this->lockTestHost.' – Content editing locked. Locked by ci@example.tld: Deploy'],
            $this->session->getFlashBag()->get('warning'),
        );
    }

    public function testAWebhookLockTakenWithoutAHostSaysThatEditingIsLockedEverywhere(): void
    {
        [$first] = $this->unlockedHosts();
        $this->lockManager()->acquireLock($first);
        $this->lockManager()->acquireWebhookLock(null, 'Deploy', userEmail: 'ci@example.tld');
        $this->getNotifier()->notifyIfLocked();

        self::assertSame(
            ['Content editing locked. Locked by ci@example.tld: Deploy'],
            $this->session->getFlashBag()->get('warning'),
        );
        self::assertTrue($this->getNotifier()->getStatus(self::TEST_HOST)['isLocked']);
    }

    /** A changed site locks itself: told twice, or only from the next page on, the alert would confuse. */
    public function testAChangeIsToldOnceAndAtOnce(): void
    {
        $this->unlockedHosts();
        $this->withAChangedFile(function (): void {
            $this->getNotifier(autoLock: true)->notifyAll(self::TEST_HOST);
        });

        self::assertSame(
            ['warning' => [self::TEST_HOST.' – Flat editing in progress (Flat files modified) - Risk of conflict if you save.']],
            $this->session->getFlashBag()->all(),
        );
    }

    public function testAChangeRecommendsASyncWhereItLocksNothing(): void
    {
        $this->unlockedHosts();
        $this->withAChangedFile(function (): void {
            $this->getNotifier(autoLock: false)->notifyAll(self::TEST_HOST);
            $this->getNotifier(autoLock: false)->notifyAll(self::TEST_HOST);
        });

        self::assertSame(
            ['info' => [self::TEST_HOST.' – Flat files have been modified. Synchronization recommended.']],
            $this->session->getFlashBag()->all(),
        );
    }

    /** Its missing directory throws: the whole admin would be down. */
    public function testASiteWithoutFlatFilesIsLeftOut(): void
    {
        [$first, $second] = $this->unlockedHosts();
        $this->lockManager()->acquireLock($first);
        $this->lockManager()->acquireLock($second);

        $apps = self::getContainer()->get(SiteRegistry::class);
        $site = $apps->get($second);
        $contentDir = $site->get('flat_content_dir');
        $site->setCustomProperty('flat_content_dir', '');

        try {
            $notifier = $this->getNotifier(autoLock: false, contentDirFinder: new FlatFileContentDirFinder($apps));
            $notifier->notifyAll();
        } finally {
            $site->setCustomProperty('flat_content_dir', $contentDir);
        }

        self::assertSame(
            [$first.' – Flat editing in progress (manual lock) - Risk of conflict if you save.'],
            $this->session->getFlashBag()->get('warning'),
        );
    }

    public function testNotifyIfUnresolvedConflictsAddsErrorFlash(): void
    {
        // Create a conflict file in the content directory
        $conflictFile = $this->contentDir.'/test~conflict-20240101.md';
        file_put_contents($conflictFile, 'conflict content');

        $this->getNotifier()->notifyIfUnresolvedConflicts(self::TEST_HOST);

        self::assertSame(
            [self::TEST_HOST.' – 1 unresolved conflict(s): test~conflict-20240101.md'],
            $this->session->getFlashBag()->get('error'),
        );
    }

    public function testTheConflictsAreAllCountedAndTheFirstOnesNamed(): void
    {
        $names = ['a~conflict-1.md', 'b~conflict-1.md', 'c~conflict-1.md', 'd~conflict-1.md'];
        foreach (\array_slice($names, 0, 3) as $name) {
            file_put_contents($this->contentDir.'/'.$name, 'conflict content');
        }

        $this->getNotifier()->notifyAll();
        file_put_contents($this->contentDir.'/'.$names[3], 'conflict content');
        $this->getNotifier()->notifyAll();

        self::assertSame(
            [
                self::TEST_HOST.' – 3 unresolved conflict(s): a~conflict-1.md, b~conflict-1.md, c~conflict-1.md',
                self::TEST_HOST.' – 4 unresolved conflict(s): a~conflict-1.md, b~conflict-1.md, c~conflict-1.md, …',
            ],
            $this->session->getFlashBag()->get('error'),
        );
    }

    public function testSitesLockedForDifferentReasonsGetAWarningEach(): void
    {
        [$first, $second] = $this->unlockedHosts();
        $this->lockManager()->acquireLock($first, 'Import');
        $this->lockManager()->acquireLock($second, 'Migration');
        $this->getNotifier()->notifyIfLocked();

        self::assertSame(
            [
                $first.' – Flat editing in progress (Import) - Risk of conflict if you save.',
                $second.' – Flat editing in progress (Migration) - Risk of conflict if you save.',
            ],
            $this->session->getFlashBag()->get('warning'),
        );
    }

    public function testTheConflictsOfSeveralSitesMakeOneErrorNamingThem(): void
    {
        [$first, $second] = $this->unlockedHosts();
        $apps = self::getContainer()->get(SiteRegistry::class);
        $site = $apps->get($second);
        $contentDir = $site->get('flat_content_dir');
        $otherDir = sys_get_temp_dir().'/flat-alert-conflicts-'.getmypid();
        $fs = new Filesystem();
        $fs->dumpFile($this->contentDir.'/a~conflict-1.md', 'conflict content');
        $fs->dumpFile($otherDir.'/z~conflict-1.md', 'conflict content');
        $site->setCustomProperty('flat_content_dir', $otherDir);

        try {
            $this->getNotifier(autoLock: false, contentDirFinder: new FlatFileContentDirFinder($apps))->notifyIfUnresolvedConflicts();
        } finally {
            $site->setCustomProperty('flat_content_dir', $contentDir);
            $fs->remove($otherDir);
        }

        self::assertSame(
            [$first.', '.$second.' – 2 unresolved conflict(s): a~conflict-1.md, z~conflict-1.md'],
            $this->session->getFlashBag()->get('error'),
        );
    }

    public function testNotifyIfUnresolvedConflictsDoesNothingWhenNoConflicts(): void
    {
        $this->getNotifier()->notifyIfUnresolvedConflicts(self::TEST_HOST);

        self::assertSame([], $this->session->getFlashBag()->peekAll());
    }

    public function testNotifyAllCallsAllChecks(): void
    {
        $this->lockManager()->acquireLock($this->lockTestHost, 'manual');

        $conflictFile = $this->contentDir.'/test~conflict-20240101.md';
        file_put_contents($conflictFile, 'conflict content');

        // notifyAll uses the same host for both lock and conflict checks
        // Lock check uses lockTestHost; conflict check uses TEST_HOST (for content dir)
        $this->getNotifier()->notifyIfLocked($this->lockTestHost);
        $this->getNotifier()->notifyIfUnresolvedConflicts(self::TEST_HOST);

        self::assertNotEmpty($this->session->getFlashBag()->get('warning'));
        self::assertNotEmpty($this->session->getFlashBag()->get('error'));
    }

    public function testGetStatusReturnsCorrectStructure(): void
    {
        $this->lockManager()->acquireLock($this->lockTestHost, 'manual');

        $conflictFile = $this->contentDir.'/test~conflict-20240101.md';
        file_put_contents($conflictFile, 'conflict content');

        $status = $this->getNotifier()->getStatus($this->lockTestHost);

        self::assertTrue($status['isLocked']);
        // Conflicts use content dir from host - lockTestHost has no content dir, so no conflicts
        // Check conflicts separately for TEST_HOST
        $statusConflicts = $this->getNotifier()->getStatus(self::TEST_HOST);
        self::assertTrue($statusConflicts['hasConflicts']);
        self::assertSame(1, $statusConflicts['conflictCount']);
    }

    public function testReturnsGracefullyWhenNoSession(): void
    {
        /** @var RequestStack $requestStack */
        $requestStack = self::getContainer()->get(RequestStack::class);

        // Pop the request with session and push one without
        $requestStack->pop();
        $requestStack->push(new Request());

        $this->lockManager()->acquireLock($this->lockTestHost, 'manual');

        // Should not throw
        $this->getNotifier()->notifyIfLocked($this->lockTestHost);

        $this->expectNotToPerformAssertions();
    }
}
