<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service;

use PHPUnit\Framework\TestCase;
use Pushword\Core\Service\ProcessOutputStorage;
use Symfony\Component\Filesystem\Filesystem;

final class ProcessOutputStorageTest extends TestCase
{
    private string $varDir;

    private ProcessOutputStorage $storage;

    protected function setUp(): void
    {
        $this->varDir = sys_get_temp_dir().'/pw-process-output-'.bin2hex(random_bytes(6));
        $this->storage = new ProcessOutputStorage(new Filesystem(), $this->varDir);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->varDir);
    }

    public function testReadsOnlyAppendedBytesAtThePreviousOffset(): void
    {
        self::assertSame(['content' => '', 'offset' => 0], $this->storage->read('scan', 100));

        $this->storage->write('scan', "début\n");
        $initial = $this->storage->read('scan');
        self::assertSame(['content' => "début\n", 'offset' => 7], $initial);

        $this->storage->write('scan', "fin\n");
        self::assertSame(['content' => "fin\n", 'offset' => 11], $this->storage->read('scan', $initial['offset']));
        self::assertSame(['content' => '', 'offset' => 11], $this->storage->read('scan', 11));
    }

    public function testClampsOffsetsToTheFileBounds(): void
    {
        $this->storage->write('scan', 'abc');

        self::assertSame(['content' => 'bc', 'offset' => 3], $this->storage->read('scan', -2));
        self::assertSame(['content' => 'abc', 'offset' => 3], $this->storage->read('scan', -9));
        self::assertSame(['content' => '', 'offset' => 3], $this->storage->read('scan', 100));
    }

    public function testReadingTheTailDoesNotAllocateTheConsumedPrefix(): void
    {
        new Filesystem()->mkdir($this->varDir);
        $stream = fopen($this->storage->getOutputFilePath('scan'), 'w');
        self::assertIsResource($stream);
        $prefixLength = 16 * 1024 * 1024;

        try {
            self::assertSame(0, fseek($stream, $prefixLength));
            self::assertSame(4, fwrite($stream, "end\n"));
        } finally {
            fclose($stream);
        }

        $before = memory_get_usage();
        memory_reset_peak_usage();
        $tail = $this->storage->read('scan', $prefixLength);
        $allocated = memory_get_peak_usage() - $before;

        self::assertSame(['content' => "end\n", 'offset' => $prefixLength + 4], $tail);
        self::assertLessThan($prefixLength, $allocated);
    }
}
