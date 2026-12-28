<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Image;

use Exception;
use Intervention\Image\Drivers\Vips\Driver;
use Intervention\Image\Exceptions\DecoderException;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Image\ImageReader;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Core\Tests\PathTrait;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

#[Group('integration')]
final class ImageReaderTest extends KernelTestCase
{
    use PathTrait;

    private function createMediaStorageAdapter(): MediaStorageAdapter
    {
        self::bootKernel();

        /** @var MediaStorageAdapter */
        return self::getContainer()->get(MediaStorageAdapter::class);
    }

    /** Every page render builds this service; probing vips costs tens of milliseconds. */
    public function testTheDriverIsNotResolvedUntilAnImageIsRead(): void
    {
        $reader = new ImageReader($this->createMediaStorageAdapter(), 'gd');
        $driver = new ReflectionProperty($reader, 'driver');

        self::assertNull($driver->getValue($reader));
        $reader->getResolvedDriver();
        self::assertNotNull($driver->getValue($reader));
    }

    public function testDriverSelection(): void
    {
        $mediaStorage = $this->createMediaStorageAdapter();

        // Test auto driver (prefers vips > imagick > gd)
        $reader = new ImageReader($mediaStorage, 'auto');
        // Mirror the same health check as ImageReader::resolveDriver()
        $vipsHealthy = false;
        if (\extension_loaded('ffi') && class_exists(Driver::class)) {
            try {
                $probeReader = new ImageReader($mediaStorage, 'auto');
                $vipsHealthy = 'vips' === $probeReader->getResolvedDriver();
            } catch (Throwable) {
            }
        }

        $expectedDriver = match (true) {
            $vipsHealthy => 'vips',
            \extension_loaded('imagick') => 'imagick',
            default => 'gd',
        };
        self::assertSame($expectedDriver, $reader->getResolvedDriver());

        // Test explicit gd driver
        $reader = new ImageReader($mediaStorage, 'gd');
        self::assertSame('gd', $reader->getResolvedDriver());

        // Test explicit imagick driver (if available)
        if (\extension_loaded('imagick')) {
            $reader = new ImageReader($mediaStorage, 'imagick');
            self::assertSame('imagick', $reader->getResolvedDriver());
        }

        // Test explicit vips driver (if available and healthy)
        if ($vipsHealthy) {
            $reader = new ImageReader($mediaStorage, 'vips');
            self::assertSame('vips', $reader->getResolvedDriver());
        }
    }

    public function testReadImage(): void
    {
        $mediaStorage = $this->createMediaStorageAdapter();
        $reader = new ImageReader($mediaStorage);

        $image = $reader->read(__DIR__.'/../Service/blank.jpg');
        self::assertSame(1, $image->width());
        self::assertSame(1, $image->height());
    }

    public function testReadUnreadableImageKeepsTheDecoderExceptionAsPrevious(): void
    {
        $reader = new ImageReader($this->createMediaStorageAdapter(), 'gd');
        $path = (string) tempnam(sys_get_temp_dir(), 'pw-not-an-image');
        file_put_contents($path, 'not an image');

        try {
            $reader->read($path);
            self::fail('Reading a non-image file must throw');
        } catch (Exception $e) {
            self::assertSame('gd cannot read image `'.$path.'`', $e->getMessage());
            self::assertInstanceOf(DecoderException::class, $e->getPrevious());
        } finally {
            unlink($path);
        }
    }

    /**
     * Regression test: intervention/image 4.0.4 clears the source Imagick inside
     * the decoder when decodeAnimation:false is set, causing "Failed to retrieve
     * image media type". Animated images must be stripped after decode instead.
     */
    public function testReadAnimatedGifStripsAnimation(): void
    {
        $mediaStorage = $this->createMediaStorageAdapter();
        $reader = new ImageReader($mediaStorage);

        $image = $reader->read(__DIR__.'/animated.gif');

        self::assertFalse($image->isAnimated(), 'Animation must be stripped after read');
        self::assertSame(4, $image->width());
        self::assertSame(4, $image->height());
    }
}
