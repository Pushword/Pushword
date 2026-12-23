<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Importer;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\BackgroundTask\BackgroundTaskDispatcherInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Tests\Image\License\ImageMetadataFixture;
use Pushword\Flat\Importer\MediaImporter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * `pw:image:cache` looks up the names it is given. One process per image, started before
 * the row was stored, found no media: of 24 photos added at once, one got its variants.
 */
#[Group('integration')]
final class ImageVariantsImportTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    private string $sourceDir;

    /** @var list<string> the names each process was started with */
    private array $started = [];

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $this->em->getConnection()->beginTransaction();
        $this->sourceDir = sys_get_temp_dir().'/variants-import-'.uniqid();
        new Filesystem()->mkdir($this->sourceDir);

        $dispatcher = self::createStub(BackgroundTaskDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (string $processType, array $command): void {
            $names = $command[3];
            self::assertIsString($names);
            foreach (explode(',', $names) as $name) {
                $stored = $this->em->createQuery('SELECT m.id FROM '.Media::class.' m WHERE m.fileName = :name')->setParameter('name', $name);
                self::assertNotNull($stored->getOneOrNullResult(), $name.' is not stored yet');
            }

            $this->started[] = $names;
        });
        self::getContainer()->set(BackgroundTaskDispatcherInterface::class, $dispatcher);
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        $mediaDir = self::getContainer()->getParameter('pw.media_dir');
        new Filesystem()->remove([$this->sourceDir, ...(glob($mediaDir.'/'.basename($this->sourceDir).'*') ?: [])]);
        parent::tearDown();
    }

    public function testNewAndReplacedImagesGetTheirVariantsFromOneProcessPerRun(): void
    {
        $importer = self::getContainer()->get(MediaImporter::class);
        $first = $this->writePhoto('-1.jpg', 'first');
        $second = $this->writePhoto('-2.jpg', 'second');

        $importer->import($first, new DateTime());
        $importer->import($second, new DateTime());
        self::assertSame([], $this->started);
        $importer->finishImport();
        self::assertSame([basename($first).','.basename($second)], $this->started);

        $this->writePhoto('-2.jpg', 'replaced');
        $importer->import($first, new DateTime('+1 minute'));
        $importer->import($second, new DateTime('+1 minute'));
        $importer->finishImport();
        $importer->finishImport();
        self::assertSame([basename($first).','.basename($second), basename($second)], $this->started);
    }

    private function writePhoto(string $suffix, string $keyword): string
    {
        $path = $this->sourceDir.'/'.basename($this->sourceDir).$suffix;
        ImageMetadataFixture::write($path, iptcIim: ['2#025' => [$keyword]]);

        return $path;
    }
}
