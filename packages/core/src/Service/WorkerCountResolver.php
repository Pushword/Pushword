<?php

declare(strict_types=1);

namespace Pushword\Core\Service;

use Symfony\Component\Process\Process;

/** How many processes a command may split its pages over. */
final class WorkerCountResolver
{
    private const int MEMORY_PER_WORKER_MB = 100;

    private const int MIN_PAGES_FOR_PARALLEL = 10;

    /**
     * @param int $requested         zero detects the count from the CPU and the available memory
     * @param int $maximum           zero sets no limit
     * @param int $minPages          below this, starting workers costs more than it saves
     * @param int $memoryPerWorkerMb what one worker is expected to use
     */
    public static function resolve(
        int $requested,
        int $pageCount,
        int $maximum = 0,
        int $minPages = self::MIN_PAGES_FOR_PARALLEL,
        int $memoryPerWorkerMb = self::MEMORY_PER_WORKER_MB,
    ): int {
        $limit = $maximum > 0 ? min($maximum, $pageCount) : $pageCount;
        if ($requested > 0) {
            return min($requested, $limit);
        }

        if ($pageCount < $minPages) {
            return 1;
        }

        $cpuLimit = self::detectCpuCount();
        $memoryLimit = max(1, (int) floor(self::detectAvailableMemoryMb() / $memoryPerWorkerMb));

        return min($cpuLimit, $memoryLimit, $limit);
    }

    private static function detectCpuCount(): int
    {
        $process = new Process(['nproc']);
        $process->run();

        return $process->isSuccessful() ? (int) trim($process->getOutput()) : 4;
    }

    private static function detectAvailableMemoryMb(): int
    {
        if (is_readable('/proc/meminfo')) {
            $content = file_get_contents('/proc/meminfo');
            if (\is_string($content) && 1 === preg_match('/MemAvailable:\s+(\d+)\s+kB/', $content, $matches)) {
                return (int) ((int) $matches[1] / 1024);
            }
        }

        // Fallback: assume enough memory for CPU-based limit
        return self::detectCpuCount() * self::MEMORY_PER_WORKER_MB;
    }
}
