<?php

declare(strict_types=1);

namespace Pushword\Flat\Importer;

use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use League\Csv\Exception as CsvException;
use League\Csv\Reader;
use Override;
use Psr\Log\LoggerInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Image\ImageCacheGenerator;
use Pushword\Core\Image\ImageCacheManager;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Utils\Entity;
use Pushword\Flat\Exporter\MediaCsvHelper;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;
use TypeError;

/**
 * Permit to find error in image or link.
 *
 * @extends AbstractImporter<Media>
 */
class MediaImporter extends AbstractImporter
{
    use ImageImporterTrait;

    private const int MAX_BUFFERED_HASH_BYTES = 16 * 1024 * 1024;

    /** @var array<string, array<string, string|null>> */
    private array $indexData = [];

    /** @var string[] */
    private array $altLocaleColumns = [];

    /** @var string[] */
    private array $customColumns = [];

    /** @var string[] */
    private array $missingFiles = [];

    /** @var array<string, Media>|null Hash → Media index for O(1) duplicate detection */
    private ?array $hashIndex = null;

    private int $importedCount = 0;

    private int $skippedCount = 0;

    public function __construct(
        protected EntityManagerInterface $em,
        SiteRegistry $apps,
        public string $mediaDir,
        public string $projectDir,
        private readonly MediaStorageAdapter $mediaStorage,
        private readonly ImageCacheGenerator $imageCacheGenerator,
        private readonly ImageCacheManager $imageCacheManager,
        private readonly MediaRepository $mediaRepository,
        private readonly ?LoggerInterface $logger = null,
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
        parent::__construct($em, $apps);
    }

    public function preloadMedia(): void
    {
        $this->mediaRepository->loadMedias();
    }

    private bool $newMedia = false;

    private bool $duplicateSkipped = false;

    /**
     * Load the media.csv file from a local directory path.
     */
    public function loadIndex(string $csvPath): void
    {
        $reader = $this->createReader($csvPath);

        if (! $reader instanceof Reader) {
            return;
        }

        $this->processReader($reader);
    }

    /**
     * @param Reader<array<string, string|null>> $reader
     */
    private function processReader(Reader $reader): void
    {
        $header = $this->prepareHeader($reader);
        if ([] === $header) {
            return;
        }

        // Detect alt locale columns and custom columns
        $this->detectColumnTypes($header);

        $records = $reader->getRecords();
        foreach ($records as $row) {
            $fileName = $row['fileName'] ?? '';
            if ('' === $fileName) {
                continue;
            }

            if (isset($this->indexData[$fileName])) {
                $this->logger?->warning('Duplicate fileName "{fileName}" in media.csv - keeping first occurrence, skipping duplicate', [
                    'fileName' => $fileName,
                ]);

                continue;
            }

            $this->indexData[$fileName] = $row;
        }
    }

    /**
     * @return Reader<array<string, string|null>>|null
     */
    private function createReader(string $csvPath): ?Reader
    {
        if (! $this->filesystem->exists($csvPath)) {
            return null;
        }

        try {
            $reader = Reader::from($csvPath, 'r');
        } catch (CsvException) {
            return null;
        }

        try {
            $reader->setHeaderOffset(0);
        } catch (CsvException) {
            return null;
        }

        return $reader;
    }

    /**
     * @param Reader<array<string, string|null>> $reader
     *
     * @return string[]
     */
    private function prepareHeader(Reader $reader): array
    {
        /** @var string[] $header */
        $header = $reader->getHeader();
        if ([] === $header) {
            return [];
        }

        // Filter empty columns
        return array_values(array_filter($header, static fn (string $col): bool => '' !== trim($col)));
    }

    /**
     * @param string[] $headers
     */
    private function detectColumnTypes(array $headers): void
    {
        foreach ($headers as $column) {
            // Skip base columns
            if (\in_array($column, MediaCsvHelper::BASE_COLUMNS, true)) {
                continue;
            }

            // Skip read-only columns (dimensions - auto-calculated, not imported)
            if (\in_array($column, MediaCsvHelper::READ_ONLY_COLUMNS, true)) {
                continue;
            }

            if (MediaCsvHelper::isAltColumn($column)) {
                if (! \in_array($column, $this->altLocaleColumns, true)) {
                    $this->altLocaleColumns[] = $column;
                }
            } elseif (! \in_array($column, $this->customColumns, true)) {
                $this->customColumns[] = $column;
            }
        }
    }

