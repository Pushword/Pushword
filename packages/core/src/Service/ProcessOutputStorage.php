<?php

declare(strict_types=1);

namespace Pushword\Core\Service;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Shared storage for process output using filesystem.
 * Enables CLI-started processes to share their output with the web UI.
 */
final readonly class ProcessOutputStorage
{
    public function __construct(
        private Filesystem $filesystem,
        private string $varDir,
    ) {
    }

    public function write(string $processType, string $message): void
    {
        $filePath = $this->getOutputFilePath($processType);

        $this->filesystem->appendToFile($filePath, $message);
    }

    /**
     * @return array{content: string, offset: int}
     */
    public function read(string $processType, int $offset = 0): array
    {
        $stream = @fopen($this->getOutputFilePath($processType), 'r');
        if (false === $stream) {
            return ['content' => '', 'offset' => 0];
        }

        try {
            $stat = fstat($stream);
            if (false === $stat) {
                return ['content' => '', 'offset' => 0];
            }

            $length = $stat['size'];
            $start = $offset < 0 ? max(0, $length + $offset) : min($offset, $length);
            if ($start === $length) {
                return ['content' => '', 'offset' => $length];
            }

            $content = stream_get_contents($stream, $length - $start, $start);

            return false === $content
                ? ['content' => '', 'offset' => 0]
                : ['content' => $content, 'offset' => $start + \strlen($content)];
        } finally {
            fclose($stream);
        }
    }

    public function clear(string $processType): void
    {
        $this->filesystem->remove($this->getOutputFilePath($processType));
        $this->filesystem->remove($this->getStatusFilePath($processType));
    }

    public function setStatus(string $processType, string $status): void
    {
        $this->filesystem->dumpFile($this->getStatusFilePath($processType), $status);
    }

    public function getStatus(string $processType): ?string
    {
        $statusFile = $this->getStatusFilePath($processType);
        if (! $this->filesystem->exists($statusFile)) {
            return null;
        }

        $status = file_get_contents($statusFile);

        return false !== $status ? trim($status) : null;
    }

    /**
     * Move a status forward, but only for a task someone already follows.
     *
     * Most background tasks are nobody's business to poll — there is one per
     * resized image — and each status file written for them would stay in var/
     * forever. Writing only over an existing file keeps the vocabulary shared
     * between dispatcher, handler and command without creating that litter.
     */
    public function updateTrackedStatus(string $processType, string $status): void
    {
        if (null === $this->getStatus($processType)) {
            return;
        }

        $this->setStatus($processType, $status);
    }

    public function getOutputFilePath(string $processType): string
    {
        return $this->varDir.'/'.$processType.'-output.txt';
    }

    private function getStatusFilePath(string $processType): string
    {
        return $this->varDir.'/'.$processType.'-status.txt';
    }
}
