<?php

declare(strict_types=1);

namespace Pushword\PageScanner\Scanner;

use Generator;
use Pushword\PageScanner\Command\PageScanWorkerCommand;
use RuntimeException;

use function Safe\unserialize;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** Splits a corpus over {@see PageScanWorkerCommand} processes and gives their results back in corpus order. */
final readonly class ParallelPageScanner
{
    public function __construct(
        private Filesystem $filesystem,
        private string $varDir,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
        #[Autowire(param: 'kernel.debug')]
        private bool $debug,
    ) {
    }

    /**
     * @param list<int>           $pageIds
     * @param callable(int): void $onProgress called with the number of pages scanned so far
     *
     * @return Generator<int, PageScanResult>
     */
    public function scan(array $pageIds, int $workerCount, bool $checkUnpublished, callable $onProgress): Generator
    {
        $chunks = array_fill(0, $workerCount, []);
        foreach ($pageIds as $index => $id) {
            $chunks[$index % $workerCount][] = $id;
        }

        // The pid keeps two hosts scanned at once out of each other's files.
        $scratch = $this->varDir.'/.page-scan-worker-'.getmypid().'-';
        $files = [];
        $processes = [];

        try {
            foreach ($chunks as $worker => $chunk) {
                $files[] = $jobFile = $scratch.$worker.'.json';
                $files[] = $resultFile = $scratch.$worker.'.result';
                $this->filesystem->dumpFile($jobFile, json_encode($chunk, \JSON_THROW_ON_ERROR));

                // Workers must run in the parent's environment: without it they
                // re-resolve APP_ENV from .env and would read another database.
                $command = ['php', 'bin/console', PageScanWorkerCommand::NAME, $jobFile, $resultFile, '--env='.$this->environment];
                if (! $this->debug) {
                    $command[] = '--no-debug';
                }

                if ($checkUnpublished) {
                    $command[] = '--check-unpublished';
                }

                $processes[$resultFile] = new Process($command, $this->projectDir, timeout: null);
                $processes[$resultFile]->start();
            }

            $this->wait($processes, $onProgress);

            $results = [];
            foreach (array_keys($processes) as $resultFile) {
                /** @var array<int, PageScanResult> $scanned */
                $scanned = unserialize($this->filesystem->readFile($resultFile), ['allowed_classes' => [PageScanResult::class]]);
                $results += $scanned;
            }

            foreach ($pageIds as $id) {
                // Unpublished since the corpus was listed: no worker found it.
                if (isset($results[$id])) {
                    yield $results[$id];
                }
            }
        } finally {
            foreach ($processes as $process) {
                $process->stop(0);
            }

            $this->filesystem->remove($files);
        }
    }

    /**
     * @param array<string, Process> $processes
     * @param callable(int): void    $onProgress
     */
    private function wait(array $processes, callable $onProgress): void
    {
        $scanned = 0;
        do {
            $running = false;
            foreach ($processes as $process) {
                $running = $process->isRunning() || $running;
                // A worker writes one character per page.
                $scanned += \strlen($process->getIncrementalOutput());

                // Half a corpus would read as a clean report: one lost worker fails the scan.
                if (! $process->isRunning() && ! $process->isSuccessful()) {
                    throw new RuntimeException(\sprintf('A page scan worker failed (exit %d: %s): %s', $process->getExitCode() ?? -1, $process->getExitCodeText() ?? 'unknown', trim($process->getErrorOutput()) ?: 'no error output'));
                }
            }

            $onProgress($scanned);
            if ($running) {
                usleep(50_000);
            }
        } while ($running);
    }
}