    #[Override]
    public function import(string $filePath, DateTimeInterface $lastEditDateTime): bool
    {
        // Skip legacy sidecar files (backward compatibility during transition)
        $isMetaDataFile = str_ends_with($filePath, '.json') || str_ends_with($filePath, '.yaml');
        if ($isMetaDataFile && $this->filesystem->exists(substr($filePath, 0, -5))) {
            return false;
        }

        if ($this->isImage($filePath)) {
            return $this->importImage($filePath, $lastEditDateTime);
        }

        return $this->importMedia($filePath, $lastEditDateTime);
    }

    /**
     * Import a file that already exists in Flysystem storage.
     * Unlike import(), this skips copyToMediaDir() since the file is already in storage.
     */
    public function importFromStorage(string $fileName, DateTimeInterface $lastEditDateTime): bool
    {
        // Skip legacy sidecar files
        $isMetaDataFile = str_ends_with($fileName, '.json') || str_ends_with($fileName, '.yaml');
        if ($isMetaDataFile && $this->mediaStorage->fileExists(substr($fileName, 0, -5))) {
            return false;
        }

        // An extension may resolve images differently through getMedia().
        $knownMedia = self::class === static::class ? $this->mediaRepository->findOneByFileName($fileName) : null;
        if ($knownMedia instanceof Media) {
            return $this->importKnownMediaFromStorage($knownMedia, $fileName, $lastEditDateTime);
        }

        $localPath = $this->mediaStorage->getLocalPath($fileName);

        if ($this->isImage($localPath)) {
            return $this->importImageFromStorage($fileName, $localPath, $lastEditDateTime);
        }

        return $this->importMediaFromStorage($fileName, $localPath, $lastEditDateTime);
    }

    private function importKnownMediaFromStorage(Media $media, string $fileName, DateTimeInterface $dateTime): bool
    {
        $this->newMedia = false;
        if ($this->mediaIsUpToDate($media, $dateTime)) {
            return $this->importMetadataOnly($media, $fileName);
        }

        $localPath = $this->mediaStorage->getLocalPath($fileName);
        if (! $this->hasFileContentChanged($localPath, $media)) {
            return $this->importMetadataOnly($media, $fileName);
        }

        return $this->isImage($localPath)
            ? $this->importStoredImageData($media, $fileName, $localPath)
            : $this->importMediaData($media, $fileName, $localPath, $this->mediaStorage->getMediaDir(), $dateTime);
    }

    private function importMediaFromStorage(string $fileName, string $localPath, DateTimeInterface $dateTime): bool
    {
        $media = $this->getMediaFromIndex($fileName);

        return $this->doImportMedia($media, $fileName, $localPath, $this->mediaStorage->getMediaDir(), $dateTime);
    }

    private function doImportMedia(Media $media, string $fileName, string $localPath, string $storeIn, DateTimeInterface $dateTime): bool
    {
        if ($this->duplicateSkipped) {
            $this->duplicateSkipped = false;
            ++$this->skippedCount;

            return false;
        }

        if (! $this->newMedia && ! $this->hasFileContentChanged($localPath, $media, $dateTime)) {
            return $this->importMetadataOnly($media, $fileName);
        }

        return $this->importMediaData($media, $fileName, $localPath, $storeIn, $dateTime);
    }

    private function importMediaData(Media $media, string $fileName, string $localPath, string $storeIn, DateTimeInterface $dateTime): bool
    {
        $this->logger?->info('Importing media `'.$fileName.'` ('.($this->newMedia ? 'new' : $media->id).')');
        ++$this->importedCount;

        $media
            ->setProjectDir($this->projectDir)
            ->setStoreIn($storeIn)
            ->setSize((int) filesize($localPath))
            ->setMimeType($this->getMimeTypeFromFile($localPath))
            ->resetHash();

        if ($media->getFileName() !== $fileName) {
            $media->setFileName($fileName);
        }

        $data = $this->getDataForFileName($fileName);
        $this->setData($media, $data);
        $media->updatedAt = $dateTime;

        if (! $media->isImage()) {
            $this->imageCacheManager->ensurePublicSymlink($media);
        }

        return true;
    }

