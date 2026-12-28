<?php

declare(strict_types=1);

namespace Pushword\Flat\Service;

use Psr\Log\LoggerInterface;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\Sync\SnippetSync;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

final readonly class GitAutoCommitter
{
    private const int MAX_HISTORY = 50;

    public function __construct(
        private bool $enabled,
        private FlatFileContentDirFinder $contentDirFinder,
        private FlatLockManager $lockManager,
        private SiteRegistry $apps,
        private LoggerInterface $logger,
        private string $varDir,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @return list<array{timestamp: int, success: bool, steps: list<array{command: string, success: bool, output: string}>}>
     */
    public function getHistory(): array
    {
        return $this->readStatusFile();
    }

    public function commitIfChanges(?string $host = null): bool
    {
        if (! $this->enabled) {
            return false;
        }

        $dir = null !== $host
            ? $this->contentDirFinder->get($host)
            : $this->contentDirFinder->getBaseDir();

        return $this->commit($dir, 'Auto-commit: content updated via admin');
    }

    /** Leaves out the sites under a manual or webhook lock: their files are being edited. */
    public function commit(string $dir, string $message): bool
    {
        // Taken without a host, the lock also covers what the sites share.
        if ($this->lockManager->holdsAutomaticSync()) {
            return false;
        }

        if (! is_dir($dir.'/.git') && ! is_dir(\dirname($dir).'/.git')) {
            $this->logger->info('GitAutoCommitter: no git repo found in {dir}, skipping', ['dir' => $dir]);

            return false;
        }

        // Find the actual git root
        $gitDir = is_dir($dir.'/.git') ? $dir : \dirname($dir);

        $pathspec = $this->pathspecWithoutLockedSites($gitDir);

        $status = new Process(['git', '-C', $gitDir, 'status', '--porcelain', ...$pathspec]);
        $status->run();

        if ('' === trim($status->getOutput())) {
            return false;
        }

        /** @var list<array{command: string, success: bool, output: string}> $steps */
        $steps = [];

        if (! $this->runStep($gitDir, ['add', '-A', ...$pathspec], 'git add -A', $steps)) {
            $this->saveStatus($steps, false);

            return false;
        }

        if (! $this->runStep($gitDir, ['commit', '-m', $message, ...$pathspec], 'git commit', $steps)) {
            $this->saveStatus($steps, false);

            return false;
        }

        // Git refuses to pull over the changes left out, which matters only if the remote has moved:
        // the push then fails too, and the commit goes with the next one.
        $this->runStep($gitDir, ['pull', '--rebase'], 'git pull --rebase', $steps);
        $pushOk = $this->runStep($gitDir, ['push'], 'git push', $steps);

        $this->saveStatus($steps, $pushOk);

        return true;
    }

    /** @return string[] empty when no locked site has its files in the repository */
    private function pathspecWithoutLockedSites(string $gitDir): array
    {
        $lockedDirs = [];
        foreach ($this->apps->getHosts() as $host) {
            if (! $this->lockManager->holdsAutomaticSync($host) || ! $this->contentDirFinder->has($host)) {
                continue;
            }

            $lockedDirs[] = $this->contentDirFinder->get($host);
            if ($this->apps->getDefault()->getMainHost() === $host) {
                // The global snippets are exported with the default site.
                $lockedDirs[] = $this->contentDirFinder->getBaseDir().'/'.SnippetSync::DIR;
            }
        }

        // Git fails on a path outside the repository or ignored by it, even to exclude it.
        $lockedDirs = array_filter($lockedDirs, static fn (string $dir): bool => Path::isBasePath($gitDir, $dir)
            && 0 !== new Process(['git', '-C', $gitDir, 'check-ignore', '--quiet', $dir])->run());

        return [] === $lockedDirs ? [] : [
            '--',
            '.',
            ...array_map(static fn (string $dir): string => ':(exclude,literal)'.$dir, $lockedDirs),
        ];
    }

    /**
     * @param string[]                                                    $args
     * @param list<array{command: string, success: bool, output: string}> &$steps
     */
    private function runStep(string $gitDir, array $args, string $label, array &$steps): bool
    {
        $process = new Process(['git', '-C', $gitDir, ...$args]);
        $process->run();

        $steps[] = [
            'command' => $label,
            'success' => $process->isSuccessful(),
            'output' => $process->isSuccessful() ? $process->getOutput() : $process->getErrorOutput(),
        ];

        if (! $process->isSuccessful()) {
            $this->logger->warning('GitAutoCommitter: {label} failed: {error}', [
                'label' => $label,
                'error' => $process->getErrorOutput(),
            ]);
        }

        return $process->isSuccessful();
    }

    private function statusFilePath(): string
    {
        return $this->varDir.'/git-autocommit-status.json';
    }

    /**
     * @return list<array{timestamp: int, success: bool, steps: list<array{command: string, success: bool, output: string}>}>
     */
    private function readStatusFile(): array
    {
        $file = $this->statusFilePath();
        if (! file_exists($file)) {
            return [];
        }

        /** @var list<array{timestamp: int, success: bool, steps: list<array{command: string, success: bool, output: string}>}> */
        return json_decode(file_get_contents($file) ?: '[]', true);
    }

    /**
     * @param list<array{command: string, success: bool, output: string}> $steps
     */
    private function saveStatus(array $steps, bool $success): void
    {
        $history = $this->readStatusFile();

        array_unshift($history, [
            'timestamp' => time(),
            'success' => $success,
            'steps' => $steps,
        ]);

        file_put_contents(
            $this->statusFilePath(),
            json_encode(\array_slice($history, 0, self::MAX_HISTORY), \JSON_PRETTY_PRINT),
        );
    }
}
