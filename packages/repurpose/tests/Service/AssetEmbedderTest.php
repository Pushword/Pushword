<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Tests\Service;

use GdImage;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Image\ImageReader;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Repurpose\Service\AssetEmbedder;
use Pushword\Repurpose\Service\MetadataStripper;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * AssetEmbedder turns fonts and images into `data:` URIs so a slide SVG is one
 * portable, untainted file. The load-bearing behaviours: font bytes survive the
 * round-trip, the `@font-face` names the family, a picture loses its metadata but not
 * its look, and one that is missing or cannot be cleaned degrades to null (so the
 * renderer can draw a placeholder) rather than emitting a broken URI.
 */
#[Group('integration')]
final class AssetEmbedderTest extends TestCase
{
    /** 16 × 16, one channel, which GD cannot write. */
    private const string GRAY_JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDABALDA4MChAODQ4SERATGCgaGBYWGDEjJR0oOjM9PDkzODdASFxOQERXRTc4UG1RV19iZ2hnPk1xeXBkeFxlZ2P/wAALCAAQABABAREA/8QAFQABAQAAAAAAAAAAAAAAAAAAAAP/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAA/AJgP/9k=';

    private const string FONT = __DIR__.'/../../src/Resources/font/roboto-bold.ttf';

    public function testFontDataUriEmbedsTheFileBytes(): void
    {
        $uri = $this->embedder()->fontDataUri(self::FONT);

        self::assertStringStartsWith('data:font/ttf;base64,', $uri);
        $decoded = base64_decode(substr($uri, \strlen('data:font/ttf;base64,')), true);
        self::assertSame(file_get_contents(self::FONT), $decoded);
    }

    public function testFontFaceCarriesFamilyAndEmbeddedSource(): void
    {
        $face = $this->embedder()->fontFace('rp-heading', self::FONT);

        self::assertStringContainsString('@font-face', $face);
        self::assertStringContainsString("font-family:'rp-heading'", $face);
        self::assertStringContainsString('data:font/ttf;base64,', $face);
        self::assertStringContainsString("format('truetype')", $face);
    }

