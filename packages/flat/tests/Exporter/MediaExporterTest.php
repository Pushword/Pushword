<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Exporter;

use League\Csv\Reader;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Entity\Media;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Flat\Exporter\MediaExporter;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

#[Group('unit')]
final class MediaExporterTest extends TestCase
{
    private Filesystem $filesystem;

    private string $directory;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->directory = sys_get_temp_dir().'/pw-media-export-'.uniqid();
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->directory);
    }

    public function testExportReadsLocalizedAltsOncePerMedia(): void
    {
        $media = new class extends Media {
            public int $altReads = 0;

            #[Override]
            public function getAltsParsed(): array
            {
                ++$this->altReads;

                return parent::getAltsParsed();
            }
        };
        $media->setFileName('example.jpg');
        $media->setAlts("fr: Cascade\nen: Waterfall\n");
        $media->altReads = 0;
        $media->setCustomProperty('license', 'CC BY');

        $secondMedia = new Media();
        $secondMedia->setFileName('second.jpg');

        $exporter = $this->exporter($secondMedia, $media);
        $exporter->exportMedias();

        self::assertSame(1, $media->altReads);
        $reader = Reader::from($this->directory.'/'.MediaExporter::CSV_FILE, 'r')->setHeaderOffset(0);
        self::assertSame(['fileName', 'alt', 'tags', 'width', 'height', 'ratio', 'fileNameHistory', 'updatedAt', 'alt_en', 'alt_fr', 'license'], $reader->getHeader());
        $rows = [...$reader->getRecords()];
        self::assertCount(2, $rows);
        self::assertSame(['', 'Waterfall'], array_column($rows, 'alt_en'));
        self::assertSame(['', 'Cascade'], array_column($rows, 'alt_fr'));
        self::assertSame(['', 'CC BY'], array_column($rows, 'license'));
    }

    public function testExportPreservesAnIdenticalCsvAndReplacesDifferentContent(): void
    {
        $media = new Media();
        $media->setFileName('example.jpg');
        $media->setAlt(str_repeat('A caption with a comma, and quotes ". ', 4096));

        $exporter = $this->exporter($media);
        $exporter->exportMedias();

        $path = $this->directory.'/'.MediaExporter::CSV_FILE;
        $csv = $this->filesystem->readFile($path);
        self::assertGreaterThan(65536, \strlen($csv));
        self::assertSame(1, $exporter->getExportedCount());

        $timestamp = 1_000_000_000;
        $this->filesystem->touch($path, $timestamp);
        $exporter->exportMedias();
        clearstatcache(true, $path);
        self::assertSame(0, $exporter->getExportedCount());
        self::assertSame($timestamp, filemtime($path));

        foreach ([$csv.'extra', substr($csv, 0, -2), substr($csv, 0, -2)."X\n"] as $outdatedCsv) {
            $this->filesystem->dumpFile($path, $outdatedCsv);
            $exporter->exportMedias();

            self::assertSame(1, $exporter->getExportedCount());
            self::assertSame($csv, $this->filesystem->readFile($path));
        }
    }

    public function testExportReportsADirectoryAtTheCsvPath(): void
    {
        $media = new Media();
        $media->setFileName('example.jpg');

        $exporter = $this->exporter($media);
        $this->filesystem->mkdir($this->directory.'/'.MediaExporter::CSV_FILE);

        $this->expectException(IOException::class);
        $exporter->exportMedias();
    }

    private function exporter(Media ...$medias): MediaExporter
    {
        $repository = self::createStub(MediaRepository::class);
        $repository->method('findAll')->willReturn($medias);
        $storage = new MediaStorageAdapter(new Flysystem(new InMemoryFilesystemAdapter()), $this->directory);

        $exporter = new MediaExporter($repository, $storage);
        $exporter->csvDir = $this->directory;

        return $exporter;
    }
}
