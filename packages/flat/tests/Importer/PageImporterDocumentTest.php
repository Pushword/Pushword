<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Importer;

use ErrorException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use Pushword\Flat\Importer\PageImporter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

#[Group('integration')]
final class PageImporterDocumentTest extends KernelTestCase
{
    #[WithoutErrorHandler]
    #[TestWith(['article.pending.md'])]
    #[TestWith(['pages.csv'])]
    #[TestWith(['medias.csv'])]
    #[TestWith(['conversation.csv'])]
    #[TestWith(['redirection.csv'])]
    #[TestWith(['index.en-US.csv'])]
    #[TestWith(['index.draft.fr.csv'])]
    public function testTheImporterIgnoresReservedPathsBeforeReadingTheFile(string $filename): void
    {
        $importer = self::getContainer()->get(PageImporter::class);
        $file = sys_get_temp_dir().'/pw-page-import-'.uniqid().'/'.$filename;

        set_error_handler(static function (int $severity, string $message, string $source, int $line): never {
            throw new ErrorException($message, 0, $severity, $source, $line);
        });

        try {
            self::assertNull($importer->getDocumentFromFile($file));
        } finally {
            restore_error_handler();
        }
    }

    public function testTheImporterStillChecksTheMimeTypeOfNonMarkdownFiles(): void
    {
        $importer = self::getContainer()->get(PageImporter::class);
        $filesystem = new Filesystem();
        $file = $filesystem->tempnam(sys_get_temp_dir(), 'pw-page-import-');

        try {
            $filesystem->dumpFile($file, "Plain text body.\n");
            self::assertSame("Plain text body.\n", $importer->getDocumentFromFile($file)?->body());

            $filesystem->dumpFile($file, "\0\0\0\0");
            self::assertNull($importer->getDocumentFromFile($file));
        } finally {
            $filesystem->remove($file);
        }
    }

    public function testAnEmptyMarkdownFileIsStillADocument(): void
    {
        $importer = self::getContainer()->get(PageImporter::class);
        $filesystem = new Filesystem();
        $file = sys_get_temp_dir().'/pw-page-import-'.uniqid().'.md';

        try {
            $filesystem->touch($file);
            self::assertSame('', $importer->getDocumentFromFile($file)?->body());
        } finally {
            $filesystem->remove($file);
        }
    }
}