    private function importImageFromStorage(string $fileName, string $localPath, DateTimeInterface $dateTime): bool
    {
        $media = $this->getMedia($fileName);

        if ($this->duplicateSkipped) {
            $this->duplicateSkipped = false;
            ++$this->skippedCount;

            return false;
        }

        if (! $this->newMedia && ! $this->hasFileContentChanged($localPath, $media, $dateTime)) {
            return $this->importMetadataOnly($media, $fileName);
        }

        return $this->importStoredImageData($media, $fileName, $localPath);
    }

    private function importStoredImageData(Media $media, string $fileName, string $localPath): bool
    {
        $this->logger?->info('Importing media `'.$fileName.'` ('.($this->newMedia ? 'new' : $media->id).')');
        ++$this->importedCount;

        $this->importImageMediaData($media, $localPath, $this->mediaStorage->getMediaDir(), $fileName);

        return true;
    }

    /**
     * Get data from media.csv for a given fileName (not a file path).
     *
     * @return array<string|int, mixed>
     */
    private function getDataForFileName(string $fileName): array
    {
        if (! isset($this->indexData[$fileName])) {
            return [];
        }

        return $this->parseIndexData($this->indexData[$fileName]);
    }

    private function isImage(string $filePath): bool
    {
        $mimeType = $this->getMimeTypeFromFile($filePath);

        // SVG files are images but getimagesize() doesn't support them
        if ('image/svg+xml' === $mimeType) {
            return false;
        }

        if (! str_starts_with($mimeType, 'image/')) {
            return false;
        }

        return false !== @getimagesize($filePath);
    }

    public function importMedia(string $filePath, DateTimeInterface $dateTime): bool
    {
        $fileName = $this->getFilename($filePath);
        $media = $this->getMediaFromIndex($fileName);
        $filePath = $this->copyToMediaDir($filePath);

        return $this->doImportMedia($media, $fileName, $filePath, \dirname($filePath), $dateTime);
    }

    private function hasFileContentChanged(string $filePath, Media $media, ?DateTimeInterface $fileModifiedAt = null): bool
    {
        if ($fileModifiedAt instanceof DateTimeInterface && $this->mediaIsUpToDate($media, $fileModifiedAt)) {
            return false;
        }

        return $this->hashFile($filePath) !== $this->getMediaHash($media);
    }

    private function mediaIsUpToDate(Media $media, DateTimeInterface $fileModifiedAt): bool
    {
        return $media->updatedAt instanceof DateTimeInterface && $fileModifiedAt <= $media->updatedAt;
    }

    private function hashFile(string $filePath): string|false
    {
        // OpenSSL can use SHA-1 hardware instructions. Keep the stream hash for
        // large originals and when there is too little PHP heap for the buffer.
        $memoryLimit = ini_parse_quantity(ini_get('memory_limit') ?: '-1');
        $limit = $memoryLimit > 0
            ? min(self::MAX_BUFFERED_HASH_BYTES, intdiv($memoryLimit - memory_get_usage(true), 2))
            : self::MAX_BUFFERED_HASH_BYTES;
        $size = @filesize($filePath);
        if (! \function_exists('openssl_digest') || false === $size || $size > $limit) {
            return sha1_file($filePath, true);
        }

        // If the original grew after stat(), the streaming path hashes all of it.
        $bytes = @file_get_contents($filePath, length: $size + 1);
        if (false === $bytes || \strlen($bytes) > $size) {
            return sha1_file($filePath, true);
        }

        $digest = @openssl_digest($bytes, 'sha1', true);

        return false !== $digest ? $digest : sha1_file($filePath, true);
    }

