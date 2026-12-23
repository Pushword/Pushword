<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Exporter;

use Doctrine\ORM\EntityManagerInterface;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Page;
use Pushword\Core\Tests\RowOrderTrait;
use Pushword\Flat\Exporter\MediaExporter;
use Pushword\Flat\FlatFileSync;

use function Safe\file_get_contents;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/** In the order of the table, one edit on PostgreSQL rewrote each of these files. */
#[Group('integration')]
#[Group('sqlite')]
final class ExportedRowOrderTest extends KernelTestCase
{
    use RowOrderTrait;

    private EntityManagerInterface $em;

    private string $directory;

    #[Override]
    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->directory = sys_get_temp_dir().'/pw-row-order-'.uniqid();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testTheMediasKeepTheirOrder(): void
    {
        $exporter = self::getContainer()->get(MediaExporter::class);
        $exporter->csvDir = $this->directory;

        self::assertTheRowsKeepTheirOrder($this->em->getConnection(), function () use ($exporter): string {
            $exporter->exportMedias();

            return file_get_contents($this->directory.'/media.csv');
        });
    }

    public function testThePagesAndTheRedirectionsKeepTheirOrder(): void
    {
        $sync = self::getContainer()->get(FlatFileSync::class);
        $redirections = array_map(static function (string $slug): Page {
            $page = new Page();
            $page->slug = $slug;
            $page->host = 'localhost.dev';
            $page->locale = 'en';
            $page->mainContent = 'Location: /pushword 302';

            return $page;
        }, ['row-order-1', 'row-order-2']);
        array_walk($redirections, $this->em->persist(...));
        $this->em->flush();

        try {
            foreach (['index.csv', 'redirection.csv'] as $file) {
                self::assertTheRowsKeepTheirOrder($this->em->getConnection(), function () use ($sync, $file): string {
                    $sync->export('localhost.dev', $this->directory, true, 'page');

                    return file_get_contents($this->directory.'/'.$file);
                });
            }
        } finally {
            array_walk($redirections, $this->em->remove(...));
            $this->em->flush();
        }
    }
}
