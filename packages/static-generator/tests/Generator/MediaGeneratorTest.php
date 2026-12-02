<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\Generator;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use Pushword\Core\Service\MediaCacheStorageAdapter;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\StaticGenerator\Generator\MediaGenerator;
use Pushword\StaticGenerator\GeneratorBag;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

final class MediaGeneratorTest extends KernelTestCase
{
    public function testRemoteMediaIsCopiedAndClosedOneStreamAtATime(): void
    {
        $filesystem = new Filesystem();
        $staticDir = sys_get_temp_dir().'/pushword-remote-media-'.uniqid();
        $staticMediaDir = $staticDir.'/media';
        $scratchFile = 'photo.webp.opt-4242.abcdef123456.tmp';
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects(self::exactly(2))->method('listContents')->willReturnMap([
            ['', false, new DirectoryListing([
                new DirectoryAttributes('ignored'),
                new FileAttributes('existing.jpg'),
                new FileAttributes($scratchFile),
                new FileAttributes('first.jpg'),
                new FileAttributes('second.jpg'),
            ])],
            ['', true, new DirectoryListing([
                new FileAttributes('md/'.$scratchFile),
                new FileAttributes('md/first.webp'),
            ])],
        ]);

        $streams = [];
        $storage->expects(self::exactly(3))->method('readStream')->willReturnCallback(static function (string $path) use (&$streams) {
            foreach ($streams as $previous) {
                self::assertSame('Unknown', get_resource_type($previous));
            }

            $stream = fopen('php://temp', 'w+');
            self::assertIsResource($stream);
            fwrite($stream, 'downloaded '.$path);
            rewind($stream);
            $streams[] = $stream;

            return $stream;
        });

        $generator = $this->getGenerator($staticDir);
        $generator->setMediaStorage(new MediaStorageAdapter($storage, '', isLocal: false));
        $generator->setMediaCacheStorage(new MediaCacheStorageAdapter($storage, isLocal: false));

        try {
            $filesystem->dumpFile($staticMediaDir.'/existing.jpg', 'previous export');
            $generator->generate('localhost.dev');

            self::assertSame('downloaded first.jpg', file_get_contents($staticMediaDir.'/first.jpg'));
            self::assertSame('downloaded second.jpg', file_get_contents($staticMediaDir.'/second.jpg'));
            self::assertSame('downloaded md/first.webp', file_get_contents($staticMediaDir.'/md/first.webp'));
            self::assertSame('previous export', file_get_contents($staticMediaDir.'/existing.jpg'));
            self::assertFileDoesNotExist($staticMediaDir.'/'.$scratchFile);
            self::assertFileDoesNotExist($staticMediaDir.'/md/'.$scratchFile);
            foreach ($streams as $stream) {
                self::assertSame('Unknown', get_resource_type($stream));
            }
        } finally {
            $filesystem->remove($staticDir);
        }
    }

    public function testRemoteMediaStreamIsClosedAfterWriteFailure(): void
    {
        $stream = fopen('php://temp', 'w+');
        self::assertIsResource($stream);
        $storage = self::createStub(FilesystemOperator::class);
        $storage->method('listContents')->willReturn(new DirectoryListing([new FileAttributes('remote.jpg')]));
        $storage->method('readStream')->willReturn($stream);
        $failure = new IOException('Media destination could not be written.');
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects(self::once())->method('dumpFile')->willThrowException($failure);
        $generator = $this->getGenerator(sys_get_temp_dir().'/pushword-remote-media-'.uniqid());
        $generator->setMediaStorage(new MediaStorageAdapter($storage, '', isLocal: false));
        new ReflectionProperty(MediaGenerator::class, 'filesystem')->setValue($generator, $filesystem);

        $this->expectExceptionObject($failure);

        try {
            $generator->generate('localhost.dev');
        } finally {
            self::assertSame('Unknown', get_resource_type($stream));
        }
    }

    public function testIncrementalRemoteCacheUsesListingTimestampsWhenAvailable(): void
    {
        $filesystem = new Filesystem();
        $staticDir = sys_get_temp_dir().'/pushword-remote-cache-'.uniqid();
        $date = 1700000000;
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects(self::exactly(2))->method('listContents')->willReturnMap([
            ['', false, new DirectoryListing([])],
            ['', true, new DirectoryListing([
                new FileAttributes('md/current.webp', lastModified: $date),
                new FileAttributes('md/updated.webp', lastModified: $date + 1),
                new FileAttributes('md/current-without-timestamp.webp'),
                new FileAttributes('md/updated-without-timestamp.webp'),
                new FileAttributes('md/missing.webp'),
            ])],
        ]);
        $storage->expects(self::exactly(2))->method('lastModified')->willReturnMap([
            ['md/current.webp', $date],
            ['md/updated.webp', $date + 1],
            ['md/current-without-timestamp.webp', $date],
            ['md/updated-without-timestamp.webp', $date + 1],
        ]);
        $storage->expects(self::exactly(3))->method('readStream')->willReturnCallback(static function (string $path) {
            $stream = fopen('php://temp', 'w+');
            self::assertIsResource($stream);
            fwrite($stream, 'downloaded '.$path);
            rewind($stream);

            return $stream;
        });

        $generator = $this->getGenerator($staticDir);
        $generator->setMediaStorage(new MediaStorageAdapter($storage, '', isLocal: false));
        $generator->setMediaCacheStorage(new MediaCacheStorageAdapter($storage, isLocal: false));
        $generator->setIncremental(true);

        try {
            foreach (['current', 'updated', 'current-without-timestamp', 'updated-without-timestamp'] as $name) {
                $file = $staticDir.'/media/md/'.$name.'.webp';
                $filesystem->dumpFile($file, 'already published');
                $filesystem->touch($file, $date);
            }

            $generator->generate('localhost.dev');

            foreach (['current', 'current-without-timestamp'] as $name) {
                self::assertSame('already published', file_get_contents($staticDir.'/media/md/'.$name.'.webp'));
            }

            foreach (['updated', 'updated-without-timestamp', 'missing'] as $name) {
                self::assertSame('downloaded md/'.$name.'.webp', file_get_contents($staticDir.'/media/md/'.$name.'.webp'));
            }
        } finally {
            $filesystem->remove($staticDir);
        }
    }

    private function getGenerator(string $staticDir): MediaGenerator
    {
        self::bootKernel();
        $generator = self::getContainer()->get(GeneratorBag::class)->get(MediaGenerator::class);
        self::assertInstanceOf(MediaGenerator::class, $generator);
        $generator->setStaticDirOverride($staticDir);

        return $generator;
    }
}