    /**
     * Normalize media hash from database (may be stored as resource in SQLite).
     */
    private function getMediaHash(Media $media): ?string
    {
        $hash = $media->getHash();
        if (\is_resource($hash)) {
            $hash = stream_get_contents($hash);
        }

        return \is_string($hash) ? $hash : null;
    }

    /**
     * Get data from media.csv for this file.
     *
     * @return array<string|int, mixed>
     */
    private function getData(string $filePath): array
    {
        return $this->getDataForFileName($this->getFilename($filePath));
    }

    /**
     * @param array<string, string|null> $data
     *
     * @return array<string, mixed>
     */
    private function parseIndexData(array $data): array
    {
        /** @var array<string, mixed> $result */
        $result = [];

        // Extract base alt
        $altValue = $data['alt'] ?? null;
        if (\is_string($altValue) && '' !== trim($altValue)) {
            $result['alt'] = trim($altValue);
        }

        // Extract tags
        $tagsValue = $data['tags'] ?? null;
        if (\is_string($tagsValue) && '' !== trim($tagsValue)) {
            $result['tags'] = trim($tagsValue);
        }

        // Extract localized alts into 'alts' as YAML
        $alts = $this->extractLocalizedAlts($data);
        if ([] !== $alts) {
            $result['alts'] = Yaml::dump($alts);
        }

        // Extract custom properties
        foreach ($this->customColumns as $column) {
            $columnValue = $data[$column] ?? null;
            if (! \is_string($columnValue)) {
                continue;
            }

            $value = trim($columnValue);
            if ('' === $value) {
                continue;
            }

            $result[$column] = MediaCsvHelper::decodeValue($value);
        }

        return $result;
    }

    /**
     * @param array<string, string|null> $data
     *
     * @return array<string, string>
     */
    private function extractLocalizedAlts(array $data): array
    {
        $alts = [];

        foreach ($this->altLocaleColumns as $column) {
            $columnValue = $data[$column] ?? null;
            if (! \is_string($columnValue)) {
                continue;
            }

            $value = trim($columnValue);
            if ('' === $value) {
                continue;
            }

            $locale = MediaCsvHelper::getLocaleFromAltColumn($column);
            $alts[$locale] = $value;
        }

        return $alts;
    }

    /**
     * The file content did not change, but media.csv is where a human edits alt, tags,
     * localized alts and custom properties — that row still has to reach the entity.
     *
     * @return bool true when the CSV held something the database did not
     */
    private function importMetadataOnly(Media $media, string $fileName): bool
    {
        $data = $this->getDataForFileName($fileName);

        // No row, or a row asking for what the database already holds.
        if (! $this->hasMetadataChanged($media, $data)) {
            ++$this->skippedCount;

            return false;
        }

        $this->logger?->info('Updating media metadata from media.csv `'.$fileName.'` ('.$media->id.')');
        ++$this->importedCount;

        $this->setData($media, $data);

        return true;
    }

