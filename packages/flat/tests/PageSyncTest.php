<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests;

use DateTime;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityRepository;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\Service\DeferredExportProcessor;
use Pushword\Flat\Sync\PageSync;
use Pushword\Flat\Sync\SyncStateManager;
use ReflectionMethod;

use function Safe\file_get_contents;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Tests for PageSync covering redirection sync, page deletion, and edge cases.
 */
#[Group('integration')]
final class PageSyncTest extends KernelTestCase
{
    private EntityManager $em;

    /** @var EntityRepository<Page> */
    private EntityRepository $pageRepo;

    private PageSync $pageSync;

    /** @var string[] Files created during the test that should be cleaned up */
    private array $createdFiles = [];

    /** @var string[] Directories created during the test that should be cleaned up */
    private array $createdDirs = [];

    /**
     * @var array<string, array{locale: string, h1: string, mainContent: string}>
     *                                                                            The host's redirections as they stood before the test ran, keyed by slug
     */
    private array $redirections = [];

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->createdFiles = [];
        $this->createdDirs = [];

        /** @var EntityManager $em */
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $this->em = $em;

        $this->pageRepo = $this->em->getRepository(Page::class);

        /** @var PageSync $pageSync */
        $pageSync = self::getContainer()->get(PageSync::class);
        $this->pageSync = $pageSync;

