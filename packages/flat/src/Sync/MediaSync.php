<?php

declare(strict_types=1);

namespace Pushword\Flat\Sync;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Core\Site\SiteConfig;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\Exporter\MediaExporter;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\Importer\MediaImporter;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The library and media.csv belong to every host: the first one of a run syncs them for
 * the others, until {@see self::reset()} opens the next run.
 */
final class MediaSync implements ResetInterface
{
    private int $deletedCount = 0;

    private bool $storageImported = false;

    private bool $csvExported = false;

    /** @var array{result: bool, lastSyncTime: int}|null */
    private ?array $globalMediaDirScanCache = null;

    /** @var array<string, Media>|null */
    private ?array $mediaIndexCache = null;

    private ?OutputInterface $output = null;

    private ?Stopwatch $stopwatch = null;

    public function __construct(
        private readonly SiteRegistry $apps,
        private readonly FlatFileContentDirFinder $contentDirFinder,
        private readonly MediaImporter $mediaImporter,
        private readonly MediaExporter $mediaExporter,
        private readonly MediaRepository $mediaRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly SyncStateManager $stateManager,
        private readonly MediaStorageAdapter $mediaStorage,
        private readonly string $mediaDir,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function setOutput(?OutputInterface $output): void
    {
        $this->output = $output;
        $this->mediaExporter->setOutput($output);
    }

    public function setStopwatch(?Stopwatch $stopwatch): void
    {
        $this->stopwatch = $stopwatch;
    }

    public function reset(): void
    {
        $this->storageImported = false;
        $this->csvExported = false;
        $this->globalMediaDirScanCache = null;
        $this->mediaIndexCache = null;
    }

    public function sync(?string $host = null, bool $forceExport = false, ?string $exportDir = null): void
    {
        $this->stopwatch?->start('media.detection');
        $shouldImport = ! $forceExport && $this->mustImport($host);
        $this->stopwatch?->stop('media.detection');

        if ($shouldImport) {
            $this->exportPendingEdits($host);
            $this->import($host);

            return;
        }

        $this->export($host, $forceExport, $exportDir);
    }

    /**
     * A new file is enough to import, and an import brings the database back to media.csv.
     * Unless someone edited that file, it is written again first: what the admin changed
     * since the last export would be reverted.
     */
    private function exportPendingEdits(?string $host): void
    {
        $lastSyncTime = $this->stateManager->getLastSyncTime('media', $this->resolveApp($host)->getMainHost());
        if (! $this->storageImported && 0 < $lastSyncTime && ! $this->isCsvNewerThan($lastSyncTime)) {
            $this->regenerateIndex();
        }
    }

    public function import(?string $host = null): void
    {
        $this->resetCounts();
        $app = $this->resolveApp($host);
        $contentDir = $this->contentDirFinder->get($app->getMainHost());
        $localMediaDir = $contentDir.'/media';
        $localFiles = $this->collectMediaFiles($localMediaDir);
        if ($this->storageImported && [] === $localFiles) {
            $this->stateManager->recordImport('media', $app->getMainHost());

            return;
        }

        // 1. Parse CSV index from content base dir
        $this->mediaImporter->resetIndex();
        $this->mediaImporter->loadIndex($this->getCsvPath());

        // 2. Validate files exist
        if ($this->mediaImporter->hasIndexData()) {
            $this->mediaImporter->validateFilesExist($this->mediaDir);

            if (file_exists($localMediaDir)) {
                $this->mediaImporter->validateFilesExist($localMediaDir);
            }
        }

        // 3. Delete media removed from CSV (before importing new files)
        $this->deleteMissingMedia();
        $this->mediaImporter->finishImport();

        // 4. Import storage files via Flysystem (works for both local and remote)
        // Storage is global (not per-host), so only scan and import once across all hosts
        if (! $this->storageImported) {
            $this->mediaImporter->preloadMedia();
            $storageFiles = $this->collectStorageMediaFiles();
            $storageProgressBar = $this->createProgressBar(\count($storageFiles));
            $storageProgressBar?->start();

            foreach ($storageFiles as $fileName) {
                $storageProgressBar?->setMessage(basename($fileName));
                $lastModified = $this->mediaStorage->lastModified($fileName);
                $lastEditDateTime = new DateTime()->setTimestamp($lastModified);
                $this->mediaImporter->importFromStorage($fileName, $lastEditDateTime);
                $storageProgressBar?->advance();
            }

            if ($storageProgressBar instanceof ProgressBar) {
                $storageProgressBar->finish();
                $this->output?->writeln('');
            }

            $this->storageImported = true;
            $this->mediaImporter->finishImport();
        }

        // 5. Import local content dir files (flat content directory)
        $localProgressBar = $this->createProgressBar(\count($localFiles));
        $localProgressBar?->start();

        foreach ($localFiles as $path) {
            $localProgressBar?->setMessage(basename($path));
            $lastEditDateTime = new DateTime()->setTimestamp((int) filemtime($path));
            $this->mediaImporter->import($path, $lastEditDateTime);
            $localProgressBar?->advance();
        }

        if ($localProgressBar instanceof ProgressBar) {
            $localProgressBar->finish();
            $this->output?->writeln('');
        }

        $this->mediaImporter->finishImport();

        // 6. Regenerate media.csv to reflect the current database state
        $this->regenerateIndex();

        // 7. Record import in sync state
        $this->stateManager->recordImport('media', $app->getMainHost());
    }

    /**
     * Collect all media files recursively from a directory.
     *
     * @return string[]
     */
    private function collectMediaFiles(string $dir): array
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

            if ($this->isLockOrTempFile($entry)) {
                continue;
            }

            $path = $dir.'/'.$entry;
            if (is_dir($path)) {
                $files = [...$files, ...$this->collectMediaFiles($path)];

                continue;
            }

            $files[] = $path;
        }

