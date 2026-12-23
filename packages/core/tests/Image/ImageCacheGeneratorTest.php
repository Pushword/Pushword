<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Image;

use Intervention\Image\Format;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\BackgroundTask\BackgroundTaskDispatcherInterface;
use Pushword\Core\Entity\Embeddable\ImageData;
use Pushword\Core\Entity\Media;
use Pushword\Core\Image\ImageCacheGenerator;
use Pushword\Core\Image\ImageCacheManager;
use Pushword\Core\Image\ImageCachePolicy;
use Pushword\Core\Image\ImageEncoder;
use Pushword\Core\Image\ImageReader;
use Pushword\Core\Service\MediaCacheStorageAdapter;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Core\Tests\PathTrait;
use ReflectionProperty;
use Spatie\ImageOptimizer\OptimizerChain;
use Spatie\ImageOptimizer\Optimizers\Cwebp;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

#[Group('integration')]
final class ImageCacheGeneratorTest extends KernelTestCase
{
    use PathTrait;

    private string $tmpPublicDir;

    protected function setUp(): void
    {
        $this->tmpPublicDir = sys_get_temp_dir().'/pushword-cache-test-'.getmypid();
        new Filesystem()->mkdir($this->tmpPublicDir);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->tmpPublicDir);
        parent::tearDown();
    }

    /**
     * @param array<string, array<string, mixed>> $filterSets
     */
    private function createGenerator(array $filterSets = [], string $imageDriver = 'auto', bool $onDemand = false): ImageCacheGenerator
    {
        self::bootKernel();
        $mediaStorage = $this->createMediaStorageAdapter();
        $imageReader = new ImageReader($mediaStorage, $imageDriver);
        $imageEncoder = new ImageEncoder();
        $cacheDir = $this->tmpPublicDir.'/'.$this->publicMediaDir;
        $policy = new ImageCachePolicy($onDemand, 0, $cacheDir, $filterSets, new LockFactory(new FlockStore($this->tmpPublicDir.'/locks')));
        $imageCacheManager = new ImageCacheManager($filterSets, $this->publicMediaDir, $cacheDir, $mediaStorage, imageCachePolicy: $policy);

        $backgroundTaskDispatcher = self::getContainer()->get(BackgroundTaskDispatcherInterface::class);

        return new ImageCacheGenerator($imageReader, $imageEncoder, $imageCacheManager, $backgroundTaskDispatcher, $mediaStorage);
    }

    /**
     * @param array<string, array<string, mixed>> $filterSets
     */
    private function createCacheManager(array $filterSets = []): ImageCacheManager
    {
        return new ImageCacheManager($filterSets, $this->publicMediaDir, $this->tmpPublicDir.'/'.$this->publicMediaDir, $this->createMediaStorageAdapter());
    }

    private function createMediaStorageAdapter(): MediaStorageAdapter
    {
        self::bootKernel();

        /** @var MediaStorageAdapter */
        return self::getContainer()->get(MediaStorageAdapter::class);
    }

    public function testFilterCache(): void
    {
        $image = __DIR__.'/../Service/blank.jpg';
        $filters = ['xl' => ['quality' => 80, 'filters' => ['scaleDown' => [1600]]]];
        $generator = $this->createGenerator($filters);
        $generator->generateFilteredCache($image, $filters);

        self::assertFileExists($this->tmpPublicDir.'/'.$this->publicMediaDir.'/xl/blank.jpg');

        $imgSize = getimagesize($this->tmpPublicDir.'/'.$this->publicMediaDir.'/xl/blank.jpg');
        self::assertIsArray($imgSize);
        self::assertSame(1, $imgSize[0]);
        self::assertSame(1, $imgSize[1]);

        $cacheManager = $this->createCacheManager($filters);
        $cacheManager->remove($image);

        $image = __DIR__.'/../Service/blank.jpg';
        $filters = ['xl' => ['quality' => 80, 'filters' => ['scale' => 1600]]];
        $generator = $this->createGenerator($filters);
        $generator->generateFilteredCache($image, $filters);

        $imgSize = getimagesize($this->tmpPublicDir.'/'.$this->publicMediaDir.'/xl/blank.jpg');
        self::assertIsArray($imgSize);
        self::assertSame(1600, $imgSize[0]);

        $cacheManager = $this->createCacheManager($filters);
        $cacheManager->remove($image);
        self::assertFileDoesNotExist($this->tmpPublicDir.'/'.$this->publicMediaDir.'/xl/blank.jpg');
    }

    public function testGeneratedVariantsArePublishedToRemoteCache(): void
    {
        self::bootKernel();
        $storage = new Flysystem(new InMemoryFilesystemAdapter());
        $mediaStorage = $this->createMediaStorageAdapter();
        $filters = ['xl' => ['quality' => 80, 'filters' => ['scaleDown' => [1600]]]];
        $cacheDir = $this->tmpPublicDir.'/'.$this->publicMediaDir;
        $cacheManager = new ImageCacheManager(
            $filters,
            $this->publicMediaDir,
            $cacheDir,
            $mediaStorage,
            mediaCacheStorage: new MediaCacheStorageAdapter($storage, isLocal: false),
        );
        $generator = new ImageCacheGenerator(
            new ImageReader($mediaStorage),
            new ImageEncoder(),
            $cacheManager,
            self::getContainer()->get(BackgroundTaskDispatcherInterface::class),
            $mediaStorage,
        );

        $generator->generateFilteredCache(__DIR__.'/../Service/blank.jpg', $filters);

        self::assertTrue($storage->fileExists('xl/blank.jpg'));
        self::assertTrue($storage->fileExists('xl/blank.webp'));
        self::assertGreaterThan(0, $storage->fileSize('xl/blank.jpg'));
        self::assertGreaterThan(0, $storage->fileSize('xl/blank.webp'));
    }

    public function testTheVariantsOfABatchAreGeneratedByOneProcess(): void
    {
        $started = [];
        $dispatcher = self::createStub(BackgroundTaskDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (string $processType, array $command) use (&$started): void {
            $started[] = [$processType, ...\array_slice($command, 2)];
        });
        $mediaStorage = $this->createMediaStorageAdapter();
        $generator = new ImageCacheGenerator(new ImageReader($mediaStorage), new ImageEncoder(), $this->createCacheManager(), $dispatcher, $mediaStorage);
        $largest = array_fill(0, ImageCacheGenerator::MAX_NAMES_PER_COMMAND, 'a.jpg');
        $largestNames = implode(',', $largest);

        $generator->runBackgroundCacheGeneration();
        $generator->runBackgroundCacheGeneration('a.jpg', 'b.png');
        $generator->runBackgroundCacheGeneration(...$largest);
        $generator->runBackgroundCacheGeneration('b.png', ...$largest);

        self::assertSame([
            ['image-cache-'.md5('a.jpg,b.png'), 'pw:image:cache', 'a.jpg,b.png'],
            ['image-cache-'.md5($largestNames), 'pw:image:cache', $largestNames],
            ['image-cache-'.md5(''), 'pw:image:cache'],
        ], $started);
    }

    /**
     * Each image used to start its own process, a full boot to find that nothing was
     * installed: a library generated again started thousands.
     *
     * @param list<string> $fileNames
     */
    #[TestWith([true, ['a.jpg', 'b.png'], 'a.jpg,b.png'])]
    #[TestWith([true, [], null])]
    #[TestWith([false, ['a.jpg'], null])]
    public function testABatchIsOptimizedByOneProcessWhenAnOptimizerIsInstalled(bool $installed, array $fileNames, ?string $expected): void
    {
        $dispatcher = $this->createMock(BackgroundTaskDispatcherInterface::class);
        $dispatcher->expects(null === $expected ? self::never() : self::once())->method('dispatch')
            ->with('image-optimize-'.md5((string) $expected), ['php', 'bin/console', 'pw:image:optimize', $expected], 'pw:image:optimize');
        $mediaStorage = $this->createMediaStorageAdapter();
        $chain = new OptimizerChain();
        if ($installed) {
            $chain->addOptimizer(new Cwebp());
        }

        new ImageCacheGenerator(new ImageReader($mediaStorage), new ImageEncoder(), $this->createCacheManager(), $dispatcher, $mediaStorage, $chain)
            ->runBackgroundOptimization(...$fileNames);
    }

    public function testCurrentVariantsAreGeneratedAgainOnlyWhenForced(): void
    {
        $generator = $this->createGenerator([
            'default' => ['quality' => 80, 'filters' => ['scaleDown' => [100]]],
        ]);
        $media = new Media()->setProjectDir($this->projectDir)->setStoreIn($this->getMediaDir())->setFileName('blank.jpg');
        new Filesystem()->copy(__DIR__.'/../Service/blank.jpg', $this->createMediaStorageAdapter()->getLocalPath('blank.jpg'));

        self::assertTrue($generator->generateCache($media));
        self::assertFalse($generator->generateCache($media));
        self::assertTrue($generator->generateCache($media, force: true));
    }

    public function testMainColorExtraction(): void
    {
        $generator = $this->createGenerator([
            'default' => ['quality' => 80, 'filters' => ['scaleDown' => [100]]],
        ]);

        $media = new Media();
        $media->setProjectDir($this->projectDir);
        $media->setStoreIn($this->getMediaDir());
        $media->setFileName('blank.jpg');

        // Copy test image into media dir so ImageReader can find it
        $mediaStorage = $this->createMediaStorageAdapter();
        $mediaPath = $mediaStorage->getLocalPath('blank.jpg');
        if (! file_exists($mediaPath)) {
            new Filesystem()->copy(__DIR__.'/../Service/blank.jpg', $mediaPath);
        }

        $generator->generateCache($media, force: true);

        self::assertNotNull($media->getMainColor());
        self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $media->getMainColor());
    }

    /**
     * A gd decode is one allocation of width × height × 4 bytes, counted against
     * memory_limit — overrunning it is a fatal no catch survives, and in production it
     * killed the flush that had already renamed the file on disk. Anything that does not
     * fit must be declined before the decode, not after.
     */
    public function testDecodeFitsInOnlyAcceptsWhatIsLeftOfTheLimit(): void
    {
        // 48 Mpx (the production master) needs ~230 MB with headroom.
        self::assertFalse(ImageCacheGenerator::decodeFitsIn(9237, 5195, 512 * 1024 ** 2, 420 * 1024 ** 2));
        self::assertTrue(ImageCacheGenerator::decodeFitsIn(9237, 5195, 512 * 1024 ** 2, 40 * 1024 ** 2));

        // No limit: nothing to overrun.
        self::assertTrue(ImageCacheGenerator::decodeFitsIn(9237, 5195, null, 420 * 1024 ** 2));

        // The bitmap alone fitting is not enough — the 1.2 headroom decides.
        self::assertFalse(ImageCacheGenerator::decodeFitsIn(1000, 1000, 4_500_000, 0));
        self::assertTrue(ImageCacheGenerator::decodeFitsIn(1000, 1000, 5_000_000, 0));
    }

    public function testMemoryLimitInBytesReadsTheShorthand(): void
    {
        $initial = ini_get('memory_limit');

        try {
            ini_set('memory_limit', '512M');
            self::assertSame(512 * 1024 ** 2, ImageCacheGenerator::memoryLimitInBytes());

            ini_set('memory_limit', '1G');
            self::assertSame(1024 ** 3, ImageCacheGenerator::memoryLimitInBytes());

            ini_set('memory_limit', '536870912'); // plain bytes, what a php.ini often holds
            self::assertSame(536870912, ImageCacheGenerator::memoryLimitInBytes());

            ini_set('memory_limit', '-1');
            self::assertNull(ImageCacheGenerator::memoryLimitInBytes());
        } finally {
            ini_set('memory_limit', '' === $initial ? '-1' : $initial);
        }
    }

    public function testQuickPreviewCopiesTheOriginalAndFillsMetadata(): void
    {
        $generator = $this->createGenerator(['md' => ['quality' => 80, 'filters' => ['scaleDown' => [992]]]]);
        $mediaStorage = $this->createMediaStorageAdapter();

        $probe = 'quick-preview-probe-'.getmypid().'.png';
        $probePath = $mediaStorage->getLocalPath($probe);
        $gd = imagecreatetruecolor(40, 20);
        imagepng($gd, $probePath);

        $media = new Media();
        $media->setFileName($probe);

        try {
            self::assertNotNull($generator->generateQuickPreview($media));
            self::assertFileExists($this->tmpPublicDir.'/'.$this->publicMediaDir.'/md/'.$probe);
            self::assertSame(40, $media->getWidth());
            self::assertSame(20, $media->getHeight());
            self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', (string) $media->getMainColor());
        } finally {
            @unlink($probePath);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testQuickPreviewReusesCompleteMetadataForUnchangedBytes(bool $onDemand): void
    {
        $generator = $this->createGenerator(['md' => ['filters' => ['scaleDown' => [992]]]], 'gd', $onDemand);
        $storage = $this->createMediaStorageAdapter();
        $name = 'metadata-reuse-'.getmypid().'.png';
        $path = $storage->getLocalPath($name);
        $image = imagecreatetruecolor(40, 20);
        imagefill($image, 0, 0, 0xFF0000);
        imagepng($image, $path);
        $media = new Media()->setFileName($name);

        try {
            self::assertNotNull($generator->generateQuickPreview($media));
            $before = [$media->getWidth(), $media->getHeight(), $media->getRatio(), $media->getRatioLabel(), $media->getMainColor()];
            $hash = hash_file('sha1', $path, true);
            self::assertIsString($hash);
            $preview = $this->tmpPublicDir.'/'.$this->publicMediaDir.'/md/'.$name;
            new Filesystem()->remove($preview);
            self::assertNull($generator->generateQuickPreview($media, $hash));
            self::assertSame($before, [$media->getWidth(), $media->getHeight(), $media->getRatio(), $media->getRatioLabel(), $media->getMainColor()]);
            if ($onDemand) {
                self::assertFileDoesNotExist($preview);
            } else {
                self::assertSame(file_get_contents($path), file_get_contents($preview));
            }
        } finally {
            @unlink($path);
        }
    }

    #[TestWith(['hashAbsent'])]
    #[TestWith(['hashDifferent'])]
    #[TestWith(['hashInvalid'])]
    #[TestWith(['width'])]
    #[TestWith(['height'])]
    #[TestWith(['zeroWidth'])]
    #[TestWith(['zeroHeight'])]
    #[TestWith(['ratio'])]
    #[TestWith(['ratioLabel'])]
    #[TestWith(['mainColor'])]
    #[TestWith(['emptyColor'])]
    #[TestWith(['replacedFile'])]
    public function testQuickPreviewRefreshesUnverifiedMetadata(string $reason): void
    {
        $generator = $this->createGenerator(['md' => ['filters' => ['scaleDown' => [992]]]], 'gd');
        $storage = $this->createMediaStorageAdapter();
        $name = 'metadata-unverified-'.getmypid().'.png';
        $path = $storage->getLocalPath($name);
        imagepng(imagecreatetruecolor(40, 20), $path);
        $media = new Media()->setFileName($name);

        try {
            self::assertNotNull($generator->generateQuickPreview($media));
            $hash = hash_file('sha1', $path, true);
            self::assertIsString($hash);
            $data = new ReflectionProperty(Media::class, 'imageData')->getValue($media);
            self::assertInstanceOf(ImageData::class, $data);
            match ($reason) {
                'hashAbsent' => $hash = null,
                'hashDifferent' => $hash = str_repeat('x', 20),
                'hashInvalid' => $hash = '',
                'width' => $data->width = null,
                'height' => $data->height = null,
                'zeroWidth' => $data->width = 0,
                'zeroHeight' => $data->height = 0,
                'ratio' => $data->ratio = null,
                'ratioLabel' => $data->ratioLabel = null,
                'mainColor' => $data->mainColor = null,
                'emptyColor' => $data->mainColor = '',
                'replacedFile' => imagepng(imagecreatetruecolor(12, 9), $path),
                default => self::fail('Unknown metadata case'),
            };

            self::assertNotNull($generator->generateQuickPreview($media, $hash));
            self::assertSame('replacedFile' === $reason ? 12 : 40, $media->getWidth());
            self::assertSame('replacedFile' === $reason ? 9 : 20, $media->getHeight());
            self::assertNotNull($media->getMainColor());
        } finally {
            @unlink($path);
        }
    }

    public function testMetadataReusePreservesExifOrientationAndPreviewBytes(): void
    {
        $generator = $this->createGenerator(['md' => ['filters' => ['scaleDown' => [992]]]], 'gd');
        $storage = $this->createMediaStorageAdapter();
        $name = 'metadata-oriented-'.getmypid().'.jpg';
        $path = $storage->getLocalPath($name);
        $image = imagecreatetruecolor(40, 20);
        imagefilledrectangle($image, 0, 0, 19, 19, 0xFF0000);
        imagefilledrectangle($image, 20, 0, 39, 19, 0x0000FF);
        imagejpeg($image, $path);
        $bytes = file_get_contents($path);
        self::assertIsString($bytes);
        $exif = "Exif\0\0II\x2a\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0\x06\0\0\0\0\0\0\0";
        file_put_contents($path, substr($bytes, 0, 2)."\xff\xe1".pack('n', \strlen($exif) + 2).$exif.substr($bytes, 2));
        $media = new Media()->setFileName($name);

        try {
            self::assertNotNull($generator->generateQuickPreview($media));
            self::assertSame(20, $media->getWidth());
            self::assertSame(40, $media->getHeight());
            $before = [$media->getDimensions(), $media->getRatio(), $media->getRatioLabel(), $media->getMainColor()];
            $hash = hash_file('sha1', $path, true);
            self::assertIsString($hash);
            self::assertNull($generator->generateQuickPreview($media, $hash));
            self::assertEquals($before, [$media->getDimensions(), $media->getRatio(), $media->getRatioLabel(), $media->getMainColor()]);
            self::assertSame(file_get_contents($path), file_get_contents($this->tmpPublicDir.'/'.$this->publicMediaDir.'/md/'.$name));
        } finally {
            @unlink($path);
        }
    }

    /**
     * The decode is declined, not attempted and caught: overrunning the limit is a fatal.
     * The preview copy is still written, and the metadata is left to `pw:image:cache`.
     */
    public function testQuickPreviewDeclinesADecodeThatWouldNotFit(): void
    {
        $generator = $this->createGenerator(['md' => ['quality' => 80, 'filters' => ['scaleDown' => [992]]]], 'gd');
        $mediaStorage = $this->createMediaStorageAdapter();

        // 16 Mpx: a 64 MB bitmap, but a few KB on disk — the file never has to be big.
        $probe = 'oversized-probe-'.getmypid().'.png';
        $probePath = $mediaStorage->getLocalPath($probe);
        imagepng(imagecreatetruecolor(4000, 4000), $probePath);

        $media = new Media();
        $media->setFileName($probe);

        $initial = ini_get('memory_limit');

        try {
            // Headroom the assertions can live in, far below the 76 MB the decode would ask for.
            ini_set('memory_limit', (string) (memory_get_usage(true) + 32 * 1024 ** 2));

            self::assertNull($generator->generateQuickPreview($media), 'a decode that does not fit must be declined');
            self::assertNull($media->getWidth(), 'metadata is left to the background pw:image:cache');
        } finally {
            ini_set('memory_limit', $initial);
            @unlink($probePath);
        }

        self::assertFileExists(
            $this->tmpPublicDir.'/'.$this->publicMediaDir.'/md/'.$probe,
            'the preview copy is a file copy, it does not depend on decoding',
        );
    }

    public function testHeightAndCropFiltersDeriveFromSourceNotChain(): void
    {
        // Regression: height-only (height_300) and crop (thumb/coverDown) filters must
        // derive from the full source image, not from the progressively-downsized
        // responsive chain. Previously height_300 inherited the xs/thumb output and
        // produced a tiny square crop (259x259 from a 1980x891 source) instead of a
        // proportional 667x300 image, and thumb shrank to 259x259 instead of 330x330.
        $mediaStorage = $this->createMediaStorageAdapter();

        $probe = 'height-chain-probe-'.getmypid().'.png';
        $probePath = $mediaStorage->getLocalPath($probe);
        $gd = imagecreatetruecolor(1980, 891);
        imageline($gd, 0, 0, 1979, 890, 0xFFFFFF);
        imagepng($gd, $probePath);

        $filters = [
            'default' => ['quality' => 90, 'filters' => ['scaleDown' => [1980, 1280]], 'formats' => ['webp']],
            'xl' => ['quality' => 90, 'filters' => ['scaleDown' => [1600]], 'formats' => ['webp']],
            'md' => ['quality' => 90, 'filters' => ['scaleDown' => [992]], 'formats' => ['webp']],
            'xs' => ['quality' => 90, 'filters' => ['scaleDown' => [576]], 'formats' => ['webp']],
            'thumb' => ['quality' => 80, 'filters' => ['coverDown' => [330, 330]], 'formats' => ['webp']],
            'height_300' => ['quality' => 90, 'filters' => ['scaleDown' => [null, 300]], 'formats' => ['webp']],
        ];

        $generator = $this->createGenerator($filters, 'gd');
        $cacheManager = $this->createCacheManager($filters);

        $media = new Media();
        $media->setFileName($probe);

        try {
            self::assertTrue($generator->generateCache($media, force: true));

            $responsive = $generator->getImageReader()->read($probePath);
            $responsive->scaleDown(1980, 1280)->scaleDown(1600)->scaleDown(992)->scaleDown(576);
            self::assertStringEqualsFile(
                $cacheManager->getFilterPath($probe, 'xs', 'webp'),
                $responsive->encodeUsingFormat(Format::WEBP, quality: 90)->toString(),
            );

            $heightSize = getimagesize($cacheManager->getFilterPath($probe, 'height_300', 'webp'));
            self::assertIsArray($heightSize);
            self::assertSame(300, $heightSize[1], 'height_300 must be 300px tall (derived from the full source)');
            self::assertEqualsWithDelta(667, $heightSize[0], 1, 'height_300 width must stay proportional, not a square crop');

            $thumbSize = getimagesize($cacheManager->getFilterPath($probe, 'thumb', 'webp'));
            self::assertIsArray($thumbSize);
            self::assertSame([330, 330], [$thumbSize[0], $thumbSize[1]], 'thumb must crop the full source to 330x330');
        } finally {
            $cacheManager->remove($probe);
            @unlink($probePath);
        }
    }

    public function testFilterCacheWithFormats(): void
    {
        $image = __DIR__.'/../Service/blank.jpg';
        $filters = ['xl' => ['quality' => 80, 'filters' => ['scaleDown' => [1600]], 'formats' => ['original', 'webp']]];
        $generator = $this->createGenerator($filters);
        $generator->generateFilteredCache($image, $filters);

        self::assertFileExists($this->tmpPublicDir.'/'.$this->publicMediaDir.'/xl/blank.jpg');
        self::assertFileExists($this->tmpPublicDir.'/'.$this->publicMediaDir.'/xl/blank.webp');

        $cacheManager = $this->createCacheManager($filters);
        $cacheManager->remove($image);

        self::assertFileDoesNotExist($this->tmpPublicDir.'/'.$this->publicMediaDir.'/xl/blank.jpg');
        self::assertFileDoesNotExist($this->tmpPublicDir.'/'.$this->publicMediaDir.'/xl/blank.webp');
    }
}
