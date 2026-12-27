<?php

declare(strict_types=1);

namespace Pushword\PageScanner\Tests\Scanner;

use PHPUnit\Framework\TestCase;
use Pushword\PageScanner\Scanner\PageScanResult;
use Pushword\PageScanner\Scanner\ParallelPageScanner;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

final class ParallelPageScannerTest extends TestCase
{
    /** Stands for the worker command: scans nothing, keeps its arguments, fails on the page asked. */
    private const string CONSOLE = <<<'PHP'
        <?php
        require %s;
        [, $command, $jobFile, $resultFile] = $argv;
        $ids = json_decode(file_get_contents($jobFile), true);
        file_put_contents(__DIR__.'/arguments-'.$ids[0], implode(' ', [$command, ...array_slice($argv, 4), 'pages', ...$ids]));
        $results = [];
        foreach ($ids as $id) {
            if (13 === $id) {
                fwrite(STDERR, 'page 13 broke the worker');
                exit(3);
            }
            if (404 !== $id) {
                $results[$id] = new Pushword\PageScanner\Scanner\PageScanResult($id, 'localhost.dev', 'page-'.$id, true, [], ["localhost.dev/page-$id" => ["\xE9"]], [], 0);
            }
            echo '.';
        }
        file_put_contents($resultFile, serialize($results));
        PHP;

    private string $projectDir;

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->projectDir = sys_get_temp_dir().'/pw-parallel-scan-'.bin2hex(random_bytes(6));
        $this->filesystem->dumpFile(
            $this->projectDir.'/bin/console',
            \sprintf(self::CONSOLE, var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true)),
        );
        $this->filesystem->mkdir($this->projectDir.'/var');
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->projectDir);
    }

    public function testResultsComeBackInTheOrderAskedWhateverTheWorkerThatFoundThem(): void
    {
        $progress = [];
        $results = iterator_to_array($this->scanner()->scan([5, 9, 404, 2, 7], 2, false, static function (int $scanned) use (&$progress): void {
            $progress[] = $scanned;
        }), false);

        self::assertSame([5, 9, 2, 7], array_column($results, 'id'), 'a page unpublished since the listing is left out');
        self::assertContainsOnlyInstancesOf(PageScanResult::class, $results);
        self::assertSame(['localhost.dev/page-5' => ["\xE9"]], $results[0]->edges, 'invalid UTF-8 from a page survives the trip');
        self::assertSame(5, end($progress));
        self::assertSame([], $this->scratchFiles());

        self::assertStringEndsWith(' pages 5 404 7', $this->argumentsOf(5), 'pages are dealt in turn, for shares of equal weight');
        self::assertStringEndsWith(' pages 9 2', $this->argumentsOf(9));
    }

    public function testWorkersRunInTheEnvironmentOfTheirParent(): void
    {
        iterator_to_array($this->scanner()->scan([1, 2], 2, false, static function (): void {}), false);
        self::assertSame('pw:page-scan-worker --env=staging --no-debug pages 1', $this->argumentsOf(1));
        self::assertSame('pw:page-scan-worker --env=staging --no-debug pages 2', $this->argumentsOf(2));

        iterator_to_array($this->scanner(debug: true)->scan([3], 1, true, static function (): void {}), false);
        self::assertSame('pw:page-scan-worker --env=staging --check-unpublished pages 3', $this->argumentsOf(3));
    }

    public function testALostWorkerFailsTheScanRatherThanShorteningTheReport(): void
    {
        try {
            iterator_to_array($this->scanner()->scan([1, 13, 2, 3], 2, false, static function (): void {}), false);
            self::fail('half a corpus must not read as a scan');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('exit 3', $runtimeException->getMessage());
            self::assertStringContainsString('page 13 broke the worker', $runtimeException->getMessage());
        }

        self::assertSame([], $this->scratchFiles());
    }

    private function scanner(bool $debug = false): ParallelPageScanner
    {
        return new ParallelPageScanner($this->filesystem, $this->projectDir.'/var', $this->projectDir, 'staging', $debug);
    }

    private function argumentsOf(int $firstPageId): string
    {
        return $this->filesystem->readFile($this->projectDir.'/bin/arguments-'.$firstPageId);
    }

    /** @return list<string> */
    private function scratchFiles(): array
    {
        return array_values(array_map(strval(...), iterator_to_array(new Finder()->ignoreDotFiles(false)->files()->in($this->projectDir.'/var'))));
    }
}