    public function testImageDataUriReturnsNullForMissingFile(): void
    {
        self::assertNull($this->embedder()->imageDataUri(__DIR__.'/does-not-exist.png'));
        self::assertSame('', $this->embed(''));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function pictures(): iterable
    {
        $exif = PictureFixture::exif();
        $profile = "ICC_PROFILE\0\x01\x01";
        // The site picks its driver, and each one has its own opinion of a bad file.
        foreach (self::drivers() as $name => [$driver]) {
            yield $name.', jpeg' => [PictureFixture::jpeg([0xE1 => "Exif\0\0".$exif]), 'image/jpeg', $driver];
            yield $name.', png' => [PictureFixture::png(['eXIf' => $exif]), 'image/png', $driver];
            yield $name.', webp' => [PictureFixture::webp(['EXIF' => $exif]), 'image/webp', $driver];
            yield $name.', damaged profile, redrawn' => [PictureFixture::jpeg([0xE2 => $profile.PictureFixture::SECRET]), 'image/webp', $driver];
            yield $name.', CMYK profile on RGB pixels, redrawn' => [PictureFixture::jpeg([0xE2 => $profile.str_replace('RGB XYZ', 'CMYKXYZ', PictureFixture::wideGamutProfile())]), 'image/webp', $driver];
            yield $name.', gif, redrawn' => [PictureFixture::raw('gif'), 'image/webp', $driver];
            yield $name.', photo to rotate, redrawn' => [PictureFixture::jpeg([0xE1 => "Exif\0\0".PictureFixture::exif(6)]), 'image/webp', $driver];
        }
    }

    #[DataProvider('pictures')]
    public function testAPictureIsEmbeddedWithoutItsMetadata(string $picture, string $mime, string $driver): void
    {
        // The file has no extension: the bytes alone decide the mime.
        $embedded = $this->embed($picture, $uri, $this->embedder(driver: $driver));

        self::assertStringStartsWith('data:'.$mime.';base64,', (string) $uri);
        self::assertStringNotContainsString(PictureFixture::SECRET, $embedded);
        self::assertSame($embedded, new MetadataStripper()->strip($embedded));
        $this->assertLooksLike([200, 60, 40], [40, 180, 60], $embedded, vertical: str_contains($picture, PictureFixture::exif(6)));
    }

    public function testAWideGamutPhotoKeepsItsColoursWithoutItsProfile(): void
    {
        $embedded = $this->embed(PictureFixture::jpeg([0xE2 => "ICC_PROFILE\0\x01\x01".PictureFixture::wideGamutProfile()]));

        self::assertStringNotContainsString('ICCP', $embedded);
        // gd ignores profiles, in the site's own derivatives as well.
        if ('gd' === $this->reader()->getResolvedDriver()) {
            $this->assertLooksLike([200, 60, 40], [40, 180, 60], $embedded);
        } else {
            $this->assertLooksLike([217, 42, 23], [0, 183, 30], $embedded);
        }
    }

    public function testARedrawnPictureIsReadFromTheCacheTheSecondTime(): void
    {
        $cache = new ArrayAdapter();
        $picture = PictureFixture::raw('gif');
        $first = $this->embed($picture, embedder: $this->embedder($cache));

        self::assertCount(1, $cache->getValues());
        self::assertSame($first, $this->embed($picture, embedder: $this->embedder($cache)));
        self::assertCount(1, $cache->getValues());

        // A picture stripped as it is costs less than a cache lookup.
        $this->embed(PictureFixture::raw('png'), embedder: $this->embedder($cache));
        self::assertCount(1, $cache->getValues());
    }

    public function testAFileThatCannotBeCleanedIsNotEmbedded(): void
    {
        $cache = new ArrayAdapter();
        self::assertSame('', $this->embed('RIFF____WEBP'.PictureFixture::SECRET, $uri, $this->embedder($cache)));

        self::assertNull($uri);
        self::assertSame([null], array_values($cache->getValues()), 'A failure must be tried again.');
    }

    public function testTwoRedrawnPicturesDoNotShareTheirCacheEntry(): void
    {
        $embedder = $this->embedder();
        $upright = $this->embed(PictureFixture::raw('gif'), embedder: $embedder);
        $turned = $this->embed(PictureFixture::jpeg([0xE1 => "Exif\0\0".PictureFixture::exif(6)]), embedder: $embedder);

        $this->assertLooksLike([200, 60, 40], [40, 180, 60], $upright);
        $this->assertLooksLike([200, 60, 40], [40, 180, 60], $turned, vertical: true);
    }

    /** @return iterable<string, array{string}> */
    public static function drivers(): iterable
    {
        yield 'auto' => ['auto'];
        yield 'gd' => ['gd'];
        if (\extension_loaded('imagick')) {
            yield 'imagick' => ['imagick'];
        }
    }

    #[DataProvider('drivers')]
    public function testAProfileThatDoesNotFitThePixelsIsDropped(string $driver): void
    {
        // A gray picture carrying an RGB profile.
        $picture = PictureFixture::jpeg([0xE2 => "ICC_PROFILE\0\x01\x01".PictureFixture::wideGamutProfile()], base64_decode(self::GRAY_JPEG, true));

        $embedded = $this->embed($picture, embedder: $this->embedder(driver: $driver));

        self::assertNotSame('', $embedded);
        self::assertStringNotContainsString('ICCP', $embedded);
    }

    public function testGdDoesNotDecodeAPictureThatWouldExhaustTheMemory(): void
    {
        $picture = PictureFixture::raw('gif', 1500, 1500);
        $embedder = $this->embedder(driver: 'gd');
        $limit = \ini_get('memory_limit');

        try {
            ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 * 1024));
            self::assertSame('', $this->embed($picture, embedder: $embedder));
        } finally {
            ini_set('memory_limit', $limit);
        }

        self::assertNotSame('', $this->embed($picture, embedder: $embedder));
    }

    private function reader(string $driver = 'auto'): ImageReader
    {
        return new ImageReader(new MediaStorageAdapter(new Filesystem(new InMemoryFilesystemAdapter()), '/unused', false), $driver);
    }

    private function embedder(?ArrayAdapter $cache = null, string $driver = 'auto'): AssetEmbedder
    {
        return new AssetEmbedder(new MetadataStripper(), $this->reader($driver), $cache ?? new ArrayAdapter());
    }

    private function embed(string $picture, ?string &$uri = null, ?AssetEmbedder $embedder = null): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'pw-embed-');

        try {
            file_put_contents($path, $picture);
            $uri = ($embedder ?? $this->embedder())->imageDataUri($path);
        } finally {
            @unlink($path);
        }

        return (string) base64_decode(substr((string) $uri, (int) strpos((string) $uri, ',') + 1), true);
    }

    /**
     * @param list<int> $first  colour of the left half, or of the top one
     * @param list<int> $second colour of the other half
     */
    private function assertLooksLike(array $first, array $second, string $picture, bool $vertical = false): void
    {
        $image = imagecreatefromstring($picture);
        self::assertInstanceOf(GdImage::class, $image);
        [$width, $height] = $vertical ? [16, 32] : [32, 16];
        self::assertSame([$width, $height], [imagesx($image), imagesy($image)]);

        foreach ([[4, 8, $first], [27, 8, $second]] as [$along, $across, $expected]) {
            $color = (int) imagecolorat($image, $vertical ? $across : $along, $vertical ? $along : $across);
            foreach ([$color >> 16 & 0xFF, $color >> 8 & 0xFF, $color & 0xFF] as $channel => $value) {
                self::assertEqualsWithDelta($expected[$channel], $value, 8);
            }
        }
    }
}
