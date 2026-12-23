<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Sync;

use Doctrine\ORM\EntityManagerInterface;
use League\Csv\Reader;
use League\Csv\Writer;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Media;
use Pushword\Flat\Exporter\MediaExporter;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\FlatFileSync;
use Pushword\Flat\Sync\SyncStateManager;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/** The media library and media.csv belong to every host of the installation. */
#[Group('integration')]
final class SharedLibrarySyncTest extends KernelTestCase
{
    private const string MEDIA = '1.jpg';

    private EntityManagerInterface $em;

    private FlatFileSync $flatFileSync;

    private string $csvPath;

    private ?string $csvBackup = null;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $this->em->getConnection()->beginTransaction();
        // Take the write lock now: SQLite refuses it to a transaction that has only read once a
        // background process, such as the image cache of an earlier test, has written meanwhile.
        $this->em->getConnection()->executeStatement('UPDATE media SET id = id WHERE 1 = 0');
        $this->flatFileSync = self::getContainer()->get(FlatFileSync::class);
        $this->csvPath = self::getContainer()->get(FlatFileContentDirFinder::class)->getBaseDir().'/'.MediaExporter::CSV_FILE;
        $this->csvBackup = is_file($this->csvPath) ? (string) file_get_contents($this->csvPath) : null;

