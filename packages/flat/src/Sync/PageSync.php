<?php

declare(strict_types=1);

namespace Pushword\Flat\Sync;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Pushword\Core\Cache\PageCacheSuppressor;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Site\SiteConfig;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\Exporter\PageExporter;
use Pushword\Flat\Exporter\RedirectionExporter;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\Importer\PageImporter;
use Pushword\Flat\Importer\RedirectionImporter;
use Spatie\YamlFrontMatter\Document;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Component\Yaml\Exception\ParseException;

final class PageSync
{
    /**
     * Content subdirectories owned by sibling entity syncs (e.g. SnippetSync's
     * `pw-snippets/`). They hold their own Markdown files and must never be
     * walked as pages.
     *
     * @var string[]
     */
    private const array RESERVED_DIRS = [SnippetSync::DIR];

    private int $deletedCount = 0;

    /** @var string[] */
    private array $yamlErrorSlugs = [];

    private ?OutputInterface $output = null;

    private ?Stopwatch $stopwatch = null;

    public function __construct(
        private readonly SiteRegistry $apps,
        private readonly FlatFileContentDirFinder $contentDirFinder,
        private readonly PageImporter $pageImporter,
        private readonly PageExporter $pageExporter,
        private readonly RedirectionExporter $redirectionExporter,
        private readonly RedirectionImporter $redirectionImporter,
        private readonly PageRepository $pageRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly SyncStateManager $stateManager,
        private readonly ConflictResolver $conflictResolver,
        private readonly PageCacheSuppressor $cacheSuppressor,
        /** @var string[] */
        private readonly array $excludeFiles = [],
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function setOutput(?OutputInterface $output): void
    {
        $this->output = $output;
        $this->pageExporter->setOutput($output);
        $this->conflictResolver->setOutput($output);
    }

    public function setStopwatch(?Stopwatch $stopwatch): void
    {
        $this->stopwatch = $stopwatch;
    }

    /** @param string[] $pageSlugs */
    public function sync(?string $host = null, bool $forceExport = false, ?string $exportDir = null, array $pageSlugs = []): void
    {
        $this->stopwatch?->start('page.detection');
        $shouldImport = ! $forceExport && $this->mustImport($host);
        $this->stopwatch?->stop('page.detection');

        if ($shouldImport) {
            $this->import($host, false, $pageSlugs);

            return;
        }

        $this->export($host, $forceExport, $exportDir, $pageSlugs);
    }

    /** @param string[] $pageSlugs */
    public function import(?string $host = null, bool $force = false, array $pageSlugs = []): void
    {
        $this->cacheSuppressor->suppress(fn () => $this->doImport($host, $force, $pageSlugs));
    }

    /** @param string[] $pageSlugs */
    private function doImport(?string $host, bool $force, array $pageSlugs): void
    {
        $this->resetImport();
        $mainHost = $this->resolveApp($host)->getMainHost();
        $contentDir = $this->contentDirFinder->get($mainHost);

        // 1. Import redirections from redirection.csv (skip for targeted page sync)
        if ([] === $pageSlugs) {
            $this->redirectionImporter->reset();
            $this->redirectionImporter->loadIndex($contentDir);
            if ($this->redirectionImporter->hasIndexData()) {
                $this->redirectionImporter->importAll();
            }
        }

        // 2. Collect .md files, filtered by target slugs when specified
        $files = $this->collectMarkdownFiles($contentDir);

        if ([] !== $pageSlugs) {
            $slugSet = array_flip($pageSlugs);
            $files = array_filter($files, fn (string $path): bool => isset($slugSet[$this->pageImporter->filePathToSlug($path)]));
        }

        // 3. Import .md files with progress (only show actually imported files)
        foreach ($files as $path) {
            $lastEditDateTime = new DateTime()->setTimestamp((int) filemtime($path));

            try {
                $imported = $this->pageImporter->import($path, $lastEditDateTime, $force);
            } catch (ParseException $e) {
                $relativePath = str_replace($contentDir.'/', '', $path);
                $this->output?->writeln(\sprintf(
                    '<error>YAML error in %s (line %d): %s</error>',
                    $relativePath,
                    $e->getParsedLine(),
                    $e->getMessage(),
                ));
                $this->logger?->error('YAML parse error in {file}: {message}', [
                    'file' => $path,
                    'message' => $e->getMessage(),
                ]);
                $this->yamlErrorSlugs[] = $this->pageImporter->filePathToSlug($path);

                continue;
            }

            if ($imported) {
                $relativePath = str_replace($contentDir.'/', '', $path);
                $this->output?->writeln(\sprintf('Imported %s', $relativePath));
            }
        }

        $this->pageImporter->finishImport();

        // Reuse pages loaded by finishImport() to avoid extra findByHost queries
        $allPages = $this->pageImporter->getLoadedPages() ?? $this->pageRepository->findByHost($mainHost);

        // 4. Delete pages that no longer have .md files (skip for targeted page sync).
        // A host without any file lives in the database alone: nothing to delete, and a first
        // file, written for a new page, would have the next import delete all the others.
        $newPages = [];
        if ([] === $pageSlugs && ($this->pageImporter->hasImportedPages() || $this->redirectionImporter->hasIndexData())) {
            // Forced, the import mirrors the files whatever the admin did since
            $lastSyncTime = $force ? 0 : $this->stateManager->getLastSyncTime('page', $mainHost);
            $newPages = array_filter($allPages, static fn (Page $page): bool => SyncStateManager::isNewSince($lastSyncTime, $page->createdAt));
            $allPages = $this->deleteMissingPages($allPages, $newPages);
        }

        // 5. Regenerate index.csv to reflect the current database state
        $this->regenerateIndex($contentDir, $allPages, $newPages);

        // 6. Record import in sync state
        $this->stateManager->recordImport('page', $mainHost);
    }

    /** An export starts from here too: its host imported nothing, whatever the previous one did. */
    private function resetImport(): void
    {
        $this->pageImporter->resetImport();
        $this->deletedCount = 0;
        $this->yamlErrorSlugs = [];
    }

    /**
     * Collect all markdown files recursively from a directory.
     *
     * @return string[]
     */
    private function collectMarkdownFiles(string $dir): array
    {
        if (! file_exists($dir)) {
            return [];
        }

        $files = [];

        /** @var string[] $entries */
        $entries = scandir($dir);
        foreach ($entries as $entry) {
            if (\in_array($entry, ['.', '..'], true)) {
                continue;
            }

            // Skip backup files (ending with ~)
            if (str_ends_with($entry, '~')) {
                continue;
            }

            // Skip conflict backup files
            if (str_contains($entry, '~conflict-')) {
                continue;
            }

            // Skip excluded files
            if (\in_array($entry, $this->excludeFiles, true)) {
                continue;
            }

            $path = $dir.'/'.$entry;
            if (is_dir($path)) {
                if (\in_array($entry, self::RESERVED_DIRS, true)) {
                    continue;
                }

                $files = [...$files, ...$this->collectMarkdownFiles($path)];

                continue;
            }

            if (str_ends_with($path, '.md') && ! str_ends_with($path, '.pending.md')) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /**
     * Regenerate index CSV and re-export imported pages.
     * Only re-exports pages that were actually imported (not the full dataset), and the new
     * ones: left without a file, the next import would delete them.
     *
     * @param Page[] $allPages Pre-loaded pages from the import cycle
     * @param Page[] $newPages Those created since the last sync
     */
    private function regenerateIndex(string $contentDir, array $allPages, array $newPages): void
    {
        $this->pageExporter->exportDir = $contentDir;
        $newSlugs = array_map(static fn (Page $page): string => $page->slug, array_values($newPages));
        $this->pageExporter->exportPagesSubset([...$this->pageImporter->getImportedSlugs(), ...$newSlugs], $allPages);

        if (array_any($newPages, static fn (Page $page): bool => $page->hasRedirection())) {
            $this->redirectionExporter->exportDir = $contentDir;
            $this->redirectionExporter->exportRedirections($allPages);
        }
    }

    /** @param string[] $pageSlugs */
    public function export(?string $host = null, bool $force = false, ?string $exportDir = null, array $pageSlugs = []): void
    {
        $this->resetImport();
        $app = $this->resolveApp($host);
        $targetDir = $exportDir ?? $this->contentDirFinder->get($app->getMainHost());

        // Export pages (.md files + index.csv + index.draft.csv)
        $this->pageExporter->exportDir = $targetDir;
        $pages = [] !== $pageSlugs
            ? $this->pageExporter->exportPagesSubset($pageSlugs)
            : $this->pageExporter->exportPages($force);

        // Export redirections (redirection.csv)
        $this->redirectionExporter->exportDir = $targetDir;
        $this->redirectionExporter->exportRedirections($pages);

        // Record export in sync state
        $this->stateManager->recordExport('page', $app->getMainHost());
    }

    /**
     * Whether the flat mirror already reflects the database, so an export would
     * rewrite nothing. The counterpart of {@see self::mustImport()} for callers that
     * export defensively — a snapshot download, say — rather than on a known change.
     */
    public function isMirrorCurrent(?string $host = null): bool
    {
        $app = $this->resolveApp($host);
        $targetDir = $this->contentDirFinder->get($app->getMainHost());

        // Both halves of what export() writes: the pages, and redirection.csv.
        return $this->pageExporter->isMirrorCurrent($targetDir)
            && $this->redirectionExporter->isMirrorCurrent($targetDir);
    }

    public function mustImport(?string $host = null): bool
    {
        $app = $this->resolveApp($host);
        $mainHost = $app->getMainHost();
        $contentDir = $this->contentDirFinder->get($mainHost);
        $lastSyncTime = $this->stateManager->getLastSyncTime('page', $mainHost);

        // Fast path: when we have a sync baseline, use filemtime only (no YAML parsing)
        if ($lastSyncTime > 0) {
            return $this->hasNewerFilesFast($contentDir, $lastSyncTime);
        }

        // Slow path (first sync): full YAML-based detection with slug matching
        $pages = $this->pageRepository->findByHost($mainHost);
        $slugIndex = [];
        foreach ($pages as $page) {
            $slugIndex[$page->slug] = $page;
        }

        $lastSyncTime = $this->stateManager->getLastSyncTime('page', $mainHost);

        return $this->hasNewerFiles($contentDir, $mainHost, $slugIndex, $lastSyncTime);
    }

    /**
     * Fast direction detection using only filemtime comparison.
     * Used when lastSyncTime > 0 (not first sync).
     */
    private function hasNewerFilesFast(string $dir, int $lastSyncTime): bool
    {
        if (! file_exists($dir)) {
            return false;
        }

        /** @var string[] $entries */
        $entries = scandir($dir);
        foreach ($entries as $entry) {
            if (\in_array($entry, ['.', '..'], true)) {
                continue;
            }

            if (\in_array($entry, $this->excludeFiles, true)) {
                continue;
            }

            if (str_ends_with($entry, '~')) {
                continue;
            }

            if (str_contains($entry, '~conflict-')) {
                continue;
            }

            $path = $dir.'/'.$entry;
            if (is_dir($path)) {
                if (\in_array($entry, self::RESERVED_DIRS, true)) {
                    continue;
                }

                if ($this->hasNewerFilesFast($path, $lastSyncTime)) {
                    return true;
                }

                continue;
            }

            if (! str_ends_with($entry, '.md') && ! str_ends_with($entry, '.csv')) {
                continue;
            }

            if (str_ends_with($entry, '.pending.md')) {
                continue;
            }

            if (filemtime($path) > $lastSyncTime) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, Page> $slugIndex
     */
    private function hasNewerFiles(string $dir, string $host, array $slugIndex, int $lastSyncTime): bool
    {
        if (! file_exists($dir)) {
            return false;
        }

        /** @var string[] $files */
        $files = scandir($dir);
        foreach ($files as $file) {
            if (\in_array($file, ['.', '..'], true)) {
                continue;
            }

            if (\in_array($file, $this->excludeFiles, true)) {
                continue;
            }

            $path = $dir.'/'.$file;
            if (is_dir($path)) {
                if (\in_array($file, self::RESERVED_DIRS, true)) {
                    continue;
                }

                if ($this->hasNewerFiles($path, $host, $slugIndex, $lastSyncTime)) {
                    return true;
                }

                continue;
            }

            if ($this->isFileNewer($path, $slugIndex, $lastSyncTime)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, Page> $slugIndex
     */
    private function isFileNewer(string $filePath, array $slugIndex, int $lastSyncTime): bool
    {
        if (str_ends_with($filePath, RedirectionExporter::INDEX_FILE)) {
            return $this->isCsvFileNewer($filePath, $lastSyncTime);
        }

        if (! str_ends_with($filePath, '.md') || str_ends_with($filePath, '.pending.md')) {
            return false;
        }

        // Fast path: if file hasn't changed since last sync, skip expensive YAML parsing
        if ($lastSyncTime > 0 && (int) filemtime($filePath) <= $lastSyncTime) {
            return false;
        }

        try {
            $document = $this->pageImporter->getDocumentFromFile($filePath);
        } catch (ParseException) {
            return true; // Trigger import where the error will be reported
        }

        if (! $document instanceof Document) {
            return true;
        }

        $slug = $this->pageImporter->getSlug($filePath, $document);
        $page = $slugIndex[$slug] ?? null;

        if (null === $page) {
            return true;
        }

        $lastEditDateTime = new DateTime()->setTimestamp((int) filemtime($filePath));

        // Check for conflicts using the last sync time
        if ($lastSyncTime > 0) {
            $lastSyncAt = new DateTime('@'.$lastSyncTime);
            $bothModified = $lastEditDateTime > $lastSyncAt && $page->updatedAt > $lastSyncAt;

            // Only read content when both sides modified (expensive, skip for one-sided changes)
            $fileContent = null;
            $dbContent = null;
            if ($bothModified) {
                $readResult = @file_get_contents($filePath);
                $fileContent = false !== $readResult ? $readResult : null;
                $dbContent = $this->pageExporter->generatePageContent($page);
            }

            $conflict = $this->conflictResolver->resolvePageConflict(
                $page,
                $filePath,
                $lastEditDateTime,
                $lastSyncAt,
                $fileContent,
                $dbContent,
            );

            if ($conflict['hasConflict']) {
                return 'flat' === $conflict['winner'];
            }
        }

        return $lastEditDateTime > $page->updatedAt;
    }

    private function isCsvFileNewer(string $filePath, int $lastSyncTime): bool
    {
        if (0 === $lastSyncTime) {
            return true;
        }

        return filemtime($filePath) > $lastSyncTime;
    }

    /**
     * Break the self-referential parent and variant links, and flush, before any
     * remove(): the preRemove listener also nulls them, but an UPDATE queued on an
     * entity that is itself scheduled for deletion is dropped by the unit of work,
     * so deleting a parent and its child in the same flush would violate the
     * self-referencing foreign keys.
     *
     * @param Page[] $pages
     */
    private function breakSelfReferentialLinks(array $pages): void
    {
        foreach ($pages as $page) {
            if (null !== $page->parentPage) {
                $page->parentPage = null;
            }

            if (null !== $page->variantOf) {
                $page->variantOf = null;
            }
        }

        $this->entityManager->flush();
    }

    /**
     * Delete pages that exist in DB but have no corresponding .md file or redirection.csv entry.
     *
     * @param Page[] $allPages Pre-loaded pages for this host
     * @param Page[] $newPages Those created since the last sync, kept
     *
     * @return Page[] The remaining pages
     */
    private function deleteMissingPages(array $allPages, array $newPages): array
    {
        $importedSlugSet = array_flip($this->pageImporter->getImportedSlugs());
        $redirectionSlugSet = array_flip($this->redirectionImporter->getImportedSlugs());
        $yamlErrorSlugSet = array_flip($this->yamlErrorSlugs);

        $pagesToDelete = [];
        foreach ($allPages as $key => $page) {
            if (isset($newPages[$key])) {
                continue;
            }

            $slug = $page->slug;

            // Skip if page was imported from .md file
            if (isset($importedSlugSet[$slug])) {
                continue;
            }

            // Skip if page is a redirection imported from redirection.csv
            if (isset($redirectionSlugSet[$slug])) {
                continue;
            }

            // Skip if page's flat file had a YAML error (don't delete due to a typo)
            if (isset($yamlErrorSlugSet[$slug])) {
                continue;
            }

            $pagesToDelete[$key] = $page;
        }

        if ([] !== $pagesToDelete) {
            $this->breakSelfReferentialLinks($pagesToDelete);
        }

        foreach ($pagesToDelete as $page) {
            $this->logger?->info('Deleting page `'.$page->slug.'`');
            $this->output?->writeln(\sprintf('<comment>Deleting page %s</comment>', $page->slug));
            ++$this->deletedCount;
            $this->entityManager->remove($page);
        }

        $this->entityManager->flush();

        return array_diff_key($allPages, $pagesToDelete);
    }

    private function resolveApp(?string $host): SiteConfig
    {
        return null !== $host
            ? $this->apps->switchSite($host)->get()
            : $this->apps->get();
    }

    public function getImportedCount(): int
    {
        return $this->pageImporter->getImportedCount();
    }

    public function getSkippedCount(): int
    {
        return $this->pageImporter->getSkippedCount();
    }

    public function getDeletedCount(): int
    {
        return $this->deletedCount;
    }

    public function getExportedCount(): int
    {
        return $this->pageExporter->getExportedCount();
    }

    public function getExportSkippedCount(): int
    {
        return $this->pageExporter->getSkippedCount();
    }

    public function getYamlErrorCount(): int
    {
        return \count($this->yamlErrorSlugs);
    }

    /**
     * @return array{invalid: array<string, list<string>>, undeclared: array<string, int>, missing_required: array<string, int>}
     */
    public function getSchemaReport(): array
    {
        return $this->pageImporter->getSchemaReport();
    }
}
