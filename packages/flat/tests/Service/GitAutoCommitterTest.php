<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Service;

use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\Service\FlatLockManager;
use Pushword\Flat\Service\GitAutoCommitter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[Group('integration')]
final class GitAutoCommitterTest extends KernelTestCase
{
    private const string DEFAULT_HOST = 'localhost.dev';

    private const string OTHER_HOST = 'admin-block-editor.test';

    private string $tempDir;

    private Filesystem $fs;

    #[Override]
    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->tempDir = sys_get_temp_dir().'/git-auto-commit-test-'.uniqid();
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach ([null, self::DEFAULT_HOST, self::OTHER_HOST] as $host) {
            $this->lockManager()->releaseLock($host);
        }

        if (is_dir($this->tempDir)) {
            $this->fs->remove($this->tempDir);
        }

        parent::tearDown();
    }

    public function testSkipsWhenDisabled(): void
    {
        $committer = $this->createCommitter(false);

        self::assertFalse($committer->isEnabled());
        self::assertFalse($committer->commit($this->tempDir, 'test'));
    }

    public function testSkipsWhenNoGitRepo(): void
    {
        $committer = $this->createCommitter(true);

        self::assertFalse($committer->commit($this->tempDir, 'test'));
    }

    public function testSkipsWhenNoChanges(): void
    {
        $this->initGitRepo();

        $committer = $this->createCommitter(true);

        self::assertFalse($committer->commit($this->tempDir, 'test'));
    }

    public function testCommitsWhenChangesExist(): void
    {
        $this->initGitRepo();

        // Create a new file
        file_put_contents($this->tempDir.'/new-page.md', '# Hello');

        $committer = $this->createCommitter(true);
        $result = $committer->commit($this->tempDir, 'Auto-commit: test');

        self::assertTrue($result);

        // Verify commit was made
        $logOutput = shell_exec('git -C '.escapeshellarg($this->tempDir).' log --oneline -1');
        self::assertStringContainsString('Auto-commit: test', (string) $logOutput);
    }

    public function testDetectsGitRepoInParentDir(): void
    {
        $this->initGitRepo();

        $subDir = $this->tempDir.'/subdir';
        mkdir($subDir, 0755, true);
        file_put_contents($subDir.'/test.md', '# Test');

        $committer = $this->createCommitter(true);
        $result = $committer->commit($subDir, 'Auto-commit: subdir test');

        self::assertTrue($result);
    }

    /** Whatever the state git knows them in: modified, staged or not yet added. */
    #[TestWith([FlatLockManager::LOCK_TYPE_MANUAL])]
    #[TestWith([FlatLockManager::LOCK_TYPE_WEBHOOK])]
    public function testTheFilesOfALockedSiteStayOutOfTheCommit(string $lockType): void
    {
        $committer = $this->createContentRepository();
        $this->lockManager()->acquireLock(self::OTHER_HOST, $lockType);
        $this->fs->dumpFile($this->contentDir().'/media.csv', 'exported');
        $this->fs->dumpFile($this->contentDir(self::DEFAULT_HOST).'/page.md', 'exported');
        $this->fs->dumpFile($this->contentDir(self::OTHER_HOST).'/page.md', 'being written');
        $this->fs->dumpFile($this->contentDir(self::OTHER_HOST).'/new.md', 'being written');
        $this->fs->dumpFile($this->contentDir(self::OTHER_HOST).'/staged.md', 'being written');
        $this->git('add', self::OTHER_HOST.'/staged.md');

        self::assertTrue($committer->commitIfChanges());

        self::assertSame([self::DEFAULT_HOST.'/page.md', 'media.csv'], $this->pushedFiles());
        self::assertStringEqualsFile($this->contentDir(self::OTHER_HOST).'/page.md', 'being written');
        // Pushed: that git refuses to pull over a draft is no failure.
        self::assertTrue($committer->getHistory()[0]['success']);

        $this->lockManager()->releaseLock(self::OTHER_HOST);

        self::assertTrue($committer->commitIfChanges());
        self::assertSame(
            [self::OTHER_HOST.'/new.md', self::OTHER_HOST.'/page.md', self::OTHER_HOST.'/staged.md'],
            $this->pushedFiles(),
        );
    }

    /** Git refuses to pull over a draft, and to push what is behind. */
    public function testACommitTheRemoteRefusedGoesWithTheNextOne(): void
    {
        $committer = $this->createContentRepository();
        new Process(['git', 'clone', $this->tempDir.'/remote.git', $this->tempDir.'/clone'])->mustRun();
        $this->git('-C', $this->tempDir.'/clone', '-c', 'user.email=test@test.com', '-c', 'user.name=Test', 'commit', '--allow-empty', '-m', 'from elsewhere');
        $this->git('-C', $this->tempDir.'/clone', 'push');
        $this->lockManager()->acquireLock(self::OTHER_HOST);
        $this->fs->dumpFile($this->contentDir(self::DEFAULT_HOST).'/page.md', 'exported');
        $this->fs->dumpFile($this->contentDir(self::OTHER_HOST).'/page.md', 'being written');

        self::assertTrue($committer->commitIfChanges());
        self::assertFalse($committer->getHistory()[0]['success']);
        self::assertStringEqualsFile($this->contentDir(self::OTHER_HOST).'/page.md', 'being written');

        $this->lockManager()->releaseLock(self::OTHER_HOST);

        self::assertTrue($committer->commitIfChanges());
        self::assertTrue($committer->getHistory()[0]['success']);
        self::assertSame('', $this->git('log', '@{upstream}..HEAD'));
        self::assertSame('exported', $this->git('show', '@{upstream}:'.self::DEFAULT_HOST.'/page.md'));
    }

    public function testNothingIsCommittedWhenOnlyALockedSiteChanged(): void
    {
        $committer = $this->createContentRepository();
        $this->lockManager()->acquireLock(self::OTHER_HOST);
        $this->fs->dumpFile($this->contentDir(self::OTHER_HOST).'/page.md', 'being written');

        self::assertFalse($committer->commitIfChanges());
        self::assertSame([], $committer->getHistory());
    }

    /** Taken while the export runs, it also covers what the sites share. */
    public function testNothingIsCommittedUnderALockTakenWithoutAHost(): void
    {
        $committer = $this->createContentRepository();
        $this->lockManager()->acquireWebhookLock(null, 'Deploy');
        $this->fs->dumpFile($this->contentDir().'/media.csv', 'being written');

        self::assertFalse($committer->commitIfChanges());
        self::assertSame([], $committer->getHistory());
    }

    /** They are exported with the default site, so they wait with it. */
    public function testTheGlobalSnippetsWaitForTheLockOfTheDefaultSite(): void
    {
        $committer = $this->createContentRepository();
        $snippet = $this->contentDir().'/pw-snippets/footer.md';
        $this->fs->dumpFile($snippet, 'being written');
        $this->fs->dumpFile($this->contentDir(self::OTHER_HOST).'/page.md', 'exported');
        $this->lockManager()->acquireLock(self::DEFAULT_HOST);

        self::assertTrue($committer->commitIfChanges());
        self::assertSame([self::OTHER_HOST.'/page.md'], $this->pushedFiles());

        $this->lockManager()->releaseLock(self::DEFAULT_HOST);
        $this->lockManager()->acquireLock(self::OTHER_HOST);

        self::assertTrue($committer->commitIfChanges());
        self::assertSame(['pw-snippets/footer.md'], $this->pushedFiles());
    }

    /** The lock put when a file changes holds nothing: it only warns the editors. */
    public function testAnAutoLockLeavesNothingOut(): void
    {
        $committer = $this->createContentRepository();
        $this->lockManager()->acquireLock(self::OTHER_HOST, 'flatFilesModified');
        $this->fs->dumpFile($this->contentDir(self::OTHER_HOST).'/page.md', 'exported');

        self::assertTrue($committer->commitIfChanges());
        self::assertSame([self::OTHER_HOST.'/page.md'], $this->pushedFiles());
    }

    /** Git fails on a path outside the repository, even to leave it out. */
    public function testALockedSiteKeptOutsideTheRepositoryPreventsNothing(): void
    {
        $committer = $this->createContentRepository();
        self::getContainer()->get(SiteRegistry::class)->get(self::OTHER_HOST)
            ->setCustomProperty('flat_content_dir', $this->tempDir.'/content-elsewhere');
        $this->lockManager()->acquireLock(self::OTHER_HOST);
        $this->fs->dumpFile($this->contentDir(self::DEFAULT_HOST).'/page.md', 'exported');

        self::assertTrue($committer->commitIfChanges());
        self::assertSame([self::DEFAULT_HOST.'/page.md'], $this->pushedFiles());
    }

    /** A single site may keep its files at the root: leaving them out leaves nothing. */
    public function testNothingIsCommittedWhenALockedSiteHoldsTheWholeRepository(): void
    {
        $committer = $this->createContentRepository();
        self::getContainer()->get(SiteRegistry::class)->get(self::DEFAULT_HOST)
            ->setCustomProperty('flat_content_dir', $this->contentDir());
        $this->lockManager()->acquireLock(self::DEFAULT_HOST);
        $this->fs->dumpFile($this->contentDir().'/media.csv', 'being written');

        self::assertFalse($committer->commitIfChanges());
        self::assertSame([], $committer->getHistory());
    }

    /** Git fails on an ignored directory too. */
    public function testALockedSiteTheRepositoryIgnoresPreventsNothing(): void
    {
        $committer = $this->createContentRepository();
        $this->git('rm', '-r', '--cached', self::OTHER_HOST);
        $this->fs->dumpFile($this->contentDir().'/.gitignore', '/'.self::OTHER_HOST.'/');
        self::assertTrue($committer->commitIfChanges());

        $this->lockManager()->acquireLock(self::OTHER_HOST);
        $this->fs->dumpFile($this->contentDir(self::DEFAULT_HOST).'/page.md', 'exported');

        self::assertTrue($committer->commitIfChanges());
        self::assertSame([self::DEFAULT_HOST.'/page.md'], $this->pushedFiles());
    }

    /** A content directory holding one page per site, cloned from a bare repository. */
    private function createContentRepository(): GitAutoCommitter
    {
        self::bootKernel();
        $sites = self::getContainer()->get(SiteRegistry::class);
        foreach ([self::DEFAULT_HOST, self::OTHER_HOST] as $host) {
            $sites->get($host)->setCustomProperty('flat_content_dir', $this->contentDir('_host_'));
            $this->fs->dumpFile($this->contentDir($host).'/page.md', 'published');
        }

        new Process(['git', 'init', '--bare', $this->tempDir.'/remote.git'])->mustRun();
        $this->git('init');
        $this->git('config', 'user.email', 'test@test.com');
        $this->git('config', 'user.name', 'Test');
        $this->git('config', 'push.autoSetupRemote', 'true');
        $this->git('remote', 'add', 'origin', $this->tempDir.'/remote.git');
        $this->git('add', '.');
        $this->git('commit', '-m', 'init');
        $this->git('push');

        return new GitAutoCommitter(true, new FlatFileContentDirFinder($sites), $this->lockManager(), $sites, new NullLogger(), $this->tempDir);
    }

    private function contentDir(string $host = ''): string
    {
        return rtrim($this->tempDir.'/content/'.$host, '/');
    }

    private function lockManager(): FlatLockManager
    {
        return self::getContainer()->get(FlatLockManager::class);
    }

    /** @return string[] the files of the last commit the remote received */
    private function pushedFiles(): array
    {
        return explode("\n", trim($this->git('show', '--name-only', '--format=', '@{upstream}')));
    }

    private function git(string ...$args): string
    {
        return new Process(['git', '-C', $this->contentDir(), ...$args])->mustRun()->getOutput();
    }

    private function createCommitter(bool $enabled): GitAutoCommitter
    {
        self::bootKernel();
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);

        return new GitAutoCommitter($enabled, $contentDirFinder, $this->lockManager(), self::getContainer()->get(SiteRegistry::class), new NullLogger(), sys_get_temp_dir());
    }

    private function initGitRepo(): void
    {
        exec('git -C '.escapeshellarg($this->tempDir).' init 2>&1');
        exec('git -C '.escapeshellarg($this->tempDir).' config user.email "test@test.com" 2>&1');
        exec('git -C '.escapeshellarg($this->tempDir).' config user.name "Test" 2>&1');
        // Create initial commit so the repo isn't empty
        file_put_contents($this->tempDir.'/.gitkeep', '');
        exec('git -C '.escapeshellarg($this->tempDir).' add -A 2>&1');
        exec('git -C '.escapeshellarg($this->tempDir).' commit -m "init" 2>&1');
    }
}