        $this->flatFileSync->export($this->host(0), force: true, entity: 'media');
        $this->startNextRun();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        $filesystem = new Filesystem();
        if (null === $this->csvBackup) {
            $filesystem->remove($this->csvPath);
        } else {
            $filesystem->dumpFile($this->csvPath, $this->csvBackup);
        }
        parent::tearDown();
    }

    /**
     * Each host dates media.csv when it syncs. The ones synced before it read that date as
     * an edit of the file, and imported its old values over the ones of the database.
     */
    public function testAnAdminEditSurvivesTheSyncOfEveryHost(): void
    {
        $this->pretendEveryHostSyncedInTurn();
        $this->editInAdmin('Edited in the admin');

        foreach ($this->flatFileSync->getHosts() as $host) {
            $this->flatFileSync->sync($host, entity: 'media');
        }

        self::assertSame('Edited in the admin', $this->storedAlt());
        self::assertSame('Edited in the admin', $this->csvAlt());
    }

    public function testAHandEditOfTheCsvIsImportedOnceForEveryHost(): void
    {
        $this->pretendEveryHostSyncedInTurn();
        $this->editCsv('Edited by hand');

        $this->flatFileSync->sync($this->host(0), entity: 'media');
        self::assertSame('Edited by hand', $this->storedAlt());

        // Not even in the CSV: a second import of the file would undo it.
        $this->editInAdmin('Edited in the admin meanwhile');
        $this->flatFileSync->sync($this->host(1), entity: 'media');
        self::assertSame('Edited in the admin meanwhile', $this->storedAlt());
    }

    /** Neither the row a hand edit of the file lacks, nor the new file of a host, removes it. */
    public function testAnUploadSurvivesTheImportOfAnEarlierCsv(): void
    {
        $this->pretendEveryHostSyncedInTurn();
        $upload = $this->upload();
        $this->editCsv('Edited by hand');

        try {
            foreach ($this->flatFileSync->getHosts() as $host) {
                $this->flatFileSync->sync($host, entity: 'media');
            }

            self::assertSame('Edited by hand', $this->storedAlt());
            self::assertFileExists($upload);
            self::assertStringContainsString("\n".basename($upload).',', (string) file_get_contents($this->csvPath));
        } finally {
            @unlink($upload);
        }
    }

    /** A new file is enough to import: what was not exported yet must be, before media.csv is read. */
    public function testANewFileDoesNotRevertWhatTheAdminHasNotExportedYet(): void
    {
        $this->pretendEveryHostSyncedInTurn();
        $this->editInAdmin('Edited in the admin');
        $upload = $this->upload();
        $newFile = self::getContainer()->get(FlatFileContentDirFinder::class)->get($this->host(1)).'/media/dropped-'.uniqid().'.txt';
        new Filesystem()->dumpFile($newFile, uniqid('content ', true));
        $imported = self::getContainer()->getParameter('pw.media_dir').'/'.basename($newFile);

        try {
            $this->flatFileSync->sync($this->host(1), entity: 'media');

            self::assertFileExists($imported);
            self::assertSame('Edited in the admin', $this->storedAlt());
            self::assertSame('Edited in the admin', $this->csvAlt());
            self::assertFileExists($upload);
        } finally {
            new Filesystem()->remove([$newFile, $imported, $upload]);
        }
    }

    public function testAHostWithoutFilesDoesNotReadTheLibraryAgain(): void
    {
        $host = 'admin-block-editor.test';
        $this->flatFileSync->import($this->host(0), 'media');
        unlink($this->csvPath);
        $this->saveSyncTime($host, 1);

        $this->flatFileSync->import($host, 'media');

        self::assertFileDoesNotExist($this->csvPath);
        self::assertGreaterThan(1, self::getContainer()->get(SyncStateManager::class)->getLastSyncTime('media', $host));
    }

    /** A new installation, or one whose `var/` was wiped: nothing tells that the database is ahead. */
    public function testAFirstSyncReadsTheCsvItFinds(): void
    {
        foreach ($this->flatFileSync->getHosts() as $host) {
            $this->saveSyncTime($host, 0);
        }

        $this->editCsv('Edited by hand');
        $newFile = self::getContainer()->get(FlatFileContentDirFinder::class)->get($this->host(1)).'/media/first-sync-'.uniqid().'.txt';
        new Filesystem()->dumpFile($newFile, uniqid('content ', true));

        try {
            $this->flatFileSync->sync($this->host(1), entity: 'media');
            self::assertSame('Edited by hand', $this->storedAlt());
        } finally {
            new Filesystem()->remove([$newFile, self::getContainer()->getParameter('pw.media_dir').'/'.basename($newFile)]);
        }
    }

    public function testOnlyAForcedExportOverwritesAHandEdit(): void
    {
        $this->pretendEveryHostSyncedInTurn();
        $this->editCsv('Edited by hand');

        $this->flatFileSync->export($this->host(0), entity: 'media');
        self::assertSame('Edited by hand', $this->csvAlt());
        self::assertTrue($this->flatFileSync->mediaSync->mustImport($this->host(1)), 'the next sync still has to read it');

        $this->flatFileSync->export($this->host(0), force: true, entity: 'media');
        self::assertSame($this->storedAlt(), $this->csvAlt());
    }

    /** What `pw:flat:watch` does: one process, one run per cycle. */
    public function testEveryRunImportsTheHandEditsOfTheCsv(): void
    {
        foreach (['First edit', 'Second edit'] as $alt) {
            $this->editCsv($alt);
            $this->flatFileSync->import($this->host(1), 'media');
            self::assertSame($alt, $this->storedAlt());
            $this->startNextRun();
        }
    }

    /** A Messenger worker exports the edits of a whole day from one process. */
    public function testAWorkerExportsEveryEdit(): void
    {
        foreach (['First edit', 'Second edit'] as $alt) {
            $this->editInAdmin($alt);
            $this->flatFileSync->export($this->host(0), force: true, entity: 'media');
            self::assertSame($alt, $this->csvAlt());
            $this->startNextRun();
        }
    }

    /** What Messenger does between two messages. */
    private function startNextRun(): void
    {
        self::getContainer()->get('services_resetter')->reset();
    }

    /** One second apart, the last one dating the file: a real run lasts, this test does not. */
    private function pretendEveryHostSyncedInTurn(): void
    {
        $hosts = $this->flatFileSync->getHosts();
        self::assertGreaterThan(1, \count($hosts));
        $time = time() - \count($hosts) - 1;
        foreach ($hosts as $host) {
            $this->saveSyncTime($host, ++$time);
        }

        touch($this->csvPath, $time);
    }

    private function saveSyncTime(string $host, int $time): void
    {
        $stateManager = self::getContainer()->get(SyncStateManager::class);
        new ReflectionMethod($stateManager, 'saveState')->invoke($stateManager, ['media' => $time], $host);
    }

    private function host(int $index): string
    {
        return array_values($this->flatFileSync->getHosts())[$index];
    }

    private function editInAdmin(string $alt): void
    {
        $media = $this->em->getRepository(Media::class)->findOneBy(['fileName' => self::MEDIA]);
        self::assertInstanceOf(Media::class, $media);
        $media->setAlt($alt);
        $this->em->flush();
    }

    /** @return string the path of the uploaded file */
    private function upload(): string
    {
        $mediaDir = self::getContainer()->getParameter('pw.media_dir');
        $path = $mediaDir.'/uploaded-'.uniqid().'.txt';
        file_put_contents($path, uniqid('content ', true));

        $media = new Media();
        $media->setProjectDir(self::getContainer()->getParameter('kernel.project_dir'));
        $media->setStoreIn($mediaDir)->setFileName(basename($path))->setAlt('Uploaded')->setMimeType('text/plain');
        $media->size = (int) filesize($path);
        $media->setHash((string) sha1_file($path, true));
        $this->em->persist($media);
        $this->em->flush();

        return $path;
    }

    private function storedAlt(): mixed
    {
        $table = $this->em->getClassMetadata(Media::class);

        return $this->em->getConnection()->fetchOne(
            'SELECT '.$table->getColumnName('alt').' FROM '.$table->getTableName().' WHERE '.$table->getColumnName('fileName').' = ?',
            [self::MEDIA],
        );
    }

    private function csvAlt(): mixed
    {
        foreach (Reader::from($this->csvPath)->setHeaderOffset(0) as $row) {
            if (self::MEDIA === $row['fileName']) {
                return $row['alt'];
            }
        }

        self::fail(self::MEDIA.' has no row');
    }

    private function editCsv(string $alt): void
    {
        /** @var non-empty-list<array<string|null>> $rows */
        $rows = array_values(iterator_to_array(Reader::from($this->csvPath)));
        $altColumn = array_search('alt', $rows[0], true);
        self::assertIsInt($altColumn);
        foreach ($rows as $index => $row) {
            if (self::MEDIA === $row[0]) {
                $rows[$index][$altColumn] = $alt;
            }
        }

        Writer::from($this->csvPath, 'w')->insertAll($rows);
    }
}