    /**
     * Only the keys the CSV actually carries are compared: parseIndexData() drops empty
     * cells, and an empty cell means "keep what the database holds".
     *
     * @param array<string|int, mixed> $data
     */
    private function hasMetadataChanged(Media $media, array $data): bool
    {
        foreach ($data as $key => $value) {
            $key = self::underscoreToCamelCase((string) $key);

            $changed = 'alts' === $key
                ? $this->hasAltsChanged($media, $value)
                : $this->getPersistedValue($media, $key) !== $this->sanitizeUtf8($value);

            if ($changed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mirror setData()'s dispatch, so that a value it would route to a real setter is
     * not compared against a custom property that will always be missing.
     */
    private function getPersistedValue(Media $media, string $key): mixed
    {
        if ('alt' === $key) {
            // getAlt() can return the soft alt a render just set — the diff needs the persisted one.
            $original = $this->em->getUnitOfWork()->getOriginalEntityData($media);

            return $original['alt'] ?? $media->getAlt(true);
        }

        if ('tags' === $key) {
            return trim($media->getTags());
        }

        $setter = 'set'.ucfirst($key);
        $getter = 'get'.ucfirst($key);

        if (method_exists($media, $setter) && method_exists($media, $getter)) {
            return $media->$getter(); // @phpstan-ignore-line
        }

        if (Entity::isPubliclyWritableProperty($media, $key)) {
            return $media->{$key}; // @phpstan-ignore property.dynamicName
        }

        return $media->getCustomProperty($key);
    }

    /**
     * Compared as maps: the exporter sorts the alt_* columns, so a locale order that
     * differs from the stored YAML is not a change.
     */
    private function hasAltsChanged(Media $media, mixed $alts): bool
    {
        $fromCsv = \is_string($alts) ? Yaml::parse($alts) : null;
        if (! \is_array($fromCsv)) {
            return true;
        }

        $fromDb = $media->getAltsParsed();
        ksort($fromCsv);
        ksort($fromDb);

        return $fromCsv !== $fromDb;
    }

    /**
     * @param array<mixed> $data
     */
    private function setData(Media $media, array $data): void
    {
        $media->customProperties = [];

        foreach ($data as $key => $value) {
            $key = self::underscoreToCamelCase((string) $key);

            if (\in_array($key, ['createdAt', 'updatedAt', 'fileName'], true)) {
                continue;
            }

            $setter = 'set'.ucfirst($key);
            if (method_exists($media, $setter)) {
                $media->$setter($value); // @phpstan-ignore-line

                continue;
            }

            if (Entity::isPubliclyWritableProperty($media, $key)) {
                try {
                    $media->{$key} = $value; // @phpstan-ignore property.dynamicName

                    continue;
                } catch (TypeError) {
                    // Incompatible value for a typed property: keep the customProperties fallback.
                }
            }

            $media->setCustomProperty($key, $this->sanitizeUtf8($value));
        }

        if ($this->newMedia) {
            $this->em->persist($media);
            $this->mediaRepository->resetMediasByFileNameCache();
        }
    }

    public function getFilename(string $filePath): string
    {
        return str_replace(\dirname($filePath).'/', '', $filePath);
    }

    private function copyToMediaDir(string $filePath): string
    {
        $fileName = $this->getFilename($filePath);
        $localPath = $this->mediaStorage->getLocalPath($fileName);

        // Skip copy if source and destination are the same file (already in media dir)
        // Otherwise writeStream would truncate the file before reading, corrupting it
        if ('' !== $this->mediaDir && realpath($filePath) !== realpath($localPath)) {
            $stream = fopen($filePath, 'r');
            if (false !== $stream) {
                $this->mediaStorage->writeStream($fileName, $stream);
                fclose($stream);
            }

            // Clear PHP's stat cache to ensure getimagesize() sees the freshly written file
            clearstatcache(true, $localPath);
        }

        return $localPath;
    }

    /**
     * Get media from index data, looking up by fileName.
     */
    protected function getMediaFromIndex(string $fileName): Media
    {
        $this->newMedia = false;

        $mediaEntity = $this->mediaRepository->findOneByFileName($fileName);
        if ($mediaEntity instanceof Media) {
            return $mediaEntity;
        }

        $match = $this->findExistingMediaByFileHash($fileName);
        if ($match instanceof Media) {
            return $match;
        }

        // Create new media
        $this->newMedia = true;
        $mediaEntity = new Media();
        $mediaEntity
            ->setFileName($fileName)
            ->setAlt($fileName.' - '.uniqid());

        return $mediaEntity;
    }

    protected function getMedia(string $media): Media
    {
        return $this->getMediaFromIndex($media);
    }

    /**
     * Check if a file exists in storage and try to match it to an existing media by hash.
     */
    private function findExistingMediaByFileHash(string $fileName): ?Media
    {
        if (! $this->mediaStorage->fileExists($fileName)) {
            return null;
        }

        $localPath = $this->mediaStorage->getLocalPath($fileName);
        if (! file_exists($localPath)) {
            return null;
        }

        return $this->findMediaByHash($localPath, $fileName);
    }

    /**
     * Find an existing media entity by SHA-1 hash match.
     *
     * First checks media in the missingFiles list (renamed files).
     * Then checks all existing media (duplicate detection — new file is deleted, history updated).
     */
    private function findMediaByHash(string $filePath, string $newFileName): ?Media
    {
        $fileHash = $this->hashFile($filePath);
        if (false === $fileHash) {
            return null;
        }

        // 1. Check missing files (renamed file detection)
        foreach ($this->missingFiles as $key => $missingFileName) {
            $missingMedia = $this->mediaRepository->findOneByFileName($missingFileName);
            if (! $missingMedia instanceof Media) {
                continue;
            }

            if ($fileHash === $this->getMediaHash($missingMedia)) {
                $this->logger?->info(\sprintf('Hash match: renamed file "%s" matches missing media "%s" (id: %s)', $newFileName, $missingFileName, $missingMedia->id));
                $missingMedia->setFileName($newFileName);
                $this->mediaRepository->resetMediasByFileNameCache();
                unset($this->missingFiles[$key]);
                $this->missingFiles = array_values($this->missingFiles);

                return $missingMedia;
            }
        }

        // 2. Check all existing media via hash index (duplicate detection)
        $this->buildHashIndexIfNeeded();
        $existingMedia = $this->hashIndex[$fileHash] ?? null;
        if ($existingMedia instanceof Media && $existingMedia->getFileName() !== $newFileName) {
            $this->logger?->info(\sprintf('Duplicate detected: "%s" has same hash as existing media "%s" (id: %s) — deleting duplicate', $newFileName, $existingMedia->getFileName(), $existingMedia->id));
            $existingMedia->addFileNameToHistory($newFileName);

            // Delete the duplicate file
            if ($this->mediaStorage->fileExists($newFileName)) {
                $this->mediaStorage->delete($newFileName);
            } elseif (file_exists($filePath)) {
                @unlink($filePath);
            }

            $this->newMedia = false;
            $this->duplicateSkipped = true;

            return $existingMedia;
        }

        return null;
    }

    /**
     * Build hash → Media index once for O(1) duplicate detection.
     */
    private function buildHashIndexIfNeeded(): void
    {
        if (null !== $this->hashIndex) {
            return;
        }

        $this->hashIndex = [];
        foreach ($this->mediaRepository->findAll() as $media) {
            $hash = $this->getMediaHash($media);
            if (null !== $hash) {
                $this->hashIndex[$hash] = $media;
            }
        }
    }

    public function resetIndex(): void
    {
        $this->indexData = [];
        $this->altLocaleColumns = [];
        $this->customColumns = [];
        $this->missingFiles = [];
        $this->hashIndex = null;
        $this->importedCount = 0;
        $this->skippedCount = 0;
        $this->duplicateSkipped = false;
    }

    /**
     * Get fileNames of media found in CSV (for deletion detection).
     *
     * @return string[]
     */
    public function getImportedFileNames(): array
    {
        return array_keys($this->indexData);
    }

    /**
     * Check if index has data (CSV was loaded).
     */
    public function hasIndexData(): bool
    {
        return [] !== $this->indexData;
    }

    /**
     * Validate that files referenced in the CSV exist in storage or flat directory.
     * Missing files are logged as warnings and skipped instead of stopping the import.
     */
    public function validateFilesExist(string $dir): void
    {
        foreach (array_keys($this->indexData) as $fileName) {
            // Check flat directory first (source for import)
            if ($this->filesystem->exists($dir.'/'.$fileName)) {
                continue;
            }

            // Check storage (already imported)
            if ($this->mediaStorage->fileExists($fileName)) {
                continue;
            }

            // Log warning and skip instead of throwing exception
            $this->logger?->warning(\sprintf('Media file "%s" referenced in CSV does not exist in "%s" or storage - skipping', $fileName, $dir));
            $this->missingFiles[] = $fileName;

            // Remove from index to prevent import attempt
            unset($this->indexData[$fileName]);
        }
    }

    /**
     * Get list of missing files detected during validation.
     *
     * @return string[]
     */
    public function getMissingFiles(): array
    {
        return $this->missingFiles;
    }

    public function getImportedCount(): int
    {
        return $this->importedCount;
    }

    public function getSkippedCount(): int
    {
        return $this->skippedCount;
    }
}
