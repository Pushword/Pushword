<?php

declare(strict_types=1);

namespace Pushword\Flat\Exporter;

use Exception;
use League\Csv\Writer;
use Pushword\Core\Entity\Media;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\MediaStorageAdapter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

final class MediaExporter
{
    public const string CSV_FILE = 'media.csv';

    public string $copyMedia = '';

    public string $exportDir = '';

    public string $csvDir = '';

    private int $exportedCount = 0;

    private ?OutputInterface $output = null;

    public function __construct(
        private readonly MediaRepository $mediaRepo,
        private readonly MediaStorageAdapter $mediaStorage,
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
    }

    public function setOutput(?OutputInterface $output): void
    {
        $this->output = $output;
    }

    public function resetCount(): void
    {
        $this->exportedCount = 0;
    }

    public function exportMedias(): void
    {
        $this->resetCount();

        $medias = $this->mediaRepo->findBy([], ['id' => 'ASC']);

        if ([] === $medias) {
            return;
        }

        [$altLocaleColumns, $altsByMedia] = $this->collectLocalizedAlts($medias);
        $customColumns = $this->collectCustomColumns($medias);
        $header = array_merge(
            MediaCsvHelper::BASE_COLUMNS,
            MediaCsvHelper::DIMENSION_COLUMNS,
            ['fileNameHistory', 'updatedAt'],
            array_keys($altLocaleColumns),
            $customColumns,
        );

        $csvFilePath = $this->isExportMode()
            ? $this->exportDir.'/'.$this->copyMedia.'/'.self::CSV_FILE
            : $this->csvDir.'/'.self::CSV_FILE;

        $stream = fopen('php://temp', 'r+');
        if (false === $stream) {
            throw new Exception('Failed to open temp stream');
        }

        try {
            $writer = Writer::from($stream);
            $writer->insertOne($header);
            foreach ($medias as $index => $media) {
                $this->copyMediaFile($media);
                $writer->insertOne($this->buildRow($media, $altLocaleColumns, $altsByMedia[$index] ?? [], $customColumns));
            }
            rewind($stream);

            $this->filesystem->mkdir(\dirname($csvFilePath));
            if ($this->matchesExistingCsv($stream, $csvFilePath)) {
                return;
            }

            rewind($stream);
            $this->filesystem->dumpFile($csvFilePath, $stream);
        } finally {
            fclose($stream);
        }

        $this->exportedCount = \count($medias);
        $this->output?->writeln(\sprintf('Exported %d media to media.csv', $this->exportedCount));
    }

    /** @param resource $stream */
    private function matchesExistingCsv(mixed $stream, string $path): bool
    {
        if (! $this->filesystem->exists($path)) {
            return false;
        }

        $existing = ! is_dir($path) ? @fopen($path, 'r') : false;
        if (false === $existing) {
            throw new IOException(\sprintf('Failed to read file "%s".', $path), path: $path);
        }

        try {
            do {
                $chunk = fread($stream, 65536);
                $previous = fread($existing, 65536);
                if (false === $chunk || false === $previous) {
                    throw new IOException(\sprintf('Failed to compare file "%s".', $path), path: $path);
                }

                if ($chunk !== $previous) {
                    return false;
                }
            } while (! feof($stream) || ! feof($existing));

            return true;
        } finally {
            fclose($existing);
        }
    }

    /**
     * @param Media[] $medias
     *
     * @return array{array<string, string>, array<array-key, array<string, string>>}
     */
    private function collectLocalizedAlts(array $medias): array
    {
        $columns = [];
        $altsByMedia = [];
        foreach ($medias as $index => $media) {
            $alts = $media->getAltsParsed();
            if ([] === $alts) {
                continue;
            }

            $altsByMedia[$index] = $alts;
            foreach (array_keys($alts) as $locale) {
                $columns[MediaCsvHelper::buildAltColumnName($locale)] = $locale;
            }
        }

        ksort($columns);

        return [$columns, $altsByMedia];
    }

    /**
     * @param Media[] $medias
     *
     * @return string[]
     */
    private function collectCustomColumns(array $medias): array
    {
        $columns = [];
        foreach ($medias as $media) {
            /** @var array<string, mixed> $customProperties */
            $customProperties = $media->customProperties;
            foreach (array_keys($customProperties) as $property) {
                $columns[$property] = true;
            }
        }

        $columns = array_keys($columns);
        sort($columns);

        return $columns;
    }

    /**
     * @param array<string, string> $altLocaleColumns
     * @param array<string, string> $alts
     * @param string[]              $customColumns
     *
     * @return array<string, string|null>
     */
    private function buildRow(Media $media, array $altLocaleColumns, array $alts, array $customColumns): array
    {
        $fileNameHistory = $media->fileNameHistory;
        $row = [
            'fileName' => $media->getFileName(),
            'alt' => $media->getAlt(true),
            'tags' => trim($media->getTags()),
            'width' => null !== $media->getWidth() ? (string) $media->getWidth() : '',
            'height' => null !== $media->getHeight() ? (string) $media->getHeight() : '',
            'ratio' => null !== $media->getRatio() ? (string) $media->getRatio() : '',
            'fileNameHistory' => [] !== $fileNameHistory ? implode(',', $fileNameHistory) : '',
            'updatedAt' => $media->getUpdatedAtNullable()?->format('Y-m-d H:i:s') ?? '',
        ];

        // Add localized alts
        foreach ($altLocaleColumns as $column => $locale) {
            $row[$column] = $alts[$locale] ?? '';
        }

        // Add custom properties
        /** @var array<string, mixed> $customProperties */
        $customProperties = $media->customProperties;
        foreach ($customColumns as $column) {
            $row[$column] = array_key_exists($column, $customProperties)
                ? MediaCsvHelper::encodeValue($customProperties[$column])
                : '';
        }

        return $row;
    }

    private function copyMediaFile(Media $media): void
    {
        if ('' === $this->copyMedia || '0' === $this->copyMedia) {
            return;
        }

        if (! $this->mediaStorage->fileExists($media->getFileName())) {
            throw new Exception('Media file not found: '.$media->getFileName());
        }

        $destination = $this->exportDir.'/'.$this->copyMedia.'/'.$media->getFileName();
        $this->filesystem->mkdir(\dirname($destination));

        // Read from storage and write to local export directory
        $stream = $this->mediaStorage->readStream($media->getFileName());
        $this->filesystem->dumpFile($destination, $stream);
        fclose($stream);
    }

    private function isExportMode(): bool
    {
        return '' !== $this->copyMedia && '0' !== $this->copyMedia;
    }

    public function getExportedCount(): int
    {
        return $this->exportedCount;
    }
}
