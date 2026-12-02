<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Generator;

use Exception;

use function Safe\copy;

use Symfony\Component\Process\Process;

class Compressor
{
    /** @var array<CompressionAlgorithm> */
    public readonly array $availableCompressors;

    /** @var array<Process> */
    private array $runningProcesses = [];

    private readonly int $maxConcurrentProcesses;

    /**
     * @param array<CompressionAlgorithm>|null $availableCompressors
     */
    public function __construct(
        ?array $availableCompressors = null,
        public readonly int $brotliQuality = CompressionAlgorithm::BROTLI_QUALITY,
        public readonly bool $reuseBrotli = true,
    ) {
        if (null !== $availableCompressors) {
            $this->availableCompressors = $availableCompressors;
        } else {
            $detected = [];
            foreach (CompressionAlgorithm::cases() as $algorithm) {
                if ($this->isAlgorithmInstalled($algorithm)) {
                    $detected[] = $algorithm;
                }
            }

            $this->availableCompressors = $detected;
        }

        $this->maxConcurrentProcesses = $this->detectCpuCount();
    }

    public function __destruct()
    {
        $this->waitForCompressionToFinish();
    }

    private function detectCpuCount(): int
    {
        $process = new Process(['nproc']);
        $process->run();

        return $process->isSuccessful() ? (int) trim($process->getOutput()) : 4;
    }

    private function isAlgorithmInstalled(CompressionAlgorithm $algorithm): bool
    {
        if ($algorithm->hasNativeSupport()) {
            return true;
        }

        $process = new Process(['which', $algorithm->value]);
        $process->run();

        return $process->isSuccessful();
    }

    private function isAlgorithmAvailable(CompressionAlgorithm $algorithm): bool
    {
        return \in_array($algorithm, $this->availableCompressors, true);
    }

    public function compressFile(string $filePath, ?string $previousFilePath = null): void
    {
        if ([] === $this->availableCompressors) {
            return;
        }

        // The old release only supplies compressed bytes after a fresh render matches it.
        $unchanged = null !== $previousFilePath
            && $previousFilePath !== $filePath
            && is_file($previousFilePath)
            && file_get_contents($previousFilePath) === file_get_contents($filePath);

        foreach ($this->availableCompressors as $algorithm) {
            $extension = $algorithm->getExtension();
            if ($unchanged && ($this->reuseBrotli || CompressionAlgorithm::Brotli !== $algorithm)
                && is_file($previousFilePath.$extension) && filesize($previousFilePath.$extension) > 0) {
                copy($previousFilePath.$extension, $filePath.$extension);
            } else {
                $this->compress($filePath, $algorithm);
            }
        }
    }

    public function compress(string $filePath, CompressionAlgorithm $algorithm): void
    {
        if (! $this->isAlgorithmAvailable($algorithm)) {
            return;
        }

        // Try native PHP compression first (no process spawn)
        $content = $algorithm->hasNativeSupport() ? file_get_contents($filePath) : false;
        if (false !== $content) {
            $compressed = $algorithm->nativeCompress($content, $this->brotliQuality);
            if (null !== $compressed) {
                file_put_contents($filePath.$algorithm->getExtension(), $compressed);

                return;
            }
        }

        $this->throttleIfNeeded();

        try {
            $cmd = match ($algorithm) {
                CompressionAlgorithm::Zstd => 'zstd -f --zstd=wlog=23 --stdout '.escapeshellarg($filePath).' > '.escapeshellarg($filePath.'.zst'),
                CompressionAlgorithm::Brotli => 'brotli --quality='.$this->brotliQuality.' --stdout '.escapeshellarg($filePath).' > '.escapeshellarg($filePath.'.br'),
                CompressionAlgorithm::Gzip => 'gzip -c '.escapeshellarg($filePath).' > '.escapeshellarg($filePath.'.gz'),
            };

            $process = Process::fromShellCommandline($cmd);
            $process->start();
            $this->runningProcesses[] = $process;
        } catch (Exception $exception) {
            throw new Exception('Failed to compress `'.$filePath.'` with `'.$algorithm->value.'`: '.$exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    public function waitForCompressionToFinish(): void
    {
        foreach ($this->runningProcesses as $process) {
            if ($process->isRunning()) {
                $process->wait();
            }

            if (! $process->isSuccessful()) {
                throw new Exception('Compression failed: '.$process->getErrorOutput());
            }
        }

        $this->runningProcesses = [];
    }

    private function throttleIfNeeded(): void
    {
        // Remove finished processes first
        $this->runningProcesses = array_filter(
            $this->runningProcesses,
            static fn (Process $p): bool => $p->isRunning()
        );

        if (\count($this->runningProcesses) < $this->maxConcurrentProcesses) {
            return;
        }

        // Wait for at least one process to finish (blocking, no CPU waste)
        $processToWait = reset($this->runningProcesses);
        if (false !== $processToWait) {
            $processToWait->wait();
        }

        // Clean up after waiting
        $this->runningProcesses = array_filter(
            $this->runningProcesses,
            static fn (Process $p): bool => $p->isRunning()
        );
    }
}