        return $files;
    }

    /**
     * Collect media files from Flysystem storage (works for both local and remote).
     *
     * @return string[] Storage-relative file paths
     */
    private function collectStorageMediaFiles(): array
    {
        $this->output?->writeln('Collecting media files from storage...');

        $files = [];
        foreach ($this->mediaStorage->listContents('', true) as $item) {
            if (! $item->isFile()) {
                continue;
            }

            $path = $item->path();

            if ($this->shouldSkipStorageFile($path)) {
                continue;
            }

            $files[] = $path;
        }

        $this->output?->writeln(\sprintf('Found %d media files', \count($files)));

        return $files;
    }

    /**
     * Regenerate media.csv after import to ensure it reflects current database state.
     */
    private function regenerateIndex(): void
    {
        $this->mediaExporter->csvDir = $this->contentDirFinder->getBaseDir();
        $this->mediaExporter->exportMedias();
    }

    public function export(?string $host = null, bool $force = false, ?string $exportDir = null): void
    {
        $this->resetCounts();
        $app = $this->resolveApp($host);
        $targetDir = $exportDir ?? $this->contentDirFinder->get($app->getMainHost());

        // Media CSV is global — only export once across all hosts
        if (! $this->csvExported || null !== $exportDir) {
            // Edited by hand: left as it is, for the next import to read.
            if (! $force && $this->isCsvNewerThan($this->stateManager->getLastSyncTime('media', $app->getMainHost()))) {
                return;
            }

            // No date tells whether a media changed (an alt moves none): the exporter
            // compares the whole file, and only writes a different one.
            $this->measure('media_export', function () use ($targetDir): void {
                $this->mediaExporter->csvDir = $this->contentDirFinder->getBaseDir();
                $this->mediaExporter->exportDir = $targetDir;
                $this->mediaExporter->exportMedias();
            });

            $this->csvExported = true;
        }

        // Record export in sync state
        $this->stateManager->recordExport('media', $app->getMainHost());

        // Sync CSV timestamp with recorded sync time to prevent stale filemtime
        $csvPath = $this->getCsvPath();
        $syncTime = $this->stateManager->getLastSyncTime('media', $app->getMainHost());
        if (file_exists($csvPath) && $syncTime > 0) {
            touch($csvPath, $syncTime);
        }
    }

    public function mustImport(?string $host = null): bool
    {
        $this->output?->writeln('Detecting sync direction for media...');

        $app = $this->resolveApp($host);
        $contentDir = $this->contentDirFinder->get($app->getMainHost());
        $lastSyncTime = $this->stateManager->getLastSyncTime('media', $app->getMainHost());

        // media.csv sits in the base content dir, outside every directory scanned below,
        // yet it holds the only media values a human edits by hand.
        if ($this->isCsvNewerThan($lastSyncTime)) {
            return true;
        }

        // Preload all media into an index to avoid per-file DB queries (cached across hosts)
        if (null === $this->mediaIndexCache) {
            $allMedia = $this->mediaRepository->findAll();
            $this->mediaIndexCache = [];
            foreach ($allMedia as $media) {
                $this->mediaIndexCache[$media->getFileName()] = $media;
            }
        }

        $mediaIndex = $this->mediaIndexCache;

        foreach ($this->getDirectoriesToScan($contentDir) as $directory) {
            if ($directory === $this->mediaDir && null !== $this->globalMediaDirScanCache) {
                if ($this->globalMediaDirScanCache['result']) {
                    return true;
                }

                if ($lastSyncTime >= $this->globalMediaDirScanCache['lastSyncTime']) {
                    continue;
                }
            }

            $result = $this->hasNewerFiles($directory, $lastSyncTime, $mediaIndex);

            if ($directory === $this->mediaDir) {
                $this->globalMediaDirScanCache = ['result' => $result, 'lastSyncTime' => $lastSyncTime];
            }

            if ($result) {
                return true;
            }
        }

        return false;
    }

    /**
     * A never-synced host keeps the previous behaviour: without a reference time, an
     * exported-but-stale CSV would drag the whole database toward it.
     *
     * The file's date is compared with the library's last sync, not this host's: a host
     * reading another's sync as an edit imported the file again, on every run, over what
     * the admin had changed since the last export.
     */
    private function isCsvNewerThan(int $lastSyncTime): bool
    {
        if (0 === $lastSyncTime) {
            return false;
        }

        $csvPath = $this->getCsvPath();
        if (! file_exists($csvPath)) {
            return false;
        }

        $mtime = filemtime($csvPath);

        return false !== $mtime && $mtime > $this->getLibrarySyncTime();
    }

    private function getLibrarySyncTime(): int
    {
        return $this->stateManager->getLatestSyncTime('media', $this->apps->getHosts());
    }

    /**
     * @return string[]
     */
    private function getDirectoriesToScan(string $contentDir): array
    {
        $dirs = [];

        if (file_exists($this->mediaDir) || ! $this->mediaStorage->isLocal()) {
            $dirs[] = $this->mediaDir;
        }

        if (file_exists($contentDir.'/media')) {
            $dirs[] = $contentDir.'/media';
        }

        return $dirs;
    }

    /**
     * @param array<string, Media> $mediaIndex
     */
    private function hasNewerFiles(string $dir, int $lastSyncTime, array $mediaIndex): bool
    {
        if ($dir === $this->mediaDir && ! $this->mediaStorage->isLocal()) {
            return $this->hasNewerStorageFiles($lastSyncTime, $mediaIndex);
        }

        if (! file_exists($dir)) {
            return false;
        }

        /** @var string[] $files */
        $files = scandir($dir);
        foreach ($files as $file) {
            if (\in_array($file, ['.', '..'], true)) {
                continue;
            }

            if ($this->isLockOrTempFile($file)) {
                continue;
            }

            $path = $dir.'/'.$file;
            if (is_dir($path)) {
                if ($this->hasNewerFiles($path, $lastSyncTime, $mediaIndex)) {
                    return true;
                }

                continue;
            }

            if ($this->isFileNewer($path, $lastSyncTime, $mediaIndex)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, Media> $mediaIndex
     */
    private function hasNewerStorageFiles(int $lastSyncTime, array $mediaIndex): bool
    {
        $progressBar = null;
        if ($this->output instanceof OutputInterface) {
            $this->output->writeln('Scanning remote storage for changes...');
            $progressBar = new ProgressBar($this->output);
            $progressBar->setFormat(' %current% files scanned, %message%');
            $progressBar->setMessage('0 modified since last sync');
            $progressBar->start();
        }

        $scanned = 0;
        $checked = 0;
        $hasNewer = false;

        foreach ($this->mediaStorage->listContents('', true) as $item) {
            if (! $item->isFile()) {
                continue;
            }

            $path = $item->path();

            if ($this->shouldSkipStorageFile($path)) {
                continue;
            }

            ++$scanned;
            if (0 === $scanned % 100) {
                $progressBar?->setProgress($scanned);
            }

            if ($lastSyncTime > 0 && $item->lastModified() <= $lastSyncTime) {
                continue;
            }

            ++$checked;
            $progressBar?->setMessage(\sprintf('%d modified since last sync', $checked));

            if ($this->isStorageFileNewer($path, $mediaIndex)) {
                $hasNewer = true;

                break;
            }
        }

        $progressBar?->setProgress($scanned);
        $progressBar?->finish();
        $this->output?->writeln('');

        return $hasNewer;
    }

    /**
     * @param array<string, Media> $mediaIndex
     */
    private function isStorageFileNewer(string $storagePath, array $mediaIndex): bool
    {
        $media = $mediaIndex[$storagePath] ?? null;
        if (! $media instanceof Media) {
            return true;
        }

        return $this->isMediaHashDifferent($media, $this->mediaStorage->getLocalPath($storagePath));
    }

    /**
     * @param array<string, Media> $mediaIndex
     */
    private function isFileNewer(string $filePath, int $lastSyncTime, array $mediaIndex): bool
    {
        $fileName = $this->extractMediaName($filePath);
        if ('' === $fileName) {
            return false;
        }

        $media = $mediaIndex[$fileName] ?? null;
        if (! $media instanceof Media) {
            return true; // New file — always triggers import
        }

        // Fast path: skip expensive hash check if file hasn't been modified since last sync
        if ($lastSyncTime > 0 && filemtime($filePath) <= $lastSyncTime) {
            return false;
        }

        return $this->isMediaHashDifferent($media, $filePath);
    }

    private function isMediaHashDifferent(Media $media, string $localPath): bool
    {
        $fileHash = sha1_file($localPath, true);
        $dbHash = $media->getHash();

        if (\is_resource($dbHash)) {
            $dbHash = stream_get_contents($dbHash);
        }

        return $fileHash !== $dbHash;
    }

    private function extractMediaName(string $filePath): string
    {
        $fileName = basename($filePath);

        // Legacy sidecar files support (for backward compatibility)
        if (
            str_ends_with($fileName, '.yaml')
            || str_ends_with($fileName, '.json')
        ) {
            return substr($fileName, 0, -5);
        }

        return $fileName;
    }

    private function shouldSkipStorageFile(string $path): bool
    {
        return $this->isLockOrTempFile(basename($path));
    }

    /**
     * Check if a file is a lock or temporary file that should be skipped.
     * Examples: .~lock.index.csv# (LibreOffice), ~$document.xlsx (MS Office).
     */
    private function isLockOrTempFile(string $fileName): bool
    {
        // Temp files starting with .~ (includes LibreOffice .~lock.filename#) or ~ (includes MS Office ~$filename)
        return str_starts_with($fileName, '.~') || str_starts_with($fileName, '~');
    }

    /**
     * Delete media that exist in DB but are missing from the CSV.
     * Only runs if the index CSV was loaded and contains fileNames.
     *
     * Must be called BEFORE importing new files to avoid deleting newly created media.
     */
    private function deleteMissingMedia(): void
    {
        // Only delete if we have index data (CSV was loaded)
        if (! $this->mediaImporter->hasIndexData()) {
            return;
        }

        $importedFileNames = $this->mediaImporter->getImportedFileNames();

        // If no fileNames in CSV, don't delete anything
        if ([] === $importedFileNames) {
            return;
        }

        // Find all media in DB and delete those not in CSV
        // Retaining the values preserves strict matching for numeric array keys.
        $importedFileNames = array_combine($importedFileNames, $importedFileNames);
        $allMedia = $this->mediaRepository->findAll();
        $lastSyncTime = $this->getLibrarySyncTime();

        foreach ($allMedia as $media) {
            $fileName = $media->getFileName();
            if (($importedFileNames[$fileName] ?? null) !== $fileName) {
                if (SyncStateManager::isNewSince($lastSyncTime, $media->createdAt)) {
                    continue;
                }

                $this->logger?->info('Deleting media from DB (removed from media.csv) `'.$media->getFileName().'`');
                $this->output?->writeln(\sprintf('<comment>Deleting media from DB  (removed from media.csv) %s</comment>', $media->getFileName()));
                ++$this->deletedCount;
                $this->entityManager->remove($media);
            }
        }

        $this->entityManager->flush();
    }

    private function getCsvPath(): string
    {
        return $this->contentDirFinder->getBaseDir().'/'.MediaExporter::CSV_FILE;
    }

    private function resolveApp(?string $host): SiteConfig
    {
        return null !== $host
            ? $this->apps->switchSite($host)->get()
            : $this->apps->get();
    }

    private function createProgressBar(int $count): ?ProgressBar
    {
        if (! $this->output instanceof OutputInterface || 0 === $count) {
            return null;
        }

        $progressBar = new ProgressBar($this->output, $count);
        $progressBar->setMessage('');
        $progressBar->setFormat("%current%/%max% [%bar%] %percent:3s%% %elapsed:6s%/%estimated:-6s% \r\n %message%");

        return $progressBar;
    }

    private function measure(string $name, callable $operation): float
    {
        if ($this->stopwatch instanceof Stopwatch) {
            $this->stopwatch->start($name);
            $operation();

            return $this->stopwatch->stop($name)->getDuration();
        }

        $start = microtime(true);
        $operation();

        return (microtime(true) - $start) * 1000;
    }

    /** What the getters below return is about the last host. */
    private function resetCounts(): void
    {
        $this->deletedCount = 0;
        $this->mediaImporter->resetCounts();
        $this->mediaExporter->resetCount();
    }

    public function getImportedCount(): int
    {
        return $this->mediaImporter->getImportedCount();
    }

    public function getSkippedCount(): int
    {
        return $this->mediaImporter->getSkippedCount();
    }

    public function getDeletedCount(): int
    {
        return $this->deletedCount;
    }

    public function getExportedCount(): int
    {
        return $this->mediaExporter->getExportedCount();
    }
}
