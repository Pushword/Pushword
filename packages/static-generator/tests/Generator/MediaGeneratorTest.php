<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\Generator;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use Pushword\Core\Service\MediaCacheStorageAdapter;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Core\Site\SiteRegistry;
use Pushword\StaticGenerator\Generator\AbstractGenerator;
use Pushword\StaticGenerator\Generator\MediaGenerator;
use Pushword\StaticGenerator\GeneratorBag;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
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

    /** A site that switches to symlinks keeps its previous output: only the copies must go. */
    public function testTheCopiesOfAnEarlierBuildBecomeSymlinks(): void
    {
        $filesystem = new Filesystem();
        $root = sys_get_temp_dir().'/pushword-media-switch-'.uniqid();
        $staticMediaDir = $root.'/static/media';
        $filesystem->dumpFile($root.'/media/photo.jpg', 'original');
        $filesystem->dumpFile($root.'/public/media/xs/photo.webp', 'variant');
        $filesystem->dumpFile($root.'/public/media/xs/new.webp', 'new variant');
        $filesystem->symlink('../../media/photo.jpg', $root.'/public/media/photo.jpg');
        $filesystem->dumpFile($root.'/shared/linked.jpg', 'outside the library');
        $filesystem->symlink('../../shared/linked.jpg', $root.'/public/media/linked.jpg');
        $filesystem->dumpFile($staticMediaDir.'/photo.jpg', 'copy');
        $filesystem->dumpFile($staticMediaDir.'/xs/photo.webp', 'copy');
        $filesystem->dumpFile($staticMediaDir.'/by-hand.txt', 'not a media');

        $generator = $this->getGenerator($root.'/static');
        $siteConfig = self::getContainer()->get(SiteRegistry::class)->get('localhost.dev');
        $this->setMediaDirs($generator, $root.'/media', $root.'/public/media');
        $generator->setIncremental(true);

        try {
            $siteConfig->setCustomProperty('static_symlink', false);
            $generator->generate('localhost.dev');
            self::assertFalse(is_link($staticMediaDir.'/photo.jpg'));
            self::assertFalse(is_link($staticMediaDir.'/linked.jpg'));
            self::assertSame('outside the library', file_get_contents($staticMediaDir.'/linked.jpg'));
            self::assertFalse(is_link($staticMediaDir.'/xs'));

            $siteConfig->setCustomProperty('static_symlink', true);
            $generator->generate('localhost.dev');
            self::assertSame('../../media/photo.jpg', readlink($staticMediaDir.'/photo.jpg'));
            self::assertSame('../../shared/linked.jpg', readlink($staticMediaDir.'/linked.jpg'));
            self::assertSame('../../public/media/xs', readlink($staticMediaDir.'/xs'));
            self::assertSame('new variant', file_get_contents($staticMediaDir.'/xs/new.webp'));
            self::assertSame('original', file_get_contents($root.'/media/photo.jpg'));
            self::assertSame('variant', file_get_contents($root.'/public/media/xs/photo.webp'));
            self::assertSame('not a media', file_get_contents($staticMediaDir.'/by-hand.txt'));
        } finally {
            $siteConfig->setCustomProperty('static_symlink', false);
            $filesystem->remove($root);
        }
    }

    /** Written through a broken link, the copy would land wherever that link points. */
    public function testAnIncrementalCopyWritesWhatChangedAndReplacesBrokenLinks(): void
    {
        $filesystem = new Filesystem();
        $root = sys_get_temp_dir().'/pushword-media-copy-'.uniqid();
        $staticMediaDir = $root.'/static/media';
        foreach (['edited', 'unchanged', 'unlinked'] as $name) {
            $filesystem->dumpFile($root.'/media/'.$name.'.jpg', 'original');
        }

        $filesystem->dumpFile($staticMediaDir.'/edited.jpg', 'published');
        $filesystem->touch($staticMediaDir.'/edited.jpg', time() - 10);
        $filesystem->dumpFile($staticMediaDir.'/unchanged.jpg', 'published');
        $filesystem->touch($staticMediaDir.'/unchanged.jpg', time() + 10);
        $filesystem->mkdir($root.'/elsewhere');
        symlink('../../elsewhere/unlinked.jpg', $staticMediaDir.'/unlinked.jpg');

        $generator = $this->getGenerator($root.'/static');
        $this->setMediaDirs($generator, $root.'/media', $root.'/public/media');
        $generator->setIncremental(true);

        try {
            $generator->generate('localhost.dev');
            self::assertSame('original', file_get_contents($staticMediaDir.'/edited.jpg'));
            self::assertSame('published', file_get_contents($staticMediaDir.'/unchanged.jpg'));
            self::assertSame('original', file_get_contents($staticMediaDir.'/unlinked.jpg'));
            self::assertFileDoesNotExist($root.'/elsewhere/unlinked.jpg');
        } finally {
            $filesystem->remove($root);
        }
    }

    /** An output folder that holds the library itself: replacing a copy would delete the masters. */
    public function testTheLibraryItselfIsNeverReplaced(): void
    {
        $filesystem = new Filesystem();
        $root = sys_get_temp_dir().'/pushword-media-same-'.uniqid();
        $filesystem->dumpFile($root.'/media/photo.jpg', 'original');
        $filesystem->dumpFile($root.'/media/xs/photo.webp', 'variant');

        $generator = $this->getGenerator($root);
        $siteConfig = self::getContainer()->get(SiteRegistry::class)->get('localhost.dev');
        $this->setMediaDirs($generator, $root.'/media', $root.'/media');

        try {
            $siteConfig->setCustomProperty('static_symlink', true);
            $generator->generate('localhost.dev');
            self::assertSame('original', file_get_contents($root.'/media/photo.jpg'));
            self::assertSame('variant', file_get_contents($root.'/media/xs/photo.webp'));
            self::assertFalse(is_link($root.'/media/xs'));
        } finally {
            $siteConfig->setCustomProperty('static_symlink', false);
            $filesystem->remove($root);
        }
    }

    private function setMediaDirs(MediaGenerator $generator, string $mediaDir, string $mediaCacheDir): void
    {
        new ReflectionProperty(AbstractGenerator::class, 'params')->setValue($generator, new ParameterBag([
            'pw.public_media_dir' => 'media',
            'pw.media_dir' => $mediaDir,
            'pw.media_cache_dir' => $mediaCacheDir,
        ]));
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
