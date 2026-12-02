<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Service\MediaStorageAdapter;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

final class MediaStorageAdapterTest extends TestCase
{
    public function testCopiesRemoteOriginalFromAStreamAndReusesTheLocalFile(): void
    {
        $name = 'media-stream-'.bin2hex(random_bytes(6)).'.jpg';
        $expectedPath = sys_get_temp_dir().'/'.sha1($name).'_'.$name;
        $content = str_repeat("media\x00content", 1024);
        $stream = fopen('php://temp', 'w+');
        self::assertIsResource($stream);
        fwrite($stream, $content);
        rewind($stream);

        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects($this->once())->method('readStream')->with($name)->willReturn($stream);
        $storage->expects($this->never())->method('read');
        $adapter = new MediaStorageAdapter($storage, '/unused', isLocal: false);

        try {
            self::assertSame($expectedPath, $adapter->getLocalPath($name));
            self::assertStringEqualsFile($expectedPath, $content);
            self::assertFalse(\is_resource($stream));
            self::assertSame($expectedPath, $adapter->getLocalPath($name));
        } finally {
            if (is_file($expectedPath)) {
                unlink($expectedPath);
            }
        }
    }

    public function testReturnsAnAbsentLocalPathWhenTheSourceIsMissing(): void
    {
        $name = 'media-stream-missing-'.bin2hex(random_bytes(6)).'.jpg';
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects($this->once())->method('readStream')->with($name)
            ->willThrowException(UnableToReadFile::fromLocation($name));
        $adapter = new MediaStorageAdapter($storage, '/unused', isLocal: false);

        self::assertFileDoesNotExist($adapter->getLocalPath($name));
    }

    public function testClosesTheStreamWhenTheLocalWriteFails(): void
    {
        $stream = fopen('php://temp', 'w+');
        self::assertIsResource($stream);
        $storage = self::createStub(FilesystemOperator::class);
        $storage->method('readStream')->willReturn($stream);
        $filesystem = self::createStub(Filesystem::class);
        $filesystem->method('dumpFile')->willThrowException(new IOException('Cannot write to temporary storage'));
        $adapter = new MediaStorageAdapter($storage, '/unused', false, $filesystem);

        $this->expectException(IOException::class);

        try {
            $adapter->getLocalPath('original.jpg');
        } finally {
            self::assertFalse(\is_resource($stream));
        }
    }
}
