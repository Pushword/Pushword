<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service;

use Imagine\Draw\DrawerInterface;
use Imagine\Image\ImageInterface;
use Imagine\Image\ImagineInterface;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\MediaCacheStorageAdapter;
use Pushword\Core\Service\PageOpenGraphImageGenerator;
use Pushword\Core\Site\SiteRegistry;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

#[Group('integration')]
final class PageOpenGraphImageGeneratorTest extends KernelTestCase
{
    private function buildGenerator(
        ?LoggerInterface $logger = null,
        ?string $mediaCacheDir = null,
        ?MediaCacheStorageAdapter $mediaCacheStorage = null,
    ): PageOpenGraphImageGenerator {
        $siteRegistry = self::getContainer()->get(SiteRegistry::class);

        // These tests exercise generation itself, so they have to ask for it: the test
        // env ships `generated_og_image` off (config/packages/test/og_image.yaml), which
        // otherwise makes generatePreviewImage() return before doing anything.
        $siteRegistry->get()->setCustomProperty('generated_og_image', true);

        return new PageOpenGraphImageGenerator(
            $siteRegistry,
            self::getContainer()->get('twig'),
            new Filesystem(),
            'media',
            $mediaCacheDir ?? sys_get_temp_dir().'/media',
            logger: $logger,
            mediaCacheStorage: $mediaCacheStorage,
        );
    }

    /**
     * The one place the real Imagick path runs.
     *
     * Every other test here replaces the Imagine driver, and the listener tests mock the
     * generator outright, so without this nothing would ever draw an actual image: fonts,
     * logo lookup and save would break silently. It used to be covered only by accident,
     * by the ~845 renders a suite run triggered through page saves.
     */
    public function testItDrawsAndSavesARealPng(): void
    {
        self::bootKernel();

        $mediaCacheDir = sys_get_temp_dir().'/pushword-og-render-'.getmypid();
        $filesystem = new Filesystem();
        $filesystem->remove($mediaCacheDir);

        $remoteStorage = new Flysystem(new InMemoryFilesystemAdapter());
        $remoteCache = new MediaCacheStorageAdapter(
            $remoteStorage,
            isLocal: false,
            publicUrl: 'https://media.example.test/cache',
        );

        $generator = $this->buildGenerator(mediaCacheDir: $mediaCacheDir, mediaCacheStorage: $remoteCache);

        $page = new Page();
        $page->slug = 'og-real-render';
        $page->h1 = 'A heading long enough that the drawer has to wrap it across lines';

        $generator->setPage($page)->generatePreviewImage();

        $path = $generator->getPath();
        self::assertFileExists($path);

        $size = getimagesize($path);
        self::assertNotFalse($size);
        self::assertSame([1200, 600, \IMAGETYPE_PNG], [$size[0], $size[1], $size[2]]);
        self::assertTrue($remoteStorage->fileExists('og/'.basename($path)));
        self::assertSame('https://media.example.test/cache/og/'.basename($path), $generator->getPath(true));

        $filesystem->remove($mediaCacheDir);
    }

    #[DataProvider('provideTitles')]
    public function testItDrawsTheH1AsPlainText(string $h1, string $expected): void
    {
        self::bootKernel();

        $drawnTexts = [];
        $drawer = self::createStub(DrawerInterface::class);
        $drawer->method('text')->willReturnCallback(static function (string $text) use (&$drawnTexts, $drawer): DrawerInterface {
            $drawnTexts[] = $text;

            return $drawer;
        });
        $image = self::createStub(ImageInterface::class);
        $image->method('draw')->willReturn($drawer);

        $imagine = self::createStub(ImagineInterface::class);
        $imagine->method('create')->willReturn($image);

        $generator = $this->buildGenerator();
        $generator->imagine = $imagine;

        $page = new Page();
        $page->slug = 'og-title';
        $page->h1 = $h1;

        $generator->setPage($page)->generatePreviewImage();

        self::assertSame($expected, $drawnTexts[0] ?? null);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideTitles(): iterable
    {
        yield 'tags do not count towards the length' => [
            'Évaluer son niveau de randonnée <span class="font-light">avant de s\'inscrire à un séjour</span>',
            "Évaluer son niveau de randonnée avant de s'inscrire à un séjour",
        ];
        yield 'line breaks separate words' => ["Un<br>deux<BR />trois\n  quatre<br class=\"md:hidden\">cinq", 'Un deux trois quatre cinq'];
        yield 'inline tags do not split words' => [' <b>R</b>andonnée ', 'Randonnée'];
        yield 'entities' => ['Gîtes &amp; refuges&nbsp;: l&#039;été &lt; 3 h', "Gîtes & refuges\u{a0}: l'été < 3 h"];
        yield 'empty' => ['', '...'];
        yield 'only markup' => ['<span> </span>', '...'];
        yield '90 multibyte characters are kept' => [str_repeat('é', 90), str_repeat('é', 90)];
        yield '91 multibyte characters are cut' => [str_repeat('é', 91), str_repeat('é', 87).'…'];
        yield 'no space before the ellipsis' => [str_repeat('é', 86).' la suite', str_repeat('é', 86).'…'];
    }

    public function testSkipsWhenPageHasMainImage(): void
    {
        self::bootKernel();

        $generator = $this->buildGenerator();

        $media = self::createStub(Media::class);

        $page = new Page();
        $page->mainImage = $media;

        $imagine = self::createMock(ImagineInterface::class);
        $imagine->expects(self::never())->method('create');
        $generator->imagine = $imagine;

        $generator->setPage($page)->generatePreviewImage();
    }

    public function testResetClearsLeakedPageForWorkerMode(): void
    {
        self::bootKernel();

        $generator = $this->buildGenerator();

        $first = new Page();
        $first->slug = 'first-request';

        $generator->setPage($first);
        self::assertSame($first, $generator->getPage());

        // Simulate the kernel.reset between two worker requests: the previous
        // request's page must not leak into the next one.
        $generator->reset();
        self::assertNull($generator->page);

        $second = new Page();
        $second->slug = 'second-request';

        $generator->setPage($second);
        self::assertSame($second, $generator->getPage());
    }

    public function testLogsErrorAndDoesNotThrowWhenImagickFails(): void
    {
        self::bootKernel();

        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('OG image generation failed'),
            self::arrayHasKey('slug'),
        );

        $generator = $this->buildGenerator($logger);

        $imagine = self::createStub(ImagineInterface::class);
        $imagine->method('create')->willThrowException(new RuntimeException('Could not create empty image'));
        $generator->imagine = $imagine;

        $page = new Page();
        $page->slug = 'test-page';

        $generator->setPage($page)->generatePreviewImage();
    }
}
