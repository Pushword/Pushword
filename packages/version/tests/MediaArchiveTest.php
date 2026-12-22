<?php

declare(strict_types=1);

namespace Pushword\Version\Tests;

use DateTimeImmutable;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Pushword\Version\MediaArchive\ArchivingStorage;
use Pushword\Version\MediaArchive\MediaArchive;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class MediaArchiveTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/pw-media-archive-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->dir.'/media');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testAKeptFileIsMovedAsideAndCanBePutBack(): void
    {
        $archive = $this->archive();
        file_put_contents($this->dir.'/media/a.txt', 'old');

        $reference = $archive->keep('a.txt');
        self::assertNotNull($reference);
        self::assertFileDoesNotExist($this->dir.'/media/a.txt');
        self::assertStringEqualsFile($archive->path($reference), 'old');
        self::assertTrue($archive->has($reference));
        self::assertSame($reference, $archive->lastArchived('a.txt'));

        file_put_contents($this->dir.'/media/a.txt', 'partial');
        $archive->putBack('a.txt', $reference);
        self::assertStringEqualsFile($this->dir.'/media/a.txt', 'old');
        self::assertNull($archive->lastArchived('a.txt'));
    }

    public function testNothingIsKeptWithoutRetentionALocalFileOrForASymlink(): void
    {
        file_put_contents($this->dir.'/media/a.txt', 'old');
        symlink($this->dir.'/media/a.txt', $this->dir.'/media/link.txt');

        self::assertNull($this->archive(0)->keep('a.txt'));
        self::assertNull($this->archive()->keep('missing.txt'));
        self::assertNull($this->archive()->keep('link.txt'));
        self::assertFileExists($this->dir.'/media/a.txt');
        self::assertTrue(is_link($this->dir.'/media/link.txt'));
    }

    public function testOnlyAWellFormedExistingReferenceIsKnown(): void
    {
        $archive = $this->archive();
        file_put_contents($this->dir.'/secret', 'x');

        self::assertFalse($archive->has(''));
        self::assertFalse($archive->has('20200101/missing'));
        self::assertFalse($archive->has('../secret'));
    }

    public function testPruneKeepsTheLastRetainedDay(): void
    {
        self::assertSame(0, $this->archive()->prune(), 'no archive yet');

        $last = new DateTimeImmutable('-30 days')->format('Ymd');
        $expired = new DateTimeImmutable('-31 days')->format('Ymd');
        new Filesystem()->mkdir([$this->dir.'/archive/'.$last, $this->dir.'/archive/'.$expired, $this->dir.'/archive/other']);

        self::assertSame(1, $this->archive()->prune());
        self::assertDirectoryExists($this->dir.'/archive/'.$last);
        self::assertDirectoryDoesNotExist($this->dir.'/archive/'.$expired);
        self::assertDirectoryExists($this->dir.'/archive/other');
    }

    public function testResetForgetsWhatWasArchived(): void
    {
        $archive = $this->archive();
        file_put_contents($this->dir.'/media/a.txt', 'old');
        $archive->keep('a.txt');

        $archive->reset();

        self::assertNull($archive->lastArchived('a.txt'));
    }

    public function testReplacingAndDeletingThroughTheStorageKeepsThePreviousBytes(): void
    {
        $archive = $this->archive();
        $storage = new ArchivingStorage(new Flysystem(new LocalFilesystemAdapter($this->dir.'/media')), $archive);
        $storage->write('a.txt', 'one');

        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, 'two');
        rewind($stream);
        $storage->writeStream('a.txt', $stream);
        self::assertSame('two', $storage->read('a.txt'));
        self::assertStringEqualsFile($archive->path((string) $archive->lastArchived('a.txt')), 'one');

        $storage->delete('a.txt');
        self::assertFalse($storage->fileExists('a.txt'));
        self::assertStringEqualsFile($archive->path((string) $archive->lastArchived('a.txt')), 'two');
    }

    public function testAFailedWritePutsThePreviousFileBack(): void
    {
        file_put_contents($this->dir.'/media/a.txt', 'old');
        $failure = new RuntimeException('disk full');
        $inner = self::createStub(FilesystemOperator::class);
        $inner->method('write')->willThrowException($failure);
        $inner->method('writeStream')->willThrowException($failure);
        $storage = new ArchivingStorage($inner, $this->archive());

        foreach ([$storage->write(...), $storage->writeStream(...)] as $write) {
            try {
                $write('a.txt', 'new');
                self::fail('the failure must reach the caller');
            } catch (RuntimeException $runtimeException) {
                self::assertSame($failure, $runtimeException);
            }

            self::assertStringEqualsFile($this->dir.'/media/a.txt', 'old');
        }
    }

    public function testDeletionGoesToTheInnerStorageWhenNothingIsArchived(): void
    {
        $inner = $this->createMock(FilesystemOperator::class);
        $inner->expects(self::once())->method('delete')->with('remote.txt');
        $inner->expects(self::once())->method('move')->with('a', 'b', []);
        $inner->expects(self::once())->method('copy')->with('a', 'c', []);
        $inner->method('fileSize')->willReturn(7);

        $storage = new ArchivingStorage($inner, $this->archive());
        $storage->delete('remote.txt');
        $storage->move('a', 'b');
        $storage->copy('a', 'c');

        self::assertSame(7, $storage->fileSize('a'));
    }

    private function archive(int $retentionDays = 30): MediaArchive
    {
        return new MediaArchive($this->dir.'/media', $this->dir.'/archive', $retentionDays);
    }
}