        $this->redirections = $this->readRedirections();
    }

    protected function tearDown(): void
    {
        $this->restoreRedirections();

        foreach ($this->createdFiles as $file) {
            @unlink($file);
        }

        foreach (array_reverse($this->createdDirs) as $dir) {
            @rmdir($dir);
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{locale: string, h1: string, mainContent: string}>
     */
    private function readRedirections(): array
    {
        $redirections = [];
        foreach ($this->pageRepo->findBy(['host' => 'localhost.dev']) as $page) {
            if ($page->hasRedirection()) {
                $redirections[$page->slug] = [
                    'locale' => $page->locale,
                    'h1' => $page->h1,
                    'mainContent' => $page->mainContent,
                ];
            }
        }

        return $redirections;
    }

    /**
     * Importing a redirection.csv deletes every redirection missing from it, and
     * most tests here write a csv holding only the rows they are about. Left
     * alone, the first of them takes the fixtures' own redirections down with it
     * — for the rest of the worker, not just for the rest of this class.
     */
    private function restoreRedirections(): void
    {
        $this->em->clear();

        $restored = false;
        foreach ($this->redirections as $slug => $redirection) {
            if (null !== $this->pageRepo->findOneBy(['slug' => $slug, 'host' => 'localhost.dev'])) {
                continue;
            }

            $page = new Page();
            $page->slug = $slug;
            $page->host = 'localhost.dev';
            $page->locale = $redirection['locale'];
            $page->h1 = $redirection['h1'];
            $page->mainContent = $redirection['mainContent'];
            $this->em->persist($page);
            $restored = true;
        }

        if ($restored) {
            $this->em->flush();
        }
    }

    private function trackFile(string $path): void
    {
        $this->createdFiles[] = $path;
    }

    private function trackDir(string $path): void
    {
        $this->createdDirs[] = $path;
    }

    /**
     * End-to-end regression for the reported bug: hard-deleting a page must
     * remove its flat .md file so a later `--mode=import` cannot resurrect it.
     * Exercises the real chain: EntityManager::remove fires the postRemove
     * listener (which queues a host export), and the export removes the orphan.
     */
    public function testHardDeletedPageRemovesFlatFileEndToEnd(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        /** @var DeferredExportProcessor $deferredExport */
        $deferredExport = self::getContainer()->get(DeferredExportProcessor::class);
        self::assertTrue($deferredExport->isEnabled(), 'Auto-export must be enabled for this end-to-end test');

        $slug = 'hard-delete-e2e-'.uniqid();
        $page = new Page();
        $page->slug = $slug;
        $page->h1 = 'To be deleted';
        $page->host = 'localhost.dev';
        $page->locale = 'en';
        $page->publishedAt = new DateTime();
        $page->mainContent = 'temporary content';

        $this->em->persist($page);
        $this->em->flush();

        // Export so the flat file exists on disk.
        $this->pageSync->export('localhost.dev', true, $contentDir);
        $mdFile = $contentDir.'/'.$slug.'.md';
        $this->trackFile($mdFile);
        self::assertFileExists($mdFile, 'Flat file should exist after export');

        // Hard delete: the postRemove listener must queue a host export.
        $this->em->remove($page);
        $this->em->flush();

        $queuedRemoval = array_filter(
            $deferredExport->getQueue(),
            static fn (array $item): bool => 'remove' === $item['action'] && 'localhost.dev' === $item['host'],
        );
        self::assertNotEmpty($queuedRemoval, 'postRemove should queue a host export on hard delete');

        // The queued export (what consume-pending runs) removes the orphaned file.
        $this->pageSync->export('localhost.dev', true, $contentDir);
        self::assertFileDoesNotExist($mdFile, 'Flat file must be deleted after the page is hard-deleted');
    }

    /**
     * Test 1: Deleting a row from redirection.csv removes the page from DB.
     */
    public function testRedirectionDeletionSync(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a test redirection to delete
        $testRedirection = new Page();
        $testRedirection->slug = 'test-redirection-to-delete';
        $testRedirection->h1 = 'Test Redirection';
        $testRedirection->host = 'localhost.dev';
        $testRedirection->locale = 'en';
        $testRedirection->mainContent = 'Location: https://example.com';

        $this->em->persist($testRedirection);
        $this->em->flush();

        // First export to create redirection.csv
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Verify test redirection exists in DB
        $redirectionPage = $this->pageRepo->findOneBy(['slug' => 'test-redirection-to-delete', 'host' => 'localhost.dev']);
        self::assertNotNull($redirectionPage, 'Test redirection should exist before test');

        // Read the current redirection.csv and remove only our test redirection
        $redirectionCsvPath = $contentDir.'/redirection.csv';
        self::assertFileExists($redirectionCsvPath);
        $csvContent = file_get_contents($redirectionCsvPath);
        $lines = explode("\n", $csvContent);
        $filteredLines = array_filter($lines, static fn (string $line): bool => ! str_contains($line, 'test-redirection-to-delete'));
        file_put_contents($redirectionCsvPath, implode("\n", $filteredLines));

        // Import - should delete the test redirection since it's not in CSV anymore
        $this->pageSync->import('localhost.dev');

        // Verify test redirection was deleted
        $this->em->clear();
        $redirectionPage = $this->pageRepo->findOneBy(['slug' => 'test-redirection-to-delete', 'host' => 'localhost.dev']);
        self::assertNull($redirectionPage, 'Test redirection should be deleted after removing from CSV');

        // Verify other redirections still exist
        $otherRedirection = $this->pageRepo->findOneBy(['slug' => 'pushword', 'host' => 'localhost.dev']);
        self::assertNotNull($otherRedirection, 'Other redirections should not be affected');
    }

    /**
     * Test 2: Adding a new row to redirection.csv creates a new page in DB.
     */
    public function testRedirectionCreationViaCSV(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // First export to get current state
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Verify our new redirection doesn't exist yet
        $newRedirection = $this->pageRepo->findOneBy(['slug' => 'new-redirect-test', 'host' => 'localhost.dev']);
        self::assertNull($newRedirection, 'New redirection should not exist before test');

        // Append a new redirection to the CSV
        $redirectionCsvPath = $contentDir.'/redirection.csv';
        $csvContent = file_get_contents($redirectionCsvPath);
        $csvContent .= "new-redirect-test,https://example.com,302\n";
        file_put_contents($redirectionCsvPath, $csvContent);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify new redirection was created
        $this->em->clear();
        $newRedirection = $this->pageRepo->findOneBy(['slug' => 'new-redirect-test', 'host' => 'localhost.dev']);
        self::assertNotNull($newRedirection, 'New redirection should be created');
        self::assertTrue($newRedirection->hasRedirection(), 'Page should be a redirection');
        self::assertSame('https://example.com', $newRedirection->getRedirectionUrl());
        self::assertSame(302, $newRedirection->getRedirectionCode());

        // Cleanup
        $this->em->remove($newRedirection);
        $this->em->flush();
    }

    /**
     * Test 3: Modifying target/code in redirection.csv updates the DB.
     */
    public function testRedirectionUpdateViaCSV(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Get current redirection
        $redirectionPage = $this->pageRepo->findOneBy(['slug' => 'pushword', 'host' => 'localhost.dev']);
        self::assertNotNull($redirectionPage);
        $originalTarget = $redirectionPage->getRedirectionUrl();

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Modify the redirection CSV - change target and code
        $redirectionCsvPath = $contentDir.'/redirection.csv';
        $csvContent = "slug,target,code\npushword,https://new-target.com,302\n";
        file_put_contents($redirectionCsvPath, $csvContent);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify update
        $this->em->clear();
        $updatedPage = $this->pageRepo->findOneBy(['slug' => 'pushword', 'host' => 'localhost.dev']);
        self::assertNotNull($updatedPage);
        self::assertSame('https://new-target.com', $updatedPage->getRedirectionUrl());
        self::assertSame(302, $updatedPage->getRedirectionCode());

        // Restore original
        $updatedPage->mainContent = 'Location: '.$originalTarget;
        $this->em->flush();
    }

    /**
     * variantOf round-trips as the master slug; customCanonical round-trips as a string.
     */
    public function testVariantOfAndCustomCanonicalRoundTrip(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        $master = new Page();
        $master->slug = 'rt-master';
        $master->h1 = 'RT Master';
        $master->host = 'localhost.dev';
        $master->locale = 'en';
        $master->mainContent = 'Master content';
        $master->publishedAt = new DateTime();
        $master->customCanonical = 'https://example.tld/forced';

        $variant = new Page();
        $variant->slug = 'rt-variant';
        $variant->h1 = 'RT Variant';
        $variant->host = 'localhost.dev';
        $variant->locale = 'en';
        $variant->mainContent = 'Variant content';
        $variant->publishedAt = new DateTime();
        $variant->variantOf = $master;

        $this->em->persist($master);
        $this->em->persist($variant);
        $this->em->flush();

        $this->pageSync->export('localhost.dev', true, $contentDir);

        $masterMd = $contentDir.'/rt-master.md';
        $variantMd = $contentDir.'/rt-variant.md';
        $this->trackFile($masterMd);
        $this->trackFile($variantMd);
        self::assertFileExists($masterMd);
        self::assertFileExists($variantMd);
        self::assertStringContainsString('rt-master', file_get_contents($variantMd), 'variant front matter carries the master slug');
        self::assertStringContainsString('https://example.tld/forced', file_get_contents($masterMd));

        // Drop from DB (variant first to keep the master without variants), then re-import from md.
        $this->em->remove($variant);
        $this->em->flush();
        $this->em->remove($master);
        $this->em->flush();
        $this->em->clear();

        $this->pageSync->import('localhost.dev');
        $this->em->clear();

        $reMaster = $this->pageRepo->findOneBy(['slug' => 'rt-master', 'host' => 'localhost.dev']);
        $reVariant = $this->pageRepo->findOneBy(['slug' => 'rt-variant', 'host' => 'localhost.dev']);

        try {
            self::assertNotNull($reMaster);
            self::assertNotNull($reVariant);
            self::assertSame('https://example.tld/forced', $reMaster->customCanonical);
            self::assertTrue($reVariant->isVariant());
            self::assertSame('rt-master', $reVariant->variantOf?->slug);
        } finally {
            if (null !== $reVariant) {
                $this->em->remove($reVariant);
                $this->em->flush();
            }

            if (null !== $reMaster) {
                $this->em->remove($reMaster);
                $this->em->flush();
            }
        }
    }

    /**
     * Test 4: Deleting a .md file removes the page from DB.
     */
    public function testPageDeletionSync(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a temporary page
        $tempPage = new Page();
        $tempPage->slug = 'temp-page-for-deletion-test';
        $tempPage->h1 = 'Temporary Page';
        $tempPage->host = 'localhost.dev';
        $tempPage->locale = 'en';
        $tempPage->mainContent = 'Temporary content';
        $tempPage->publishedAt = new DateTime();

        $this->em->persist($tempPage);
        $this->em->flush();

        // Export to create .md file
        $this->pageSync->export('localhost.dev', true, $contentDir);

        $mdFilePath = $contentDir.'/temp-page-for-deletion-test.md';
        self::assertFileExists($mdFilePath, 'MD file should be created after export');

        // Delete the .md file; without any redirection either, the other files tell it is gone
        unlink($mdFilePath);
        $redirections = file_get_contents($contentDir.'/redirection.csv');
        unlink($contentDir.'/redirection.csv');

        // Import
        $this->pageSync->import('localhost.dev');
        file_put_contents($contentDir.'/redirection.csv', $redirections);

        // Verify page was deleted
        $this->em->clear();
        $deletedPage = $this->pageRepo->findOneBy(['slug' => 'temp-page-for-deletion-test', 'host' => 'localhost.dev']);
        self::assertNull($deletedPage, 'Page should be deleted when .md file is removed');
    }

    /** No file mirrors them yet: nobody removed them, even if another file was edited meanwhile. */
    public function testPagesCreatedSinceTheLastSyncSurviveAnImport(): void
    {
        $contentDir = self::getContainer()->get(FlatFileContentDirFinder::class)->get('localhost.dev');
        $this->pageSync->export('localhost.dev', true);
        $stateManager = self::getContainer()->get(SyncStateManager::class);
        $startedAt = time();
        new ReflectionMethod($stateManager, 'saveState')->invoke($stateManager, ['page' => $startedAt - 1], 'localhost.dev');
        $created = ['new-in-admin' => 'New content', 'new-redirection-in-admin' => 'Location: /pushword 302'];
        foreach ($created as $slug => $mainContent) {
            $page = new Page();
            $page->slug = $slug;
            $page->host = 'localhost.dev';
            $page->locale = 'en';
            $page->h1 = 'Created in the admin';
            $page->mainContent = $mainContent;
            $this->em->persist($page);
        }

        $this->em->flush();
        file_put_contents($contentDir.'/new-by-hand.md', "---\nh1: By hand\n---\n\nContent");

        $this->pageSync->import('localhost.dev');

        self::assertSame(0, $this->pageSync->getDeletedCount());
        self::assertGreaterThanOrEqual($startedAt, $stateManager->getLastSyncTime('page', 'localhost.dev'));
        self::assertStringContainsString('New content', file_get_contents($contentDir.'/new-in-admin.md'));
        self::assertStringContainsString('new-redirection-in-admin,/pushword,302', file_get_contents($contentDir.'/redirection.csv'));

        // Forced, the import mirrors the files: the page goes with its own.
        unlink($contentDir.'/new-in-admin.md');
        unlink($contentDir.'/new-by-hand.md');
        $this->pageSync->import('localhost.dev', force: true);
        self::assertSame(2, $this->pageSync->getDeletedCount());

        $redirection = $this->pageRepo->findOneBy(['slug' => 'new-redirection-in-admin']);
        self::assertInstanceOf(Page::class, $redirection);
        $this->em->remove($redirection);
        $this->em->flush();
        $this->pageSync->export('localhost.dev', true);
    }

    /** Its first file, written for the page just created, had the next import delete all the others. */
    public function testAHostWithoutAnyFileKeepsItsPages(): void
    {
        $host = 'admin-block-editor.test';
        $contentDir = self::getContainer()->get(FlatFileContentDirFinder::class)->get($host);
        $filesystem = new Filesystem();
        $filesystem->remove($contentDir);
        $filesystem->mkdir($contentDir);
        $stateManager = self::getContainer()->get(SyncStateManager::class);
        new ReflectionMethod($stateManager, 'saveState')->invoke($stateManager, ['page' => time() - 60], $host);
        $page = new Page();
        $page->slug = 'new-in-admin';
        $page->host = $host;
        $page->locale = 'en';
        $page->h1 = 'Created in the admin';
        $page->mainContent = 'Location: /elsewhere 302';
        $this->em->persist($page);
        $this->em->flush();
        $slugs = array_map(static fn (Page $page): string => $page->slug, $this->pageRepo->findByHost($host));
        self::assertGreaterThan(1, \count($slugs));

        try {
            $this->pageSync->import($host);
            $this->pageSync->import($host);

            self::assertSame($slugs, array_map(static fn (Page $page): string => $page->slug, $this->pageRepo->findByHost($host)));
            self::assertFileDoesNotExist($contentDir.'/redirection.csv');
        } finally {
            $filesystem->remove($contentDir.'/redirection.csv');
            $this->em->remove($page);
            $this->em->flush();
        }
    }

    /** Without any page file, redirection.csv alone still mirrors the host. */
    public function testAHostOfRedirectionsAloneDeletesThePagesItNoLongerLists(): void
    {
        $host = 'admin-block-editor.test';
        $contentDir = self::getContainer()->get(FlatFileContentDirFinder::class)->get($host);
        $filesystem = new Filesystem();
        $filesystem->remove($contentDir);
        $filesystem->mkdir($contentDir);
        file_put_contents($contentDir.'/redirection.csv', "slug,target,code\nlisted-redirection,/elsewhere,302\n");
        // The fixtures, created since then, are kept
        $stateManager = self::getContainer()->get(SyncStateManager::class);
        new ReflectionMethod($stateManager, 'saveState')->invoke($stateManager, ['page' => strtotime('2001-01-01')], $host);
        $page = new Page();
        $page->slug = 'no-longer-listed';
        $page->host = $host;
        $page->locale = 'en';
        $page->createdAt = new DateTime('2000-01-01');
        $this->em->persist($page);
        $this->em->flush();

        try {
            $this->pageSync->import($host);

            self::assertSame(1, $this->pageSync->getDeletedCount());
            self::assertNull($this->pageRepo->findOneBy(['slug' => 'no-longer-listed', 'host' => $host]));
        } finally {
            $filesystem->remove($contentDir);
            $filesystem->mkdir($contentDir);
            $redirection = $this->pageRepo->findOneBy(['slug' => 'listed-redirection', 'host' => $host]);
            if (null !== $redirection) {
                $this->em->remove($redirection);
                $this->em->flush();
            }
        }
    }

    /**
     * Test 5: Backup files (*.md~) should be ignored during import.
     */
    public function testBackupFilesIgnored(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Export first
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Create a backup file that should be ignored
        $backupContent = <<<'MD'
---
h1: Backup File Should Be Ignored
slug: backup-file-test
---

This is a backup file content.
MD;
        file_put_contents($contentDir.'/backup-test.md~', $backupContent);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify backup file was NOT imported as a page
        $this->em->clear();
        $backupPage = $this->pageRepo->findOneBy(['slug' => 'backup-file-test', 'host' => 'localhost.dev']);
        self::assertNull($backupPage, 'Backup file should not be imported as a page');

        // Also check for the raw filename as slug (in case slug extraction failed)
        $backupPage2 = $this->pageRepo->findOneBy(['slug' => 'backup-test.md~', 'host' => 'localhost.dev']);
        self::assertNull($backupPage2, 'Backup file should not create page with raw filename');

        // Cleanup
        $this->trackFile($contentDir.'/backup-test.md~');
    }

    /**
     * Markdown files under the pw-snippets/ directory belong to SnippetSync and
     * must never be picked up as pages by the recursive page importer.
     */
    public function testSnippetsDirectoryIsNotImportedAsPages(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        $snippetsDir = $contentDir.'/pw-snippets';
        if (! is_dir($snippetsDir)) {
            mkdir($snippetsDir, 0o755, true);
            $this->trackDir($snippetsDir);
        }

        $snippetFile = $snippetsDir.'/page-sync-isolation.md';
        file_put_contents($snippetFile, "---\nname: Isolation\n---\n\nbody\n");
        $this->trackFile($snippetFile);

        $this->pageSync->import('localhost.dev');

        $this->em->clear();
        self::assertNull(
            $this->pageRepo->findOneBy(['slug' => 'pw-snippets/page-sync-isolation', 'host' => 'localhost.dev']),
            'A file under pw-snippets/ must not become a page (relative path slug)',
        );
        self::assertNull(
            $this->pageRepo->findOneBy(['slug' => 'page-sync-isolation', 'host' => 'localhost.dev']),
            'A file under pw-snippets/ must not become a page (basename slug)',
        );
    }

    /**
     * Test 6: Editing index.csv has no effect on import.
     */
    public function testIndexCsvIsReadOnly(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Export to create index.csv
        $this->pageSync->export('localhost.dev', true, $contentDir);

        $indexCsvPath = $contentDir.'/index.csv';
        self::assertFileExists($indexCsvPath);

        // Get current homepage state
        $homepage = $this->pageRepo->findOneBy(['slug' => 'homepage', 'host' => 'localhost.dev', 'locale' => 'en']);
        self::assertNotNull($homepage);
        $originalH1 = $homepage->h1;

        // Modify index.csv to change homepage h1 (this should be ignored)
        $modifiedCsv = "id,slug,h1,publishedAt,locale,parentPage,tags\n";
        $modifiedCsv .= $homepage->id.',homepage,MODIFIED H1 FROM INDEX CSV,2024-01-01 00:00,en,,
';
        file_put_contents($indexCsvPath, $modifiedCsv);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify homepage h1 was NOT changed (index.csv is read-only)
        $this->em->clear();
        $homepage = $this->pageRepo->findOneBy(['slug' => 'homepage', 'host' => 'localhost.dev', 'locale' => 'en']);
        self::assertNotNull($homepage);
        self::assertSame($originalH1, $homepage->h1, 'Homepage h1 should NOT be changed by index.csv modifications');
    }

    public function testImportAddsNewPagesToIndexesWithoutDroppingExistingPages(): void
    {
        $contentDir = self::getContainer()->get(FlatFileContentDirFinder::class)->get('localhost.dev');
        foreach (['published' => '2025-01-01 00:00', 'draft' => '2099-01-01 00:00'] as $kind => $publishedAt) {
            $file = $contentDir.'/page-sync-new-'.$kind.'.md';
            file_put_contents($file, "---\nh1: New $kind page\npublishedAt: '$publishedAt'\n---\n\nNew page.\n");
            $this->trackFile($file);
        }

        $this->pageSync->import('localhost.dev');

        $index = file_get_contents($contentDir.'/index.csv');
        $draftIndex = file_get_contents($contentDir.'/index.draft.csv');
        self::assertStringContainsString('page-sync-new-published', $index);
        self::assertStringContainsString('page-sync-new-draft', $draftIndex);
        self::assertStringContainsString('homepage', $index);

        $this->em->clear();
        foreach (['published', 'draft'] as $kind) {
            $page = $this->pageRepo->findOneBy(['slug' => 'page-sync-new-'.$kind, 'host' => 'localhost.dev']);
            self::assertNotNull($page);
            $this->em->remove($page);
        }

        $this->em->flush();
    }

    /**
     * Test 7: Draft pages (unpublished) go to index.draft.csv.
     */
    public function testDraftPagesExportToDraftIndexCsv(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a draft page (publishedAt in future)
        $draftPage = new Page();
        $draftPage->slug = 'draft-page-test';
        $draftPage->h1 = 'Draft Page';
        $draftPage->host = 'localhost.dev';
        $draftPage->locale = 'en';
        $draftPage->mainContent = 'Draft content';
        $draftPage->publishedAt = new DateTime('+1 year');
        // Future date = draft
        $this->em->persist($draftPage);
        $this->em->flush();

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Verify draft is in index.draft.csv, not index.csv
        $indexCsvPath = $contentDir.'/index.csv';
        $draftCsvPath = $contentDir.'/index.draft.csv';

        self::assertFileExists($indexCsvPath);
        self::assertFileExists($draftCsvPath);

        $indexContent = file_get_contents($indexCsvPath);
        $draftContent = file_get_contents($draftCsvPath);

        self::assertStringNotContainsString('draft-page-test', $indexContent, 'Draft should not be in index.csv');
        self::assertStringContainsString('draft-page-test', $draftContent, 'Draft should be in index.draft.csv');

        // Cleanup
        $this->em->remove($draftPage);
        $this->em->flush();
        $this->trackFile($contentDir.'/draft-page-test.md');
    }

    /**
     * Test 8: Multi-locale index files separation.
     */
    public function testMultiLocaleIndexFiles(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Check for locale-specific index files or default index.csv
        $indexCsvPath = $contentDir.'/index.csv';
        $indexFrCsvPath = $contentDir.'/index.fr.csv';
        $frDirIndexPath = $contentDir.'/fr/index.csv';

        // At minimum, index.csv should exist
        self::assertFileExists($indexCsvPath, 'index.csv should exist');

        // Check French pages are separated (either in index.fr.csv or fr/index.csv)
        file_get_contents($indexCsvPath);

        // The French homepage should NOT be in the main index.csv (it has locale 'fr')
        // It should be in a separate file
        if (file_exists($indexFrCsvPath)) {
            $frContent = file_get_contents($indexFrCsvPath);
            self::assertStringContainsString('homepage', $frContent, 'French homepage should be in index.fr.csv');
        } elseif (file_exists($frDirIndexPath)) {
            $frContent = file_get_contents($frDirIndexPath);
            self::assertStringContainsString('homepage', $frContent, 'French homepage should be in fr/index.csv');
        }
    }

    /**
     * Test 9: Mixed sync - pages from .md and redirections from CSV coexist.
     */
    public function testMixedSync(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Count pages before
        $pagesBefore = $this->pageRepo->findByHost('localhost.dev');
        $countBefore = \count($pagesBefore);

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Verify both .md files and redirection.csv exist
        self::assertFileExists($contentDir.'/homepage.md', 'Homepage .md should exist');
        self::assertFileExists($contentDir.'/redirection.csv', 'redirection.csv should exist');
        self::assertFileDoesNotExist($contentDir.'/pushword.md', 'Redirection should NOT have .md file');

        // Import back
        $this->pageSync->import('localhost.dev');

        // Verify same number of pages
        $this->em->clear();
        $pagesAfter = $this->pageRepo->findByHost('localhost.dev');
        $countAfter = \count($pagesAfter);

        self::assertSame($countBefore, $countAfter, 'Page count should remain the same after export/import cycle');

        // Verify both regular pages and redirections exist
        $homepage = $this->pageRepo->findOneBy(['slug' => 'homepage', 'host' => 'localhost.dev', 'locale' => 'en']);
        $redirection = $this->pageRepo->findOneBy(['slug' => 'pushword', 'host' => 'localhost.dev']);

        self::assertNotNull($homepage, 'Homepage should exist');
        self::assertNotNull($redirection, 'Redirection should exist');
        self::assertFalse($homepage->hasRedirection(), 'Homepage should not be a redirection');
        self::assertTrue($redirection->hasRedirection(), 'Pushword should be a redirection');
    }

    /**
     * Test 10: Empty redirection.csv (only header) doesn't crash and handles correctly.
     */
    public function testEmptyRedirectionCsv(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Export first
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Create empty redirection.csv (only header)
        $redirectionCsvPath = $contentDir.'/redirection.csv';
        file_put_contents($redirectionCsvPath, "slug,target,code\n");

        // This should not throw an exception - if we get here, test passes
        $this->pageSync->import('localhost.dev');

        // Verify import completed without errors by checking pages still exist
        $this->em->clear();
        $homepage = $this->pageRepo->findOneBy(['slug' => 'homepage', 'host' => 'localhost.dev']);
        self::assertNotNull($homepage, 'Pages should still exist after import with empty redirection.csv');
    }

    /**
     * Test 11: Redirection with empty target is skipped.
     */
    public function testRedirectionWithEmptyTargetSkipped(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Export first
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Create redirection.csv with empty target
        $redirectionCsvPath = $contentDir.'/redirection.csv';
        $csvContent = "slug,target,code\n";
        $csvContent .= "empty-target-test,,301\n"; // Empty target
        file_put_contents($redirectionCsvPath, $csvContent);

        // Import - should not crash and should skip the invalid entry
        $this->pageSync->import('localhost.dev');

        // Verify page was NOT created
        $this->em->clear();
        $invalidPage = $this->pageRepo->findOneBy(['slug' => 'empty-target-test', 'host' => 'localhost.dev']);
        self::assertNull($invalidPage, 'Page with empty target should not be created');
    }

    /**
     * Test 12: Locale detection from slug prefix.
     */
    public function testLocaleDetectionFromSlug(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Export first
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Create redirection.csv with locale prefix in slug
        $redirectionCsvPath = $contentDir.'/redirection.csv';
        $csvContent = "id,slug,target,code\n";
        $csvContent .= ",fr/old-french-page,https://example.fr,301\n";
        file_put_contents($redirectionCsvPath, $csvContent);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify page was created with correct locale
        $this->em->clear();
        $frPage = $this->pageRepo->findOneBy(['slug' => 'fr/old-french-page', 'host' => 'localhost.dev']);
        self::assertNotNull($frPage, 'French redirection should be created');
        self::assertSame('fr', $frPage->locale, 'Locale should be detected from slug prefix');

        // Cleanup
        $this->em->remove($frPage);
        $this->em->flush();
    }

    /**
     * Test 13: Null publishedAt exports as "draft" and imports back as null.
     */
    public function testNullPublishedAtRoundTrip(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a page with null publishedAt (true draft)
        $draftPage = new Page();
        $draftPage->slug = 'null-published-at-test';
        $draftPage->h1 = 'Null PublishedAt Test';
        $draftPage->host = 'localhost.dev';
        $draftPage->locale = 'en';
        $draftPage->mainContent = 'Content with null publishedAt';
        $draftPage->publishedAt = null;

        $this->em->persist($draftPage);
        $this->em->flush();

        $pageId = $draftPage->id;

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Verify the .md file contains publishedAt: draft
        $mdFilePath = $contentDir.'/null-published-at-test.md';
        self::assertFileExists($mdFilePath);
        $mdContent = file_get_contents($mdFilePath);
        self::assertStringContainsString('publishedAt: draft', $mdContent, 'Null publishedAt should export as "draft"');

        // Clear entity manager and remove the page
        $this->em->clear();
        $pageToRemove = $this->em->find(Page::class, $pageId);
        self::assertNotNull($pageToRemove);
        $this->em->remove($pageToRemove);
        $this->em->flush();

        // Import - should recreate page with null publishedAt
        $this->pageSync->import('localhost.dev');

        // Verify page was recreated with null publishedAt
        $this->em->clear();
        $importedPage = $this->pageRepo->findOneBy(['slug' => 'null-published-at-test', 'host' => 'localhost.dev']);
        self::assertNotNull($importedPage, 'Page should be recreated after import');
        self::assertNull($importedPage->publishedAt, 'PublishedAt should remain null after round-trip');

        // Cleanup
        $this->em->remove($importedPage);
        $this->em->flush();
        $this->trackFile($mdFilePath);
    }

    /**
     * Test 14: Explicit publishedAt date survives round-trip unchanged.
     */
    public function testExplicitPublishedAtRoundTrip(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        $specificDate = new DateTime('2023-05-15 10:30:00');

        // Create a page with specific publishedAt
        $page = new Page();
        $page->slug = 'explicit-date-test';
        $page->h1 = 'Explicit Date Test';
        $page->host = 'localhost.dev';
        $page->locale = 'en';
        $page->mainContent = 'Content with explicit date';
        $page->publishedAt = $specificDate;

        $this->em->persist($page);
        $this->em->flush();

        $pageId = $page->id;

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Verify the .md file contains the formatted date
        $mdFilePath = $contentDir.'/explicit-date-test.md';
        self::assertFileExists($mdFilePath);
        $mdContent = file_get_contents($mdFilePath);
        self::assertMatchesRegularExpression('/publishedAt: [\'"]?2023-05-15 10:30[\'"]?/', $mdContent, 'Date should be formatted correctly. Content: '.$mdContent);

        // Clear entity manager and remove the page
        $this->em->clear();
        $pageToRemove = $this->em->find(Page::class, $pageId);
        self::assertNotNull($pageToRemove);
        $this->em->remove($pageToRemove);
        $this->em->flush();

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify page was recreated with correct date
        $this->em->clear();
        $importedPage = $this->pageRepo->findOneBy(['slug' => 'explicit-date-test', 'host' => 'localhost.dev']);
        self::assertNotNull($importedPage, 'Page should be recreated after import');
        self::assertNotNull($importedPage->publishedAt, 'PublishedAt should not be null');
        self::assertSame('2023-05-15 10:30', $importedPage->publishedAt->format('Y-m-d H:i'), 'PublishedAt should match original');

        // Cleanup
        $this->em->remove($importedPage);
        $this->em->flush();
        $this->trackFile($mdFilePath);
    }

    /**
     * Test 15: publishedAt exports in exact YAML format 'Y-m-d H:iP'.
     */
    public function testPublishedAtYamlFormat(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a page with specific publishedAt including seconds (which should be truncated)
        $page = new Page();
        $page->slug = 'yaml-format-test';
        $page->h1 = 'YAML Format Test';
        $page->host = 'localhost.dev';
        $page->locale = 'en';
        $page->mainContent = 'Testing YAML format';
        $page->publishedAt = new DateTime('2024-12-25 14:30:45');

        $this->em->persist($page);
        $this->em->flush();

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Read and parse the .md file
        $mdFilePath = $contentDir.'/yaml-format-test.md';
        self::assertFileExists($mdFilePath);
        $mdContent = file_get_contents($mdFilePath);

        // Extract YAML front matter
        $matchCount = preg_match('/^---\n(.+?)\n---/s', $mdContent, $matches);
        self::assertSame(1, $matchCount, 'YAML front matter should exist');

        // No seconds, and the offset of the editorial timezone (the server's by default)
        self::assertStringContainsString("publishedAt: '2024-12-25 14:30+00:00'", $matches[1], 'publishedAt should be in Y-m-d H:iP format with YAML string quoting');
        self::assertStringContainsString(
            'yaml-format-test,"YAML Format Test","2024-12-25 14:30+00:00",en,,',
            file_get_contents($contentDir.'/index.csv'),
            'index.csv should date the page like its file, and leave parentPage empty for a root page',
        );

        // Cleanup
        $this->em->remove($page);
        $this->em->flush();
        $this->trackFile($mdFilePath);
    }

    /**
     * Test 16: Translations export as array of slugs and import back correctly.
     */
    public function testTranslationsExportImportRoundTrip(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create two pages and link them as translations
        $enPage = new Page();
        $enPage->slug = 'translation-test-en';
        $enPage->h1 = 'English Page';
        $enPage->host = 'localhost.dev';
        $enPage->locale = 'en';
        $enPage->mainContent = 'English content';
        $enPage->publishedAt = new DateTime();

        $frPage = new Page();
        $frPage->slug = 'translation-test-fr';
        $frPage->h1 = 'Page française';
        $frPage->host = 'localhost.dev';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Contenu français';
        $frPage->publishedAt = new DateTime();

        $this->em->persist($enPage);
        $this->em->persist($frPage);
        $this->em->flush();

        // Link as translations (bidirectional)
        $enPage->addTranslation($frPage);
        $this->em->flush();

        $enPageId = $enPage->id;
        $frPageId = $frPage->id;

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Verify the .md files contain translations
        $enMdFilePath = $contentDir.'/translation-test-en.md';
        $frMdFilePath = $contentDir.'/translation-test-fr.md';
        self::assertFileExists($enMdFilePath);
        self::assertFileExists($frMdFilePath);

        $enMdContent = file_get_contents($enMdFilePath);
        $frMdContent = file_get_contents($frMdFilePath);

        self::assertStringContainsString('translations:', $enMdContent, 'EN page should have translations key');
        self::assertStringContainsString('translation-test-fr', $enMdContent, 'EN page should reference FR page');
        self::assertStringContainsString('translations:', $frMdContent, 'FR page should have translations key');
        self::assertStringContainsString('translation-test-en', $frMdContent, 'FR page should reference EN page');

        // Clear entity manager and remove the pages
        $this->em->clear();
        $enPageToRemove = $this->em->find(Page::class, $enPageId);
        $frPageToRemove = $this->em->find(Page::class, $frPageId);
        self::assertNotNull($enPageToRemove);
        self::assertNotNull($frPageToRemove);
        $enPageToRemove->removeTranslation($frPageToRemove);
        $this->em->remove($enPageToRemove);
        $this->em->remove($frPageToRemove);
        $this->em->flush();

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify pages were recreated with translations
        $this->em->clear();
        $importedEnPage = $this->pageRepo->findOneBy(['slug' => 'translation-test-en', 'host' => 'localhost.dev']);
        $importedFrPage = $this->pageRepo->findOneBy(['slug' => 'translation-test-fr', 'host' => 'localhost.dev']);
        self::assertNotNull($importedEnPage, 'EN page should be recreated');
        self::assertNotNull($importedFrPage, 'FR page should be recreated');

        // Verify bidirectional translations
        self::assertTrue($importedEnPage->translations->contains($importedFrPage), 'EN should have FR as translation');
        self::assertTrue($importedFrPage->translations->contains($importedEnPage), 'FR should have EN as translation');

        // Cleanup
        $importedEnPage->removeTranslation($importedFrPage);
        $this->em->remove($importedEnPage);
        $this->em->remove($importedFrPage);
        $this->em->flush();
        $this->trackFile($enMdFilePath);
        $this->trackFile($frMdFilePath);
    }

    /**
     * Test 17: Removing a translation from one page's flat file removes it from both sides.
     */
    public function testTranslationRemovalSync(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create three pages linked as translations
        $enPage = new Page();
        $enPage->slug = 'trans-removal-en';
        $enPage->h1 = 'English';
        $enPage->host = 'localhost.dev';
        $enPage->locale = 'en';
        $enPage->mainContent = 'English';
        $enPage->publishedAt = new DateTime();

        $frPage = new Page();
        $frPage->slug = 'trans-removal-fr';
        $frPage->h1 = 'Français';
        $frPage->host = 'localhost.dev';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Français';
        $frPage->publishedAt = new DateTime();

        $dePage = new Page();
        $dePage->slug = 'trans-removal-de';
        $dePage->h1 = 'Deutsch';
        $dePage->host = 'localhost.dev';
        $dePage->locale = 'de';
        $dePage->mainContent = 'Deutsch';
        $dePage->publishedAt = new DateTime();

        $this->em->persist($enPage);
        $this->em->persist($frPage);
        $this->em->persist($dePage);
        $this->em->flush();

        // Link all three as translations
        $enPage->addTranslation($frPage);
        $enPage->addTranslation($dePage);

        $this->em->flush();

        // Verify initial state
        self::assertCount(2, $enPage->translations);
        self::assertCount(2, $frPage->translations);
        self::assertCount(2, $dePage->translations);

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Modify EN page to remove DE translation
        $enMdFilePath = $contentDir.'/trans-removal-en.md';
        $enMdContent = file_get_contents($enMdFilePath);
        // Replace translations to only include FR
        $enMdContent = preg_replace(
            '/translations:\n(  - .+\n)+/',
            "translations:\n  - trans-removal-fr\n",
            $enMdContent
        );
        file_put_contents($enMdFilePath, $enMdContent);

        // Touch the file to ensure it's newer than updatedAt
        touch($enMdFilePath, time() + 10);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify EN no longer has DE as translation
        $this->em->clear();
        $importedEnPage = $this->pageRepo->findOneBy(['slug' => 'trans-removal-en', 'host' => 'localhost.dev']);
        $importedFrPage = $this->pageRepo->findOneBy(['slug' => 'trans-removal-fr', 'host' => 'localhost.dev']);
        $importedDePage = $this->pageRepo->findOneBy(['slug' => 'trans-removal-de', 'host' => 'localhost.dev']);

        self::assertNotNull($importedEnPage);
        self::assertNotNull($importedFrPage);
        self::assertNotNull($importedDePage);

        // EN should only have FR
        self::assertCount(1, $importedEnPage->translations, 'EN should only have 1 translation now');
        self::assertTrue($importedEnPage->translations->contains($importedFrPage), 'EN should still have FR');
        self::assertFalse($importedEnPage->translations->contains($importedDePage), 'EN should no longer have DE');

        // DE should no longer have EN (bidirectional removal)
        self::assertFalse($importedDePage->translations->contains($importedEnPage), 'DE should no longer have EN');

        // Cleanup
        $importedEnPage->removeTranslation($importedFrPage);
        $importedFrPage->removeTranslation($importedDePage);
        $this->em->remove($importedEnPage);
        $this->em->remove($importedFrPage);
        $this->em->remove($importedDePage);
        $this->em->flush();
        $this->trackFile($contentDir.'/trans-removal-en.md');
        $this->trackFile($contentDir.'/trans-removal-fr.md');
        $this->trackFile($contentDir.'/trans-removal-de.md');
    }

    /**
     * Test 18: Removing translations key from flat file does NOT clear translations.
     * Only explicit translations: [] would clear them.
     */
    public function testTranslationsNotClearedWhenKeyRemoved(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create two pages linked as translations
        $enPage = new Page();
        $enPage->slug = 'trans-keep-en';
        $enPage->h1 = 'English';
        $enPage->host = 'localhost.dev';
        $enPage->locale = 'en';
        $enPage->mainContent = 'English';
        $enPage->publishedAt = new DateTime();

        $frPage = new Page();
        $frPage->slug = 'trans-keep-fr';
        $frPage->h1 = 'Français';
        $frPage->host = 'localhost.dev';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Français';
        $frPage->publishedAt = new DateTime();

        $this->em->persist($enPage);
        $this->em->persist($frPage);
        $this->em->flush();

        $enPage->addTranslation($frPage);
        $this->em->flush();

        // Verify initial state
        self::assertCount(1, $enPage->translations);

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Remove translations key from EN page entirely (but FR still has it)
        $enMdFilePath = $contentDir.'/trans-keep-en.md';
        $enMdContent = file_get_contents($enMdFilePath);
        $enMdContent = preg_replace('/translations:\n(  - .+\n)+/', '', $enMdContent);
        file_put_contents($enMdFilePath, $enMdContent);
        touch($enMdFilePath, time() + 10);

        // FR file still lists EN, touch to ensure import
        $frMdFilePath = $contentDir.'/trans-keep-fr.md';
        touch($frMdFilePath, time() + 10);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify translations are KEPT because FR still lists EN (addition takes precedence)
        $this->em->clear();
        $importedEnPage = $this->pageRepo->findOneBy(['slug' => 'trans-keep-en', 'host' => 'localhost.dev']);
        $importedFrPage = $this->pageRepo->findOneBy(['slug' => 'trans-keep-fr', 'host' => 'localhost.dev']);

        self::assertNotNull($importedEnPage);
        self::assertNotNull($importedFrPage);

        // Both should still have the translation because FR added it
        self::assertCount(1, $importedEnPage->translations, 'EN should still have FR (addition takes precedence)');
        self::assertTrue($importedFrPage->translations->contains($importedEnPage), 'FR should still have EN');

        // Cleanup
        $importedEnPage->removeTranslation($importedFrPage);
        $this->em->remove($importedEnPage);
        $this->em->remove($importedFrPage);
        $this->em->flush();
        $this->trackFile($enMdFilePath);
        $this->trackFile($frMdFilePath);
    }

    /**
     * Test 19: Addition takes precedence - if A removes B but B still lists A, they ARE linked.
     */
    public function testTranslationAdditionTakesPrecedence(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create two pages linked as translations
        // Using 'a-' and 'b-' prefixes to control alphabetical order (a comes before b)
        $aPage = new Page();
        $aPage->slug = 'a-trans-precedence';
        $aPage->h1 = 'Page A';
        $aPage->host = 'localhost.dev';
        $aPage->locale = 'en';
        $aPage->mainContent = 'Page A content';
        $aPage->publishedAt = new DateTime();

        $bPage = new Page();
        $bPage->slug = 'b-trans-precedence';
        $bPage->h1 = 'Page B';
        $bPage->host = 'localhost.dev';
        $bPage->locale = 'fr';
        $bPage->mainContent = 'Page B content';
        $bPage->publishedAt = new DateTime();

        $this->em->persist($aPage);
        $this->em->persist($bPage);
        $this->em->flush();

        $aPage->addTranslation($bPage);
        $this->em->flush();

        // Verify initial state
        self::assertCount(1, $aPage->translations);
        self::assertCount(1, $bPage->translations);

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Modify A's file to remove B from translations (A no longer lists B)
        $aMdFilePath = $contentDir.'/a-trans-precedence.md';
        $aMdContent = file_get_contents($aMdFilePath);
        $aMdContent = preg_replace('/translations:\n(  - .+\n)+/', '', $aMdContent);
        file_put_contents($aMdFilePath, $aMdContent);
        touch($aMdFilePath, time() + 10);

        // B's file still lists A, touch to ensure import
        $bMdFilePath = $contentDir.'/b-trans-precedence.md';
        touch($bMdFilePath, time() + 10);

        // Import - B still lists A, so addition takes precedence
        $this->pageSync->import('localhost.dev');

        // Verify: both should still have the translation because B added it
        // Addition takes precedence!
        $this->em->clear();
        $importedAPage = $this->pageRepo->findOneBy(['slug' => 'a-trans-precedence', 'host' => 'localhost.dev']);
        $importedBPage = $this->pageRepo->findOneBy(['slug' => 'b-trans-precedence', 'host' => 'localhost.dev']);

        self::assertNotNull($importedAPage);
        self::assertNotNull($importedBPage);

        self::assertCount(1, $importedAPage->translations, 'A should have B (addition takes precedence)');
        self::assertCount(1, $importedBPage->translations, 'B should have A');

        // Cleanup
        $importedAPage->removeTranslation($importedBPage);
        $this->em->remove($importedAPage);
        $this->em->remove($importedBPage);
        $this->em->flush();
        $this->trackFile($aMdFilePath);
        $this->trackFile($bMdFilePath);
    }

    /**
     * Test 20: Removing translations key (not setting empty) keeps existing translations.
     * To remove translations, use explicit empty array: translations: [].
     */
    public function testRemovingKeyKeepsExistingTranslations(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create two pages linked as translations
        $enPage = new Page();
        $enPage->slug = 'trans-keep-existing-en';
        $enPage->h1 = 'English';
        $enPage->host = 'localhost.dev';
        $enPage->locale = 'en';
        $enPage->mainContent = 'English';
        $enPage->publishedAt = new DateTime();

        $frPage = new Page();
        $frPage->slug = 'trans-keep-existing-fr';
        $frPage->h1 = 'Français';
        $frPage->host = 'localhost.dev';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Français';
        $frPage->publishedAt = new DateTime();

        $this->em->persist($enPage);
        $this->em->persist($frPage);
        $this->em->flush();

        $enPage->addTranslation($frPage);
        $this->em->flush();

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Remove translations KEY from BOTH files (not setting empty array)
        $enMdFilePath = $contentDir.'/trans-keep-existing-en.md';
        $enMdContent = file_get_contents($enMdFilePath);
        $enMdContent = preg_replace('/translations:\n(  - .+\n)+/', '', $enMdContent);
        file_put_contents($enMdFilePath, $enMdContent);
        touch($enMdFilePath, time() + 10);

        $frMdFilePath = $contentDir.'/trans-keep-existing-fr.md';
        $frMdContent = file_get_contents($frMdFilePath);
        $frMdContent = preg_replace('/translations:\n(  - .+\n)+/', '', $frMdContent);
        file_put_contents($frMdFilePath, $frMdContent);
        touch($frMdFilePath, time() + 10);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify: translations are KEPT (no explicit translations key means "don't modify")
        $this->em->clear();
        $importedEnPage = $this->pageRepo->findOneBy(['slug' => 'trans-keep-existing-en', 'host' => 'localhost.dev']);
        $importedFrPage = $this->pageRepo->findOneBy(['slug' => 'trans-keep-existing-fr', 'host' => 'localhost.dev']);

        self::assertNotNull($importedEnPage);
        self::assertNotNull($importedFrPage);

        // Translations remain because no explicit translations key was set
        self::assertCount(1, $importedEnPage->translations, 'EN should keep FR (no translations key = dont modify)');
        self::assertCount(1, $importedFrPage->translations, 'FR should keep EN');

        // Cleanup
        $importedEnPage->removeTranslation($importedFrPage);
        $this->em->remove($importedEnPage);
        $this->em->remove($importedFrPage);
        $this->em->flush();
        $this->trackFile($enMdFilePath);
        $this->trackFile($frMdFilePath);
    }

    /**
     * Test 20b: Explicit empty translations array removes all translations.
     */
    public function testExplicitEmptyTranslationsArrayRemoves(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create two pages linked as translations
        $enPage = new Page();
        $enPage->slug = 'trans-explicit-empty-en';
        $enPage->h1 = 'English';
        $enPage->host = 'localhost.dev';
        $enPage->locale = 'en';
        $enPage->mainContent = 'English';
        $enPage->publishedAt = new DateTime();

        $frPage = new Page();
        $frPage->slug = 'trans-explicit-empty-fr';
        $frPage->h1 = 'Français';
        $frPage->host = 'localhost.dev';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Français';
        $frPage->publishedAt = new DateTime();

        $this->em->persist($enPage);
        $this->em->persist($frPage);
        $this->em->flush();

        $enPage->addTranslation($frPage);
        $this->em->flush();

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Set explicit empty translations array in BOTH files
        $enMdFilePath = $contentDir.'/trans-explicit-empty-en.md';
        $enMdContent = file_get_contents($enMdFilePath);
        $enMdContent = preg_replace('/translations:\n(  - .+\n)+/', "translations: []\n", $enMdContent);
        file_put_contents($enMdFilePath, $enMdContent);
        touch($enMdFilePath, time() + 10);

        $frMdFilePath = $contentDir.'/trans-explicit-empty-fr.md';
        $frMdContent = file_get_contents($frMdFilePath);
        $frMdContent = preg_replace('/translations:\n(  - .+\n)+/', "translations: []\n", $frMdContent);
        file_put_contents($frMdFilePath, $frMdContent);
        touch($frMdFilePath, time() + 10);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify: neither should have translations (explicit empty array)
        $this->em->clear();
        $importedEnPage = $this->pageRepo->findOneBy(['slug' => 'trans-explicit-empty-en', 'host' => 'localhost.dev']);
        $importedFrPage = $this->pageRepo->findOneBy(['slug' => 'trans-explicit-empty-fr', 'host' => 'localhost.dev']);

        self::assertNotNull($importedEnPage);
        self::assertNotNull($importedFrPage);

        self::assertCount(0, $importedEnPage->translations, 'EN should have no translations');
        self::assertCount(0, $importedFrPage->translations, 'FR should have no translations');

        // Cleanup
        $this->em->remove($importedEnPage);
        $this->em->remove($importedFrPage);
        $this->em->flush();
        $this->trackFile($enMdFilePath);
        $this->trackFile($frMdFilePath);
    }

    /**
     * Test 21: Adding translation to one file creates bidirectional link.
     */
    public function testTranslationAddedFromOneFile(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create two pages NOT linked
        $enPage = new Page();
        $enPage->slug = 'trans-add-one-en';
        $enPage->h1 = 'English';
        $enPage->host = 'localhost.dev';
        $enPage->locale = 'en';
        $enPage->mainContent = 'English';
        $enPage->publishedAt = new DateTime();

        $frPage = new Page();
        $frPage->slug = 'trans-add-one-fr';
        $frPage->h1 = 'Français';
        $frPage->host = 'localhost.dev';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Français';
        $frPage->publishedAt = new DateTime();

        $this->em->persist($enPage);
        $this->em->persist($frPage);
        $this->em->flush();

        // Export (no translations yet)
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Add translations to EN file only (forgot to update FR)
        $enMdFilePath = $contentDir.'/trans-add-one-en.md';
        $enMdContent = file_get_contents($enMdFilePath);
        $enMdContent = str_replace("---\n\n", "translations:\n  - trans-add-one-fr\n---\n\n", $enMdContent);
        file_put_contents($enMdFilePath, $enMdContent);
        touch($enMdFilePath, time() + 10);

        // FR file not modified (forgot to add reciprocal)
        $frMdFilePath = $contentDir.'/trans-add-one-fr.md';
        touch($frMdFilePath, time() + 10);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify: both should have the translation (EN added it, bidirectional)
        $this->em->clear();
        $importedEnPage = $this->pageRepo->findOneBy(['slug' => 'trans-add-one-en', 'host' => 'localhost.dev']);
        $importedFrPage = $this->pageRepo->findOneBy(['slug' => 'trans-add-one-fr', 'host' => 'localhost.dev']);

        self::assertNotNull($importedEnPage);
        self::assertNotNull($importedFrPage);

        self::assertCount(1, $importedEnPage->translations, 'EN should have FR');
        self::assertTrue($importedEnPage->translations->contains($importedFrPage));
        self::assertCount(1, $importedFrPage->translations, 'FR should have EN (bidirectional)');
        self::assertTrue($importedFrPage->translations->contains($importedEnPage));

        // Cleanup
        $importedEnPage->removeTranslation($importedFrPage);
        $this->em->remove($importedEnPage);
        $this->em->remove($importedFrPage);
        $this->em->flush();
        $this->trackFile($enMdFilePath);
        $this->trackFile($frMdFilePath);
    }

    /**
     * Test 22: Custom properties are exported at top level and imported back correctly.
     */
    public function testCustomPropertiesExportImportRoundTrip(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a page with custom properties
        $page = new Page();
        $page->slug = 'custom-props-test';
        $page->h1 = 'Custom Properties Test';
        $page->host = 'localhost.dev';
        $page->locale = 'en';
        $page->mainContent = 'Content';
        $page->publishedAt = new DateTime();
        // A plain (non-converter-managed) custom property: it must round-trip
        // verbatim. mainImageFormat is deliberately not used here — it is an
        // integer-backed converter property whose round-trip is covered by
        // testMainImageFormatConverterExportImport.
        $page->setCustomProperty('layoutVariant', 'default');
        $page->setCustomProperty('customField', 'customValue');
        $page->setCustomProperty('numberProp', 42);

        $this->em->persist($page);
        $this->em->flush();

        $pageId = $page->id;

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Verify the .md file contains custom properties at top level (not nested)
        $mdFilePath = $contentDir.'/custom-props-test.md';
        self::assertFileExists($mdFilePath);

        $mdContent = file_get_contents($mdFilePath);

        // Custom properties should be at top level, not under customProperties:
        self::assertStringContainsString('layoutVariant: default', $mdContent, 'layoutVariant should be at top level');
        self::assertStringContainsString('customField: customValue', $mdContent, 'customField should be at top level');
        self::assertStringContainsString('numberProp: 42', $mdContent, 'numberProp should be at top level');
        self::assertStringNotContainsString('customProperties:', $mdContent, 'Should not have nested customProperties key');

        // Clear and remove the page
        $this->em->clear();
        $pageToRemove = $this->em->find(Page::class, $pageId);
        self::assertNotNull($pageToRemove);
        $this->em->remove($pageToRemove);
        $this->em->flush();

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify page was recreated with custom properties
        $this->em->clear();
        $importedPage = $this->pageRepo->findOneBy(['slug' => 'custom-props-test', 'host' => 'localhost.dev']);
        self::assertNotNull($importedPage, 'Page should be recreated');

        // Verify custom properties
        self::assertSame('default', $importedPage->getCustomProperty('layoutVariant'), 'layoutVariant should be imported');
        self::assertSame('customValue', $importedPage->getCustomProperty('customField'), 'customField should be imported');
        self::assertSame(42, $importedPage->getCustomProperty('numberProp'), 'numberProp should be imported');

        // Cleanup
        $this->em->remove($importedPage);
        $this->em->flush();
        $this->trackFile($mdFilePath);
    }

    /**
     * Test 22b: An unresolved mainImage is recorded as a `mainImageNotFound` marker,
     * round-trips through export, and self-heals on a later import once the media exists.
     */
    public function testMainImageNotFoundMarkerRoundTripAndSelfHeal(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        /** @var string $mediaDir */
        $mediaDir = self::getContainer()->getParameter('pw.media_dir');

        /** @var string $projectDir */
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');

        // A flat file whose mainImage points at a media not yet present in the DB.
        $mdFilePath = $contentDir.'/main-image-missing-test.md';
        $md = <<<'MD'
            ---
            h1: Main Image Missing Test
            slug: main-image-missing-test
            locale: en
            publishedAt: '2024-01-01 00:00'
            mainImage: heal-me.png
            ---

            Body content.
            MD;
        file_put_contents($mdFilePath, $md);
        $this->trackFile($mdFilePath);

        // First import: media is missing, so mainImage stays null and a marker is recorded.
        $this->pageSync->import('localhost.dev');

        $this->em->clear();
        $page = $this->pageRepo->findOneBy(['slug' => 'main-image-missing-test', 'host' => 'localhost.dev']);
        self::assertNotNull($page);
        self::assertNull($page->mainImage, 'mainImage stays null when the media is missing');
        self::assertSame('heal-me.png', $page->getCustomProperty('mainImageNotFound'), 'Unresolved reference is recorded as a marker');

        // Export: the marker round-trips into the flat file; no resolved mainImage is written.
        $this->pageSync->export('localhost.dev', true, $contentDir);
        $exported = file_get_contents($mdFilePath);
        self::assertStringContainsString('mainImageNotFound: heal-me.png', $exported, 'Marker should be exported');
        self::assertStringNotContainsString('mainImage: heal-me.png', $exported, 'No resolved mainImage should be exported');

        // The media now arrives in the DB (file on disk so persist listeners can hash it).
        $this->createPng($mediaDir.'/heal-me.png');
        $media = new Media();
        $media->setProjectDir($projectDir);
        $media->setFileName('heal-me.png');
        $media->setMimeType('image/png');
        $media->size = 100;
        $media->setStoreIn($mediaDir);
        $media->setDimensions([100, 100]);

        $this->em->persist($media);
        $this->em->flush();

        // Re-import: resolution is retried from the marker. Touch so the file beats updatedAt.
        touch($mdFilePath, time() + 10);
        $this->pageSync->import('localhost.dev');

        $this->em->clear();
        $healed = $this->pageRepo->findOneBy(['slug' => 'main-image-missing-test', 'host' => 'localhost.dev']);
        self::assertNotNull($healed);
        self::assertNotNull($healed->mainImage, 'mainImage resolves once the media exists');
        self::assertSame('heal-me.png', $healed->mainImage->getFileName());
        self::assertFalse($healed->hasCustomProperty('mainImageNotFound'), 'Marker is cleared after the link heals');

        // Cleanup
        $mediaToRemove = $this->em->getRepository(Media::class)->findOneBy(['fileName' => 'heal-me.png']);
        $pageToRemove = $this->em->find(Page::class, $healed->id);
        if (null !== $pageToRemove) {
            $pageToRemove->mainImage = null;
            $this->em->remove($pageToRemove);
        }

        if ($mediaToRemove instanceof Media) {
            $this->em->remove($mediaToRemove);
        }

        $this->em->flush();
        @unlink($mediaDir.'/heal-me.png');
    }

    /** Looked up again by every import, an image still missing is no change to the page. */
    #[TestWith(['mainImage'])]
    #[TestWith(['mainImageNotFound'])]
    public function testAMainImageStillMissingDoesNotWriteThePageAgain(string $key): void
    {
        $slug = 'main-image-still-missing';
        $file = self::getContainer()->get(FlatFileContentDirFinder::class)->get('localhost.dev').'/'.$slug.'.md';
        file_put_contents($file, "---\nh1: Still missing\n".$key.": never-uploaded.png\npublishedAt: '2024-01-01 00:00'\npriority: 1\n---\n\nBody.");
        $this->trackFile($file);

        $writeVersions = [];
        for ($import = 0; $import < 2; ++$import) {
            $this->pageSync->import('localhost.dev');
            $this->em->clear();
            $page = $this->pageRepo->findOneBy(['slug' => $slug, 'host' => 'localhost.dev']);
            self::assertInstanceOf(Page::class, $page);
            self::assertSame('never-uploaded.png', $page->getCustomProperty('mainImageNotFound'));
            $writeVersions[] = $page->writeVersion;
        }

        self::assertSame($writeVersions[0], $writeVersions[1]);

        // Taken out of the file, the image is no longer wanted.
        file_put_contents($file, "---\nh1: Still missing\npublishedAt: '2024-01-01 00:00'\npriority: 1\n---\n\nBody.");
        $this->pageSync->import('localhost.dev');
        $this->em->clear();
        $page = $this->pageRepo->findOneBy(['slug' => $slug, 'host' => 'localhost.dev']);
        self::assertFalse($page?->hasCustomProperty('mainImageNotFound'));
    }

    /** Older exports wrote the lock counter of the page, which came back as a custom property. */
    public function testTheLockCounterOfAnOlderExportIsIgnored(): void
    {
        $slug = 'lock-counter-in-file';
        $file = self::getContainer()->get(FlatFileContentDirFinder::class)->get('localhost.dev').'/'.$slug.'.md';
        file_put_contents($file, "---\nh1: Counter\nwriteVersion: 7\nname: After it\npublishedAt: '2024-01-01 00:00'\n---\n\nBody.");
        $this->trackFile($file);

        $this->pageSync->import('localhost.dev');

        $page = $this->pageRepo->findOneBy(['slug' => $slug, 'host' => 'localhost.dev']);
        self::assertInstanceOf(Page::class, $page);
        self::assertFalse($page->hasCustomProperty('writeVersion'));
        self::assertSame('After it', $page->name);
    }

    public function testRemovingMainImageResetsIt(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        /** @var string $mediaDir */
        $mediaDir = self::getContainer()->getParameter('pw.media_dir');

        /** @var string $projectDir */
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');

        $imageName = 'main-image-reset-test.png';
        $imagePath = $mediaDir.'/'.$imageName;
        $this->createPng($imagePath);

        $media = new Media();
        $media->setProjectDir($projectDir);
        $media->setFileName($imageName);
        $media->setMimeType('image/png');
        $media->size = 100;
        $media->setStoreIn($mediaDir);
        $media->setDimensions([100, 100]);

        $this->em->persist($media);
        $this->em->flush();

        $mdFilePath = $contentDir.'/main-image-reset-test.md';
        file_put_contents($mdFilePath, "---\nh1: Main Image Reset Test\nmainImage: ".$imageName."\n---\n\nBody content.\n");
        $this->trackFile($mdFilePath);

        $this->pageSync->import('localhost.dev');
        $this->em->clear();

        $page = $this->pageRepo->findOneBy(['slug' => 'main-image-reset-test', 'host' => 'localhost.dev']);
        self::assertNotNull($page);
        self::assertSame($imageName, $page->mainImage?->getFileName());

        $content = preg_replace('/^mainImage:.*\n/m', '', file_get_contents($mdFilePath));
        self::assertIsString($content);
        file_put_contents($mdFilePath, $content);
        touch($mdFilePath, time() + 10);

        $this->pageSync->import('localhost.dev');
        $this->em->clear();

        $page = $this->pageRepo->findOneBy(['slug' => 'main-image-reset-test', 'host' => 'localhost.dev']);
        self::assertNotNull($page);
        self::assertNull($page->mainImage);

        $this->em->remove($page);
        $media = $this->em->getRepository(Media::class)->findOneBy(['fileName' => $imageName]);
        if ($media instanceof Media) {
            $this->em->remove($media);
        }

        $this->em->flush();
        @unlink($imagePath);
    }

    private function createPng(string $path): void
    {
        $img = imagecreatetruecolor(1, 1);
        if (false !== $img) {
            imagepng($img, $path);
        }
    }

    /**
     * Test 23: mainImageFormat is exported as text label and imported back as int.
     */
    public function testMainImageFormatConverterExportImport(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a page with mainImageFormat as integer (1 = none)
        $page = new Page();
        $page->slug = 'main-image-format-test';
        $page->h1 = 'Main Image Format Test';
        $page->host = 'localhost.dev';
        $page->locale = 'en';
        $page->mainContent = 'Content';
        $page->publishedAt = new DateTime();
        $page->setCustomProperty('mainImageFormat', 1); // Integer value for "none"

        $this->em->persist($page);
        $this->em->flush();

        $pageId = $page->id;

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Verify the .md file contains mainImageFormat as text label
        $mdFilePath = $contentDir.'/main-image-format-test.md';
        self::assertFileExists($mdFilePath);

        $mdContent = file_get_contents($mdFilePath);

        // Should be exported as translated label 'None', not 1
        self::assertStringContainsString('mainImageFormat: None', $mdContent, 'mainImageFormat should be exported as translated label');
        self::assertStringNotContainsString('mainImageFormat: 1', $mdContent, 'mainImageFormat should NOT be exported as integer');

        // Clear and remove the page
        $this->em->clear();
        $pageToRemove = $this->em->find(Page::class, $pageId);
        self::assertNotNull($pageToRemove);
        $this->em->remove($pageToRemove);
        $this->em->flush();

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify page was recreated with mainImageFormat as integer
        $this->em->clear();
        $importedPage = $this->pageRepo->findOneBy(['slug' => 'main-image-format-test', 'host' => 'localhost.dev']);
        self::assertNotNull($importedPage, 'Page should be recreated');

        // Should be imported back as integer 1
        self::assertSame(1, $importedPage->getCustomProperty('mainImageFormat'), 'mainImageFormat should be imported as integer');

        // Cleanup
        $this->em->remove($importedPage);
        $this->em->flush();
        $this->trackFile($mdFilePath);
    }

    /**
     * Test 24: Legacy files with mainImageFormat as integer are imported correctly.
     */
    public function testLegacyMainImageFormatIntegerImport(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a legacy .md file with mainImageFormat as integer
        $mdFilePath = $contentDir.'/legacy-format-test.md';
        $mdContent = <<<'YAML'
---
h1: Legacy Format Test
mainImageFormat: 2
---

Content
YAML;
        file_put_contents($mdFilePath, $mdContent);
        touch($mdFilePath, time() + 10); // Ensure it's newer than any DB entry

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify page was imported with mainImageFormat as integer
        $this->em->clear();
        $importedPage = $this->pageRepo->findOneBy(['slug' => 'legacy-format-test', 'host' => 'localhost.dev']);
        self::assertNotNull($importedPage, 'Page should be imported');

        // Should be imported as integer 2 (unchanged from legacy format)
        self::assertSame(2, $importedPage->getCustomProperty('mainImageFormat'), 'Legacy integer mainImageFormat should be preserved');

        // Cleanup
        $this->em->remove($importedPage);
        $this->em->flush();
        $this->trackFile($mdFilePath);
    }

    /**
     * Test 24 bis: Files exported with the retired "∅" label still import as the None format.
     */
    public function testLegacyMainImageFormatRetiredLabelImport(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a .md file holding the label exported before it became "None"
        $mdFilePath = $contentDir.'/retired-label-format-test.md';
        $mdContent = <<<'YAML'
---
h1: Retired Label Format Test
mainImageFormat: ∅
---

Content
YAML;
        file_put_contents($mdFilePath, $mdContent);
        touch($mdFilePath, time() + 10); // Ensure it's newer than any DB entry

        // Import
        $this->pageSync->import('localhost.dev');

        $this->em->clear();
        $importedPage = $this->pageRepo->findOneBy(['slug' => 'retired-label-format-test', 'host' => 'localhost.dev']);
        self::assertNotNull($importedPage, 'Page should be imported');

        // Should resolve to the None format instead of being dropped as unresolvable
        self::assertSame(1, $importedPage->getCustomProperty('mainImageFormat'), 'Retired ∅ label should resolve to the None format');

        // Cleanup
        $this->em->remove($importedPage);
        $this->em->flush();
        $this->trackFile($mdFilePath);
    }

    /**
     * Test 25: Locale with region code (e.g., fr-CA) is imported correctly from frontmatter.
     */
    public function testLocaleWithRegionCodeImport(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create directory for fr-CA locale
        $localeDir = $contentDir.'/fr-ca';
        if (! is_dir($localeDir)) {
            mkdir($localeDir, 0o755, true);
        }

        // Create a .md file with fr-CA locale in frontmatter
        $mdFilePath = $localeDir.'/locale-region-test.md';
        $mdContent = <<<'YAML'
---
h1: Test Locale Régional
locale: fr-CA
---

Contenu en français canadien.
YAML;
        file_put_contents($mdFilePath, $mdContent);
        touch($mdFilePath, time() + 10);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify page was imported with correct locale
        $this->em->clear();
        $importedPage = $this->pageRepo->findOneBy(['slug' => 'fr-ca/locale-region-test', 'host' => 'localhost.dev']);
        self::assertNotNull($importedPage, 'Page should be imported');
        self::assertSame('fr-CA', $importedPage->locale, 'Locale with region code should be preserved');

        // Cleanup
        $this->em->remove($importedPage);
        $this->em->flush();
        $this->trackFile($mdFilePath);
        $this->trackDir($localeDir);
    }

    /**
     * Test 26: Locale export/import round trip preserves region code.
     */
    public function testLocaleWithRegionCodeRoundTrip(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a page with fr-CA locale
        $page = new Page();
        $page->slug = 'fr-ca/round-trip-test';
        $page->h1 = 'Test Round Trip';
        $page->host = 'localhost.dev';
        $page->locale = 'fr-CA';
        $page->mainContent = 'Contenu test';
        $page->publishedAt = new DateTime();

        $this->em->persist($page);
        $this->em->flush();

        $pageId = $page->id;

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Verify the .md file contains correct locale
        $mdFilePath = $contentDir.'/fr-ca/round-trip-test.md';
        self::assertFileExists($mdFilePath);
        $mdContent = file_get_contents($mdFilePath);
        self::assertStringContainsString('locale: fr-CA', $mdContent, 'Locale should be exported with region code');

        // Verify index.fr-CA.csv exists
        self::assertFileExists($contentDir.'/index.fr-CA.csv', 'Locale-specific index file should be created');

        // Clear and remove the page
        $this->em->clear();
        $pageToRemove = $this->em->find(Page::class, $pageId);
        self::assertNotNull($pageToRemove);
        $this->em->remove($pageToRemove);
        $this->em->flush();

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify page was recreated with correct locale
        $this->em->clear();
        $importedPage = $this->pageRepo->findOneBy(['slug' => 'fr-ca/round-trip-test', 'host' => 'localhost.dev']);
        self::assertNotNull($importedPage, 'Page should be recreated');
        self::assertSame('fr-CA', $importedPage->locale, 'Locale with region code should be preserved after round trip');

        // Cleanup
        $this->em->remove($importedPage);
        $this->em->flush();
        $this->trackFile($mdFilePath);
    }

    /**
     * Test 27: Duplicate IDs in markdown files are detected and ignored.
     */
    public function testDuplicateIdsAreDetectedAndIgnored(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create first markdown file with id: 999999
        $md1FilePath = $contentDir.'/duplicate-id-test-1.md';
        $md1Content = <<<'YAML'
---
id: 999999
h1: First Page With Duplicate ID
---

First page content.
YAML;
        file_put_contents($md1FilePath, $md1Content);
        touch($md1FilePath, time() + 10);

        // Create second markdown file with same id: 999999
        $md2FilePath = $contentDir.'/duplicate-id-test-2.md';
        $md2Content = <<<'YAML'
---
id: 999999
h1: Second Page With Duplicate ID
---

Second page content.
YAML;
        file_put_contents($md2FilePath, $md2Content);
        touch($md2FilePath, time() + 10);

        // Import - should warn about duplicate ID and ignore it for the second file
        $this->pageSync->import('localhost.dev');

        // Verify both pages exist in DB with different database IDs
        $this->em->clear();
        $page1 = $this->pageRepo->findOneBy(['slug' => 'duplicate-id-test-1', 'host' => 'localhost.dev']);
        $page2 = $this->pageRepo->findOneBy(['slug' => 'duplicate-id-test-2', 'host' => 'localhost.dev']);

        self::assertNotNull($page1, 'First page should be imported');
        self::assertNotNull($page2, 'Second page should be imported');
        self::assertNotSame($page1->id, $page2->id, 'Pages should have different database IDs');

        // Cleanup
        $this->em->remove($page1);
        $this->em->remove($page2);
        $this->em->flush();
        $this->trackFile($md1FilePath);
        $this->trackFile($md2FilePath);
    }

    /**
     * Test 28: Cross-host translations are exported with host/slug format.
     */
    public function testCrossHostTranslationExport(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a page on localhost.dev
        $enPage = new Page();
        $enPage->slug = 'cross-host-en';
        $enPage->h1 = 'English Page';
        $enPage->host = 'localhost.dev';
        $enPage->locale = 'en';
        $enPage->mainContent = 'English content';
        $enPage->publishedAt = new DateTime();

        // Create a page on pushword.piedweb.com
        $frPage = new Page();
        $frPage->slug = 'cross-host-fr';
        $frPage->h1 = 'Page française';
        $frPage->host = 'pushword.piedweb.com';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Contenu français';
        $frPage->publishedAt = new DateTime();

        $this->em->persist($enPage);
        $this->em->persist($frPage);
        $this->em->flush();

        // Link as translations
        $enPage->addTranslation($frPage);
        $this->em->flush();

        // Export localhost.dev
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Verify the .md file uses host/slug format for the cross-host translation
        $enMdFilePath = $contentDir.'/cross-host-en.md';
        self::assertFileExists($enMdFilePath);

        $enMdContent = file_get_contents($enMdFilePath);
        self::assertStringContainsString('translations:', $enMdContent);
        self::assertStringContainsString('pushword.piedweb.com/cross-host-fr', $enMdContent, 'Cross-host translation should use host/slug format');

        // Cleanup
        $enPage->removeTranslation($frPage);
        $this->em->remove($enPage);
        $this->em->remove($frPage);
        $this->em->flush();
        $this->trackFile($enMdFilePath);
    }

    /**
     * Test 29: Cross-host translations are imported from host/slug format in flat files.
     */
    public function testCrossHostTranslationImport(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a page on the OTHER host first (it must exist for the reference to resolve)
        $frPage = new Page();
        $frPage->slug = 'cross-import-fr';
        $frPage->h1 = 'Page française';
        $frPage->host = 'pushword.piedweb.com';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Contenu français';
        $frPage->publishedAt = new DateTime();

        $this->em->persist($frPage);
        $this->em->flush();

        // Create a .md file on localhost.dev that references the other host
        $enMdFilePath = $contentDir.'/cross-import-en.md';
        $enMdContent = <<<'YAML'
---
h1: English Page
locale: en
translations:
  - pushword.piedweb.com/cross-import-fr
---

English content
YAML;
        file_put_contents($enMdFilePath, $enMdContent);
        touch($enMdFilePath, time() + 10);

        // Import localhost.dev
        $this->pageSync->import('localhost.dev');

        // Verify the cross-host translation link was created
        $this->em->clear();
        $importedEnPage = $this->pageRepo->findOneBy(['slug' => 'cross-import-en', 'host' => 'localhost.dev']);
        $importedFrPage = $this->pageRepo->findOneBy(['slug' => 'cross-import-fr', 'host' => 'pushword.piedweb.com']);

        self::assertNotNull($importedEnPage, 'EN page should be imported');
        self::assertNotNull($importedFrPage, 'FR page on other host should still exist');
        self::assertCount(1, $importedEnPage->translations, 'EN should have 1 translation');
        self::assertTrue($importedEnPage->translations->contains($importedFrPage), 'EN should link to FR on other host');
        self::assertTrue($importedFrPage->translations->contains($importedEnPage), 'FR should link back to EN (bidirectional)');

        // Cleanup
        $importedEnPage->removeTranslation($importedFrPage);
        $this->em->remove($importedEnPage);
        $this->em->remove($importedFrPage);
        $this->em->flush();
        $this->trackFile($enMdFilePath);
    }

    /**
     * Test 30: Cross-host translation round-trip (export then import preserves cross-host links).
     */
    public function testCrossHostTranslationRoundTrip(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create pages on different hosts and link them
        $enPage = new Page();
        $enPage->slug = 'cross-rt-en';
        $enPage->h1 = 'English';
        $enPage->host = 'localhost.dev';
        $enPage->locale = 'en';
        $enPage->mainContent = 'English';
        $enPage->publishedAt = new DateTime();

        $frPage = new Page();
        $frPage->slug = 'cross-rt-fr';
        $frPage->h1 = 'Français';
        $frPage->host = 'pushword.piedweb.com';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Français';
        $frPage->publishedAt = new DateTime();

        $this->em->persist($enPage);
        $this->em->persist($frPage);
        $this->em->flush();

        $enPage->addTranslation($frPage);
        $this->em->flush();

        $enPageId = $enPage->id;

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Clear and remove the EN page (keep FR on other host)
        $this->em->clear();
        $enPageToRemove = $this->em->find(Page::class, $enPageId);
        self::assertNotNull($enPageToRemove);
        foreach ($enPageToRemove->translations->toArray() as $t) {
            $enPageToRemove->removeTranslation($t);
        }

        $this->em->remove($enPageToRemove);
        $this->em->flush();

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify the cross-host link was recreated
        $this->em->clear();
        $importedEnPage = $this->pageRepo->findOneBy(['slug' => 'cross-rt-en', 'host' => 'localhost.dev']);
        $importedFrPage = $this->pageRepo->findOneBy(['slug' => 'cross-rt-fr', 'host' => 'pushword.piedweb.com']);

        self::assertNotNull($importedEnPage, 'EN page should be recreated');
        self::assertNotNull($importedFrPage, 'FR page should still exist on other host');
        self::assertCount(1, $importedEnPage->translations, 'EN should have 1 translation after round-trip');
        self::assertTrue($importedEnPage->translations->contains($importedFrPage), 'Cross-host link should survive round-trip');

        // Cleanup
        $importedEnPage->removeTranslation($importedFrPage);
        $this->em->remove($importedEnPage);
        $this->em->remove($importedFrPage);
        $this->em->flush();
        $this->trackFile($contentDir.'/cross-rt-en.md');
    }

    /**
     * Test 31: Nested slugs (e.g. blog/my-article) are not mistaken for cross-host references.
     */
    public function testNestedSlugNotConfusedWithCrossHost(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create both .md files so both pages survive import
        $blogDir = $contentDir.'/blog';
        if (! is_dir($blogDir)) {
            mkdir($blogDir, 0o755, true);
        }

        $nestedMdFilePath = $blogDir.'/nested-article.md';
        $nestedMdContent = <<<'YAML'
---
h1: Nested Article
locale: fr
---

Contenu
YAML;
        file_put_contents($nestedMdFilePath, $nestedMdContent);
        touch($nestedMdFilePath, time() + 10);

        $enMdFilePath = $contentDir.'/nested-slug-test.md';
        $enMdContent = <<<'YAML'
---
h1: English Page
locale: en
translations:
  - blog/nested-article
---

English content
YAML;
        file_put_contents($enMdFilePath, $enMdContent);
        touch($enMdFilePath, time() + 10);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify the translation resolved to the same-host nested slug (not a cross-host lookup)
        $this->em->clear();
        $importedEnPage = $this->pageRepo->findOneBy(['slug' => 'nested-slug-test', 'host' => 'localhost.dev']);
        $importedNestedPage = $this->pageRepo->findOneBy(['slug' => 'blog/nested-article', 'host' => 'localhost.dev']);

        self::assertNotNull($importedEnPage, 'EN page should be imported');
        self::assertNotNull($importedNestedPage, 'Nested slug page should exist');
        self::assertCount(1, $importedEnPage->translations, 'EN should have 1 translation');
        self::assertTrue($importedEnPage->translations->contains($importedNestedPage), 'Translation should resolve to same-host nested slug');

        // Cleanup
        $importedEnPage->removeTranslation($importedNestedPage);
        $this->em->remove($importedEnPage);
        $this->em->remove($importedNestedPage);
        $this->em->flush();
        $this->trackFile($enMdFilePath);
        $this->trackFile($nestedMdFilePath);
        $this->trackDir($blogDir);
    }

    /**
     * Test 32: Same-host translations work when both pages are created in the same import cycle.
     */
    public function testSameHostTranslationBothPagesCreatedDuringImport(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Neither page exists in DB — both created from .md files in the same import
        $enMdFilePath = $contentDir.'/same-import-en.md';
        $enMdContent = <<<'YAML'
---
h1: English Page
locale: en
translations:
  - same-import-fr
---

English content
YAML;
        file_put_contents($enMdFilePath, $enMdContent);
        touch($enMdFilePath, time() + 10);

        $frMdFilePath = $contentDir.'/same-import-fr.md';
        $frMdContent = <<<'YAML'
---
h1: Page française
locale: fr
translations:
  - same-import-en
---

Contenu français
YAML;
        file_put_contents($frMdFilePath, $frMdContent);
        touch($frMdFilePath, time() + 10);

        // Import — both pages created in the same cycle
        $this->pageSync->import('localhost.dev');

        $this->em->clear();
        $importedEnPage = $this->pageRepo->findOneBy(['slug' => 'same-import-en', 'host' => 'localhost.dev']);
        $importedFrPage = $this->pageRepo->findOneBy(['slug' => 'same-import-fr', 'host' => 'localhost.dev']);

        self::assertNotNull($importedEnPage, 'EN page should be created');
        self::assertNotNull($importedFrPage, 'FR page should be created');
        self::assertCount(1, $importedEnPage->translations, 'EN should have FR as translation');
        self::assertTrue($importedEnPage->translations->contains($importedFrPage));
        self::assertTrue($importedFrPage->translations->contains($importedEnPage), 'FR should have EN (bidirectional)');

        // Cleanup
        $importedEnPage->removeTranslation($importedFrPage);
        $this->em->remove($importedEnPage);
        $this->em->remove($importedFrPage);
        $this->em->flush();
        $this->trackFile($enMdFilePath);
        $this->trackFile($frMdFilePath);
    }

    /**
     * Test 33: Cross-host translation works when the target page doesn't exist in DB yet
     * but is created during a subsequent import of the other host.
     * After importing both hosts, a second import of the first host should resolve the link.
     */
    public function testCrossHostTranslationTargetCreatedLater(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $localhostContentDir = $contentDirFinder->get('localhost.dev');
        $piedwebContentDir = $contentDirFinder->get('pushword.piedweb.com');

        // Create .md on localhost.dev referencing a page on pushword.piedweb.com that doesn't exist yet
        $enMdFilePath = $localhostContentDir.'/cross-later-en.md';
        $enMdContent = <<<'YAML'
---
h1: English Page
locale: en
translations:
  - pushword.piedweb.com/cross-later-fr
---

English content
YAML;
        file_put_contents($enMdFilePath, $enMdContent);
        touch($enMdFilePath, time() + 10);

        // Create .md on pushword.piedweb.com
        $frMdFilePath = $piedwebContentDir.'/cross-later-fr.md';
        $frMdContent = <<<'YAML'
---
h1: Page française
locale: fr
---

Contenu français
YAML;
        file_put_contents($frMdFilePath, $frMdContent);
        touch($frMdFilePath, time() + 10);

        // First import: localhost.dev — target on other host doesn't exist yet
        $this->pageSync->import('localhost.dev');

        // Second import: pushword.piedweb.com — creates the target page
        $this->pageSync->import('pushword.piedweb.com');

        // Third import: localhost.dev again — should now resolve the cross-host reference
        touch($enMdFilePath, time() + 20);
        $this->pageSync->import('localhost.dev');

        $this->em->clear();
        $importedEnPage = $this->pageRepo->findOneBy(['slug' => 'cross-later-en', 'host' => 'localhost.dev']);
        $importedFrPage = $this->pageRepo->findOneBy(['slug' => 'cross-later-fr', 'host' => 'pushword.piedweb.com']);

        self::assertNotNull($importedEnPage, 'EN page should exist');
        self::assertNotNull($importedFrPage, 'FR page on other host should exist');
        self::assertCount(1, $importedEnPage->translations, 'EN should have FR as translation after re-import');
        self::assertTrue($importedEnPage->translations->contains($importedFrPage), 'Cross-host link should be established');

        // Cleanup
        $importedEnPage->removeTranslation($importedFrPage);
        $this->em->remove($importedEnPage);
        $this->em->remove($importedFrPage);
        $this->em->flush();
        $this->trackFile($enMdFilePath);
        $this->trackFile($frMdFilePath);
    }

    /**
     * Test: Agent instructions and README.md are ignored during import.
     */
    public function testExcludedFilesIgnored(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Export first to ensure clean state
        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Create excluded files that should be ignored
        $agentsMd = $contentDir.'/AGENTS.md';
        file_put_contents($agentsMd, "---\nh1: Agent Instructions\n---\n\nThis is not a page.");
        $this->trackFile($agentsMd);

        $claudeMd = $contentDir.'/CLAUDE.md';
        file_put_contents($claudeMd, "---\nh1: Legacy Claude Instructions\n---\n\nThis is not a page.");
        $this->trackFile($claudeMd);

        $readmeMd = $contentDir.'/README.md';
        file_put_contents($readmeMd, "---\nh1: Readme File\n---\n\nThis is not a page.");
        $this->trackFile($readmeMd);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify excluded files were NOT imported as pages
        $this->em->clear();
        $agentsPage = $this->pageRepo->findOneBy(['slug' => 'AGENTS', 'host' => 'localhost.dev']);
        self::assertNull($agentsPage, 'AGENTS.md should not be imported as a page');

        $claudePage = $this->pageRepo->findOneBy(['slug' => 'CLAUDE', 'host' => 'localhost.dev']);
        self::assertNull($claudePage, 'CLAUDE.md should not be imported as a page');

        $readmePage = $this->pageRepo->findOneBy(['slug' => 'README', 'host' => 'localhost.dev']);
        self::assertNull($readmePage, 'README.md should not be imported as a page');

        // Export and verify excluded files are preserved on disk
        $this->pageSync->export('localhost.dev', true, $contentDir);

        self::assertFileExists($agentsMd, 'AGENTS.md should survive export');
        self::assertFileExists($claudeMd, 'Legacy CLAUDE.md should survive export');
        self::assertFileExists($readmeMd, 'README.md should survive export');
    }

    /**
     * Test: Numeric slug (e.g. 404.md) imports correctly and is not confused with a page ID.
     */
    public function testNumericSlugImportExportRoundTrip(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a .md file with a numeric filename (like 404.md)
        $mdFilePath = $contentDir.'/404.md';
        $mdContent = <<<'YAML'
---
h1: Page Not Found
---

The page you are looking for does not exist.
YAML;
        file_put_contents($mdFilePath, $mdContent);
        touch($mdFilePath, time() + 10);

        // Import
        $this->pageSync->import('localhost.dev');

        // Verify page was imported with slug "404", not matched to any page by ID
        $this->em->clear();
        $importedPage = $this->pageRepo->findOneBy(['slug' => '404', 'host' => 'localhost.dev']);
        self::assertNotNull($importedPage, 'Page with numeric slug "404" should be imported');
        self::assertSame('404', $importedPage->slug, 'Slug should be "404"');
        self::assertSame('Page Not Found', $importedPage->h1);

        $pageId = $importedPage->id;

        // Export and verify it round-trips correctly
        $this->pageSync->export('localhost.dev', true, $contentDir);

        self::assertFileExists($mdFilePath, '404.md should be exported');
        $exportedContent = file_get_contents($mdFilePath);
        self::assertStringContainsString('Page Not Found', $exportedContent);

        // Delete and re-import to verify the slug is not confused with the page ID
        $this->em->clear();
        $pageToRemove = $this->em->find(Page::class, $pageId);
        self::assertNotNull($pageToRemove);
        $this->em->remove($pageToRemove);
        $this->em->flush();

        // Re-import — the file has id in frontmatter now, but the slug should remain "404"
        $this->pageSync->import('localhost.dev');

        $this->em->clear();
        $reimportedPage = $this->pageRepo->findOneBy(['slug' => '404', 'host' => 'localhost.dev']);
        self::assertNotNull($reimportedPage, 'Page with numeric slug should be re-imported');
        self::assertSame('404', $reimportedPage->slug);

        // Cleanup
        $this->em->remove($reimportedPage);
        $this->em->flush();
        $this->trackFile($mdFilePath);
    }

    /**
     * Test: Numeric slug "404" with translations does not get cast to int.
     *
     * PHP arrays cast numeric string keys to integers during iteration.
     * This caused the translation resolver to receive int(404) instead of "404".
     */
    public function testNumericSlugWithTranslations(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a regular page
        $regularMd = $contentDir.'/error-page-fr.md';
        file_put_contents($regularMd, <<<'MD'
---
h1: Page introuvable
locale: fr
translations:
  - 404
---

La page que vous cherchez n'existe pas.
MD);
        touch($regularMd, time() + 10);

        // Create a 404 page that references the translation
        $notFoundMd = $contentDir.'/404.md';
        file_put_contents($notFoundMd, <<<'MD'
---
h1: Page Not Found
locale: en
translations:
  - error-page-fr
---

The page you are looking for does not exist.
MD);
        touch($notFoundMd, time() + 10);

        // Import — this previously failed because "404" key was cast to int
        $this->pageSync->import('localhost.dev');

        $this->em->clear();
        $notFoundPage = $this->pageRepo->findOneBy(['slug' => '404', 'host' => 'localhost.dev']);
        $frPage = $this->pageRepo->findOneBy(['slug' => 'error-page-fr', 'host' => 'localhost.dev']);

        self::assertNotNull($notFoundPage, 'Page with slug "404" should be imported');
        self::assertNotNull($frPage, 'FR translation page should be imported');
        self::assertSame('404', $notFoundPage->slug);
        self::assertCount(1, $notFoundPage->translations, '404 page should have 1 translation');
        $firstTranslation = $notFoundPage->translations->first();
        self::assertNotFalse($firstTranslation);
        self::assertSame('error-page-fr', $firstTranslation->slug);

        // Cleanup
        $this->em->remove($notFoundPage);
        $this->em->remove($frPage);
        $this->em->flush();
        $this->trackFile($notFoundMd);
        $this->trackFile($regularMd);
    }

    /**
     * Test: Numeric slug in YAML frontmatter (unquoted) is correctly parsed.
     */
    public function testNumericSlugInFrontmatter(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // YAML parses unquoted numbers as integers — the importer should handle this
        $mdFilePath = $contentDir.'/numeric-slug-yaml.md';
        $mdContent = <<<'YAML_WRAP'
        ---
        h1: Numeric Slug YAML Test
        slug: 404
        ---

        Content
        YAML_WRAP;
        file_put_contents($mdFilePath, $mdContent);
        touch($mdFilePath, time() + 10);

        // Import
        $this->pageSync->import('localhost.dev');

        $this->em->clear();
        // The slug from frontmatter (404 as int) should be cast to string "404"
        // and match the filename-derived slug
        $importedPage = $this->pageRepo->findOneBy(['slug' => '404', 'host' => 'localhost.dev']);

        // If not found by "404", check with the filename-derived slug
        $importedPage ??= $this->pageRepo->findOneBy(['slug' => 'numeric-slug-yaml', 'host' => 'localhost.dev']);

        self::assertNotNull($importedPage, 'Page should be imported');
        // The slug should be "404" (from frontmatter, cast to string) or "numeric-slug-yaml" (from filename)
        // With our fix, it should be "404" since we cast numeric YAML values to string
        self::assertSame('404', $importedPage->slug, 'Numeric YAML slug should be cast to string');

        // The import writes the page back under the slug it read, leaving a second
        // file the name above does not cover. Asserted rather than assumed, because
        // a slug-404 page any later import resurrects from it turns error.html.twig
        // (`p('404')`) into that page for the rest of the worker.
        $slugFilePath = $contentDir.'/404.md';
        self::assertFileExists($slugFilePath, 'the import names its own file after the slug it read');

        // Cleanup
        $this->em->remove($importedPage);
        $this->em->flush();
        $this->trackFile($mdFilePath);
        $this->trackFile($slugFilePath);
    }

    /**
     * A forced import mirrors the files without recreating the pages they describe:
     * their ids carry the version history, the reviews and the static build state.
     */
    public function testForceImportDeletesMissingPagesAndKeepsTheIdsOfTheOthers(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create an existing page in DB that has NO corresponding .md file
        $existingPage = new Page();
        $existingPage->slug = 'force-reset-test-existing';
        $existingPage->h1 = 'Existing Page To Be Reset';
        $existingPage->host = 'localhost.dev';
        $existingPage->locale = 'en';

        $this->em->persist($existingPage);

        // Edited in the admin after its file was written: only a forced import takes the file
        $editedPage = new Page();
        $editedPage->slug = 'force-reset-test-edited';
        $editedPage->h1 = 'Edited in the admin';
        $editedPage->host = 'localhost.dev';
        $editedPage->locale = 'en';
        $this->em->persist($editedPage);
        $this->em->flush();

        $editedPageId = $editedPage->id;
        $editedPagePath = $contentDir.'/force-reset-test-edited.md';
        file_put_contents($editedPagePath, "---\nh1: From the file\nlocale: en\n---\n\nFile content.");
        touch($editedPagePath, time() - 3600);
        $this->trackFile($editedPagePath);

        // Verify it exists
        $this->em->clear();

        $existingPageCheck = $this->pageRepo->findOneBy(['slug' => 'force-reset-test-existing', 'host' => 'localhost.dev']);
        self::assertNotNull($existingPageCheck, 'Existing page should exist before force import');

        // Create a content file for a NEW page only
        $newPagePath = $contentDir.'/force-reset-test-new.md';
        $newPageContent = <<<'YAML'
---
h1: New Page After Reset
locale: en
---

New page content.
YAML;
        file_put_contents($newPagePath, $newPageContent);
        touch($newPagePath, time() + 10);

        // Run import with force=true
        $this->pageSync->import('localhost.dev', force: true);

        // Assert: the page without a file was deleted, new page was imported
        $this->em->clear();

        $editedPageAfter = $this->pageRepo->findOneBy(['slug' => 'force-reset-test-edited', 'host' => 'localhost.dev']);
        self::assertNotNull($editedPageAfter);
        self::assertSame($editedPageId, $editedPageAfter->id);
        self::assertSame('From the file', $editedPageAfter->h1);

        $existingPageAfter = $this->pageRepo->findOneBy(['slug' => 'force-reset-test-existing', 'host' => 'localhost.dev']);
        self::assertNull($existingPageAfter, 'Existing page should be deleted on force import');

        $newPage = $this->pageRepo->findOneBy(['slug' => 'force-reset-test-new', 'host' => 'localhost.dev']);
        self::assertNotNull($newPage, 'New page should be imported after force reset');

        // Cleanup
        $this->em->remove($editedPageAfter);
        $this->em->remove($newPage);
        $this->em->flush();
        $this->trackFile($newPagePath);
    }

    public function testMinimalTranslationExportForNonMainLocale(): void
    {
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        $enPage = new Page();
        $enPage->slug = 'main-locale-export-en';
        $enPage->h1 = 'English';
        $enPage->host = 'localhost.dev';
        $enPage->locale = 'en';
        $enPage->mainContent = 'English';
        $enPage->publishedAt = new DateTime();

        $frPage = new Page();
        $frPage->slug = 'main-locale-export-fr';
        $frPage->h1 = 'Français';
        $frPage->host = 'localhost.dev';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Français';
        $frPage->publishedAt = new DateTime();

        $frCaPage = new Page();
        $frCaPage->slug = 'main-locale-export-fr-ca';
        $frCaPage->h1 = 'Français CA';
        $frCaPage->host = 'localhost.dev';
        $frCaPage->locale = 'fr-CA';
        $frCaPage->mainContent = 'Français canadien';
        $frCaPage->publishedAt = new DateTime();

        $this->em->persist($enPage);
        $this->em->persist($frPage);
        $this->em->persist($frCaPage);
        $this->em->flush();

        $enPage->addTranslation($frPage);
        $enPage->addTranslation($frCaPage);

        $this->em->flush();

        $enId = $enPage->id;
        $frId = $frPage->id;
        $frCaId = $frCaPage->id;

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        $enMd = file_get_contents($contentDir.'/main-locale-export-en.md');
        $frMd = file_get_contents($contentDir.'/main-locale-export-fr.md');
        $frCaMd = file_get_contents($contentDir.'/main-locale-export-fr-ca.md');

        // EN (main locale) should list both translations
        self::assertStringContainsString('main-locale-export-fr', $enMd);
        self::assertStringContainsString('main-locale-export-fr-ca', $enMd);

        // FR (non-main) should only list EN
        self::assertStringContainsString('main-locale-export-en', $frMd);
        self::assertStringNotContainsString('main-locale-export-fr-ca', $frMd);

        // FR-CA (non-main) should only list EN
        self::assertStringContainsString('main-locale-export-en', $frCaMd);
        self::assertStringNotContainsString('main-locale-export-fr', $frCaMd);

        // Delete pages and re-import to verify round-trip
        $this->em->clear();
        foreach ([$enId, $frId, $frCaId] as $id) {
            $p = $this->em->find(Page::class, $id);
            self::assertNotNull($p);
            foreach ($p->translations->toArray() as $t) {
                $p->removeTranslation($t);
            }

            $this->em->remove($p);
        }

        $this->em->flush();

        $this->pageSync->import('localhost.dev');
        $this->em->clear();

        $importedEn = $this->pageRepo->findOneBy(['slug' => 'main-locale-export-en', 'host' => 'localhost.dev']);
        $importedFr = $this->pageRepo->findOneBy(['slug' => 'main-locale-export-fr', 'host' => 'localhost.dev']);
        $importedFrCa = $this->pageRepo->findOneBy(['slug' => 'main-locale-export-fr-ca', 'host' => 'localhost.dev']);

        self::assertNotNull($importedEn);
        self::assertNotNull($importedFr);
        self::assertNotNull($importedFrCa);

        // All three should be mutually linked despite minimal export
        self::assertCount(2, $importedEn->translations);
        self::assertCount(2, $importedFr->translations);
        self::assertCount(2, $importedFrCa->translations);

        // Cleanup
        foreach ([$importedEn, $importedFr, $importedFrCa] as $p) {
            foreach ($p->translations->toArray() as $t) {
                $p->removeTranslation($t);
            }

            $this->em->remove($p);
        }

        $this->em->flush();
        $this->trackFile($contentDir.'/main-locale-export-en.md');
        $this->trackFile($contentDir.'/main-locale-export-fr.md');
        $this->trackFile($contentDir.'/main-locale-export-fr-ca.md');
    }

    public function testMinimalTranslationFallbackWhenNoMainLocaleInGroup(): void
    {
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Two non-main-locale pages linked together (no en page in the group)
        $frPage = new Page();
        $frPage->slug = 'no-main-fallback-fr';
        $frPage->h1 = 'Français';
        $frPage->host = 'localhost.dev';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Français';
        $frPage->publishedAt = new DateTime();

        $dePage = new Page();
        $dePage->slug = 'no-main-fallback-de';
        $dePage->h1 = 'Deutsch';
        $dePage->host = 'localhost.dev';
        $dePage->locale = 'de';
        $dePage->mainContent = 'Deutsch';
        $dePage->publishedAt = new DateTime();

        $this->em->persist($frPage);
        $this->em->persist($dePage);
        $this->em->flush();

        $frPage->addTranslation($dePage);
        $this->em->flush();

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        $frMd = file_get_contents($contentDir.'/no-main-fallback-fr.md');
        $deMd = file_get_contents($contentDir.'/no-main-fallback-de.md');

        // Both are non-main, but no main-locale page exists → fallback to full list
        self::assertStringContainsString('no-main-fallback-de', $frMd);
        self::assertStringContainsString('no-main-fallback-fr', $deMd);

        // Cleanup
        $frPage->removeTranslation($dePage);
        $this->em->remove($frPage);
        $this->em->remove($dePage);
        $this->em->flush();
        $this->trackFile($contentDir.'/no-main-fallback-fr.md');
        $this->trackFile($contentDir.'/no-main-fallback-de.md');
    }

    public function testEmptyLocaleTreatedAsMainLocale(): void
    {
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Page with empty locale (treated as main) linked to fr and de
        $mainPage = new Page();
        $mainPage->slug = 'empty-locale-main';
        $mainPage->h1 = 'Main';
        $mainPage->host = 'localhost.dev';
        $mainPage->locale = '';
        $mainPage->mainContent = 'Main content';
        $mainPage->publishedAt = new DateTime();

        $frPage = new Page();
        $frPage->slug = 'empty-locale-fr';
        $frPage->h1 = 'Français';
        $frPage->host = 'localhost.dev';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Français';
        $frPage->publishedAt = new DateTime();

        $dePage = new Page();
        $dePage->slug = 'empty-locale-de';
        $dePage->h1 = 'Deutsch';
        $dePage->host = 'localhost.dev';
        $dePage->locale = 'de';
        $dePage->mainContent = 'Deutsch';
        $dePage->publishedAt = new DateTime();

        $this->em->persist($mainPage);
        $this->em->persist($frPage);
        $this->em->persist($dePage);
        $this->em->flush();

        $mainPage->addTranslation($frPage);
        $mainPage->addTranslation($dePage);

        $this->em->flush();

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        $mainMd = file_get_contents($contentDir.'/empty-locale-main.md');
        $frMd = file_get_contents($contentDir.'/empty-locale-fr.md');
        $deMd = file_get_contents($contentDir.'/empty-locale-de.md');

        // Main (empty locale) should list both
        self::assertStringContainsString('empty-locale-fr', $mainMd);
        self::assertStringContainsString('empty-locale-de', $mainMd);

        // FR should only list the main page (empty locale = main)
        self::assertStringContainsString('empty-locale-main', $frMd);
        self::assertStringNotContainsString('empty-locale-de', $frMd);

        // DE should only list the main page
        self::assertStringContainsString('empty-locale-main', $deMd);
        self::assertStringNotContainsString('empty-locale-fr', $deMd);

        // Cleanup
        foreach ([$mainPage, $frPage, $dePage] as $p) {
            foreach ($p->translations->toArray() as $t) {
                $p->removeTranslation($t);
            }

            $this->em->remove($p);
        }

        $this->em->flush();
        $this->trackFile($contentDir.'/empty-locale-main.md');
        $this->trackFile($contentDir.'/empty-locale-fr.md');
        $this->trackFile($contentDir.'/empty-locale-de.md');
    }

    public function testMinimalTranslationExportWithCrossHost(): void
    {
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // EN (main locale) on localhost.dev, FR on localhost.dev, DE on another host
        $enPage = new Page();
        $enPage->slug = 'cross-minimal-en';
        $enPage->h1 = 'English';
        $enPage->host = 'localhost.dev';
        $enPage->locale = 'en';
        $enPage->mainContent = 'English';
        $enPage->publishedAt = new DateTime();

        $frPage = new Page();
        $frPage->slug = 'cross-minimal-fr';
        $frPage->h1 = 'Français';
        $frPage->host = 'localhost.dev';
        $frPage->locale = 'fr';
        $frPage->mainContent = 'Français';
        $frPage->publishedAt = new DateTime();

        $dePage = new Page();
        $dePage->slug = 'cross-minimal-de';
        $dePage->h1 = 'Deutsch';
        $dePage->host = 'pushword.piedweb.com';
        $dePage->locale = 'de';
        $dePage->mainContent = 'Deutsch';
        $dePage->publishedAt = new DateTime();

        $this->em->persist($enPage);
        $this->em->persist($frPage);
        $this->em->persist($dePage);
        $this->em->flush();

        $enPage->addTranslation($frPage);
        $enPage->addTranslation($dePage);

        $this->em->flush();

        // Export
        $this->pageSync->export('localhost.dev', true, $contentDir);

        $enMd = file_get_contents($contentDir.'/cross-minimal-en.md');
        $frMd = file_get_contents($contentDir.'/cross-minimal-fr.md');

        // EN (main) should list both FR and cross-host DE
        self::assertStringContainsString('cross-minimal-fr', $enMd);
        self::assertStringContainsString('pushword.piedweb.com/cross-minimal-de', $enMd);

        // FR (non-main) should only list EN (the local main-locale page), not the cross-host DE
        self::assertStringContainsString('cross-minimal-en', $frMd);
        self::assertStringNotContainsString('cross-minimal-de', $frMd);

        // Cleanup
        foreach ([$enPage, $frPage, $dePage] as $p) {
            foreach ($p->translations->toArray() as $t) {
                $p->removeTranslation($t);
            }

            $this->em->remove($p);
        }

        $this->em->flush();
        $this->trackFile($contentDir.'/cross-minimal-en.md');
        $this->trackFile($contentDir.'/cross-minimal-fr.md');
    }

    public function testExportDoesNotIncludeInheritedValues(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create parent page with template and custom property
        $parent = new Page();
        $parent->slug = 'inherit-parent';
        $parent->h1 = 'Parent';
        $parent->host = 'localhost.dev';
        $parent->template = 'parent_template.html.twig';
        $parent->setCustomProperty('mainImageFormat', 'wide');
        $parent->mainContent = 'Parent content';

        $this->em->persist($parent);
        $this->em->flush();

        // Create child page extending parent, with NO template or custom property
        $child = new Page();
        $child->slug = 'inherit-child';
        $child->h1 = 'Child';
        $child->host = 'localhost.dev';
        $child->extendedPage = $parent;
        $child->mainContent = 'Child content';

        $this->em->persist($child);
        $this->em->flush();

        // Verify inheritance works at entity level
        self::assertSame('parent_template.html.twig', $child->getTemplate());
        self::assertSame('wide', $child->getCustomProperty('mainImageFormat'));

        $this->pageSync->export('localhost.dev', true, $contentDir);

        // Read exported child .md file
        $childMdPath = $contentDir.'/inherit-child.md';
        self::assertFileExists($childMdPath);
        $childContent = file_get_contents($childMdPath);

        // Exported child should NOT contain inherited template
        self::assertStringNotContainsString('parent_template', $childContent, 'Exported child should not contain inherited template');

        // Exported child should NOT contain inherited custom property
        self::assertStringNotContainsString('mainImageFormat', $childContent, 'Exported child should not contain inherited custom property');

        // But exported parent should have its own template
        $parentMdPath = $contentDir.'/inherit-parent.md';
        self::assertFileExists($parentMdPath);
        $parentContent = file_get_contents($parentMdPath);
        self::assertStringContainsString('parent_template', $parentContent, 'Parent export should contain its own template');
        self::assertStringContainsString('mainImageFormat', $parentContent, 'Parent export should contain its own custom property');

        // Cleanup
        $this->em->remove($child);
        $this->em->remove($parent);
        $this->em->flush();
        $this->trackFile($childMdPath);
        $this->trackFile($parentMdPath);
    }

    /**
     * Test: Import preserves file timestamp (skipAutoTimestamp prevents drift).
     *
     * When importing a page from a flat file, the page's updatedAt should match
     * the file's mtime, NOT be reset to "now" by PageListener::preUpdate().
     */
    public function testImportPreservesFileTimestamp(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create a page in DB
        $page = new Page();
        $page->slug = 'timestamp-preserve-test';
        $page->h1 = 'Timestamp Test';
        $page->host = 'localhost.dev';
        $page->locale = 'en';
        $page->mainContent = 'Original content';
        $page->publishedAt = new DateTime('-1 day');

        $this->em->persist($page);
        $this->em->flush();

        // Export to create the .md file
        $this->pageSync->export('localhost.dev', true, $contentDir);

        $mdFilePath = $contentDir.'/timestamp-preserve-test.md';
        self::assertFileExists($mdFilePath);

        // Modify the file content and set a specific mtime ahead of the DB's updatedAt
        $targetTimestamp = $page->updatedAt->getTimestamp() + 10; // @phpstan-ignore method.nonObject
        $content = file_get_contents($mdFilePath);
        $content = str_replace('Original content', 'Updated content', $content);
        file_put_contents($mdFilePath, $content);
        touch($mdFilePath, $targetTimestamp);

        // Import — PageListener::preUpdate() should NOT overwrite updatedAt
        $this->pageSync->import('localhost.dev');

        $this->em->clear();
        $importedPage = $this->pageRepo->findOneBy(['slug' => 'timestamp-preserve-test', 'host' => 'localhost.dev']);
        self::assertNotNull($importedPage);

        // updatedAt should match file mtime, not current time
        self::assertSame($targetTimestamp, $importedPage->updatedAt->getTimestamp(), // @phpstan-ignore method.nonObject
            'updatedAt should match file mtime, not be reset to now by PageListener');

        // Cleanup
        $this->em->remove($importedPage);
        $this->em->flush();
        $this->trackFile($mdFilePath);
    }

    /**
     * Test: No false conflict when file and DB have identical content but different timestamps.
     *
     * After export + import cycle, touching the file should not trigger a conflict
     * because the content comparison layer detects that file and DB are identical.
     */
    public function testNoFalseConflictWhenContentIdentical(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        /** @var SyncStateManager $stateManager */
        $stateManager = self::getContainer()->get(SyncStateManager::class);

        // Create a page and export it (this also records an export sync timestamp)
        $page = new Page();
        $page->slug = 'no-false-conflict-test';
        $page->h1 = 'No False Conflict';
        $page->host = 'localhost.dev';
        $page->locale = 'en';
        $page->mainContent = 'Same content';
        $page->publishedAt = new DateTime('-1 day');

        $this->em->persist($page);
        $this->em->flush();

        $this->pageSync->export('localhost.dev', true, $contentDir);

        $mdFilePath = $contentDir.'/no-false-conflict-test.md';
        self::assertFileExists($mdFilePath);

        // Touch file (content unchanged) to simulate timestamp drift. The mtime is set
        // ahead explicitly rather than by sleeping past the filesystem's 1s granularity.
        touch($mdFilePath, time() + 2);

        // Also bump DB updatedAt to simulate the false-conflict scenario
        // (both sides appear modified since last sync, but content is the same)
        $page->updatedAt = new DateTime();
        $this->em->flush();

        $conflicts = $stateManager->getConflicts('localhost.dev');
        $conflictsBefore = \count($conflicts);

        // mustImport triggers isFileNewer which calls resolvePageConflict with content
        $this->pageSync->mustImport('localhost.dev');

        // Check no new conflicts were recorded
        $conflictsAfter = $stateManager->getConflicts('localhost.dev');
        self::assertCount(
            $conflictsBefore,
            $conflictsAfter,
            'No new conflict should be recorded when content is identical'
        );

        // Cleanup
        $this->em->clear();
        $page = $this->pageRepo->findOneBy(['slug' => 'no-false-conflict-test', 'host' => 'localhost.dev']);
        if (null !== $page) {
            $this->em->remove($page);
            $this->em->flush();
        }

        $this->trackFile($mdFilePath);
    }

    public function testPageSlugFilterImportsOnlyTargetedPage(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        $pageA = new Page();
        $pageA->slug = 'slug-filter-a';
        $pageA->h1 = 'Page A';
        $pageA->host = 'localhost.dev';
        $pageA->locale = 'en';
        $pageA->mainContent = 'Content A';
        $pageA->publishedAt = new DateTime();

        $pageB = new Page();
        $pageB->slug = 'slug-filter-b';
        $pageB->h1 = 'Page B';
        $pageB->host = 'localhost.dev';
        $pageB->locale = 'en';
        $pageB->mainContent = 'Content B';
        $pageB->publishedAt = new DateTime();

        $this->em->persist($pageA);
        $this->em->persist($pageB);
        $this->em->flush();

        // Export both to create .md files
        $this->pageSync->export('localhost.dev', true, $contentDir);
        $pathA = $contentDir.'/slug-filter-a.md';
        $pathB = $contentDir.'/slug-filter-b.md';
        self::assertFileExists($pathA);
        self::assertFileExists($pathB);

        // Update only page A's .md file
        $updatedContent = <<<'MD'
---
h1: Page A Updated
locale: en
---

Updated content.
MD;
        file_put_contents($pathA, $updatedContent);
        touch($pathA, time() + 10);

        // Remove page A from DB to simulate it being re-imported
        $this->em->remove($pageA);
        $this->em->remove($pageB);
        $this->em->flush();
        $this->em->clear();

        // Import only slug-filter-a
        $this->pageSync->import('localhost.dev', false, ['slug-filter-a']);

        $this->em->clear();
        $importedA = $this->pageRepo->findOneBy(['slug' => 'slug-filter-a', 'host' => 'localhost.dev']);
        $importedB = $this->pageRepo->findOneBy(['slug' => 'slug-filter-b', 'host' => 'localhost.dev']);

        self::assertNotNull($importedA, 'Targeted page should be imported');
        self::assertSame('Page A Updated', $importedA->h1, 'Updated content should be reflected');
        self::assertNull($importedB, 'Non-targeted page should not be imported');

        // Cleanup
        $this->em->remove($importedA);
        $this->em->flush();

        $this->trackFile($pathA);
        $this->trackFile($pathB);
    }

    public function testPageSlugFilterDoesNotDeleteOtherPages(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        // Create two pages in DB, export them so .md files exist
        $pageA = new Page();
        $pageA->slug = 'no-delete-filter-a';
        $pageA->h1 = 'Page A';
        $pageA->host = 'localhost.dev';
        $pageA->locale = 'en';
        $pageA->mainContent = 'Content A';
        $pageA->publishedAt = new DateTime();

        $pageB = new Page();
        $pageB->slug = 'no-delete-filter-b';
        $pageB->h1 = 'Page B';
        $pageB->host = 'localhost.dev';
        $pageB->locale = 'en';
        $pageB->mainContent = 'Content B';
        $pageB->publishedAt = new DateTime();

        $this->em->persist($pageA);
        $this->em->persist($pageB);
        $this->em->flush();

        $this->pageSync->export('localhost.dev', true, $contentDir);
        $pathA = $contentDir.'/no-delete-filter-a.md';
        $pathB = $contentDir.'/no-delete-filter-b.md';
        self::assertFileExists($pathA);
        self::assertFileExists($pathB);

        // Delete page B's .md file — a full import would delete B from DB
        unlink($pathB);

        // Import only page A (filtered) — page B should survive despite missing .md
        $this->pageSync->import('localhost.dev', false, ['no-delete-filter-a']);

        $this->em->clear();
        $survivingB = $this->pageRepo->findOneBy(['slug' => 'no-delete-filter-b', 'host' => 'localhost.dev']);
        self::assertNotNull($survivingB, 'Page B should not be deleted during a filtered import');

        // Cleanup
        foreach (['no-delete-filter-a', 'no-delete-filter-b'] as $slug) {
            $page = $this->pageRepo->findOneBy(['slug' => $slug, 'host' => 'localhost.dev']);
            if ($page instanceof Page) {
                $this->em->remove($page);
            }
        }

        $this->em->flush();
        $this->trackFile($pathA);
    }

    /** `--page --force`: the named file wins over a newer edit, the other pages stay as they are. */
    public function testForcedTargetedImportOverwritesOnlyTheNamedPage(): void
    {
        $contentDir = self::getContainer()->get(FlatFileContentDirFinder::class)->get('localhost.dev');
        $pages = [];
        foreach (['force-target-a', 'force-target-b'] as $slug) {
            $pages[$slug] = $page = new Page();
            $page->slug = $slug;
            $page->h1 = 'Edited in the admin';
            $page->host = 'localhost.dev';
            $page->locale = 'en';
            $this->em->persist($page);

            $path = $contentDir.'/'.$slug.'.md';
            file_put_contents($path, "---\nh1: From the file\nlocale: en\n---\n\nFile content.");
            touch($path, time() - 3600);
            $this->trackFile($path);
        }

        $this->em->flush();
        $ids = array_map(static fn (Page $page): ?int => $page->id, $pages);
        $this->em->clear();

        $this->pageSync->import('localhost.dev', true, ['force-target-a']);
        $this->em->clear();

        foreach (['force-target-a' => 'From the file', 'force-target-b' => 'Edited in the admin'] as $slug => $h1) {
            $page = $this->pageRepo->findOneBy(['slug' => $slug, 'host' => 'localhost.dev']);
            self::assertNotNull($page);
            self::assertSame($ids[$slug], $page->id);
            self::assertSame($h1, $page->h1);
            $this->em->remove($page);
        }

        $this->em->flush();
    }

    /** A typo in a file must not cost its page, even on a forced import. */
    public function testForcedImportLeavesThePageOfAnUnreadableFileUntouched(): void
    {
        $contentDir = self::getContainer()->get(FlatFileContentDirFinder::class)->get('localhost.dev');

        $page = new Page();
        $page->slug = 'force-yaml-error';
        $page->h1 = 'Kept';
        $page->host = 'localhost.dev';
        $page->locale = 'en';
        $this->em->persist($page);
        $this->em->flush();

        $pageId = $page->id;
        $this->pageSync->export('localhost.dev', true, $contentDir);
        $path = $contentDir.'/force-yaml-error.md';
        file_put_contents($path, "---\nh1: [unclosed\n---\n\nBroken.");
        $this->trackFile($path);
        $this->em->clear();

        $this->pageSync->import('localhost.dev', force: true);
        $this->em->clear();

        $kept = $this->pageRepo->findOneBy(['slug' => 'force-yaml-error', 'host' => 'localhost.dev']);
        self::assertNotNull($kept);
        self::assertSame($pageId, $kept->id);
        self::assertSame('Kept', $kept->h1);

        $this->em->remove($kept);
        $this->em->flush();
    }

    /**
     * A page imported from a flat file has no authenticated user, so editedBy
     * stays null; editMessage records the flat origin to keep it traceable.
     */
    public function testFlatImportRecordsEditMessageOrigin(): void
    {
        /** @var FlatFileContentDirFinder $contentDirFinder */
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('localhost.dev');

        $mdPath = $contentDir.'/flat-origin-test.md';
        file_put_contents($mdPath, "---\nh1: Flat Origin Test\n---\n\nBody from flat file.\n");
        $this->trackFile($mdPath);

        $this->pageSync->import('localhost.dev');

        $this->em->clear();
        $page = $this->pageRepo->findOneBy(['slug' => 'flat-origin-test', 'host' => 'localhost.dev']);
        self::assertNotNull($page, 'Flat file should be imported as a page');
        self::assertNull($page->editedBy, 'No authenticated user in CLI context');
        self::assertSame('Imported via pw:flat:sync from flat-origin-test.md', $page->editMessage);

        $this->em->remove($page);
        $this->em->flush();
    }
}
