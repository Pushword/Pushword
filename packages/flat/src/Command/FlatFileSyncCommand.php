<?php

declare(strict_types=1);

namespace Pushword\Flat\Command;

use Pushword\Core\Command\AgentOutputTrait;
use Pushword\Core\Service\BackgroundProcessManager;
use Pushword\Core\Service\ProcessOutputStorage;
use Pushword\Core\Service\SharedOutputInterface;
use Pushword\Core\Service\SqliteBackupManager;
use Pushword\Core\Service\TeeOutput;
use Pushword\Flat\FlatFileSync;
use Pushword\Flat\Service\DeferredExportProcessor;
use Pushword\Flat\Service\FlatChangeDetector;
use Pushword\Flat\Service\FlatLockManager;
use Pushword\Flat\Service\GitAutoCommitter;
use Pushword\Flat\Sync\SnippetSync;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Stopwatch\Stopwatch;

#[AsCommand(
    name: 'pw:flat:sync',
    description: 'Syncing database toward flat yaml files (and json for media).'
)]
final class FlatFileSyncCommand
{
    use AgentOutputTrait;

    private const string PROCESS_TYPE = 'flat-sync';

    private const string COMMAND_PATTERN = 'pw:flat:sync';

    private bool $agentMode = false;

    /** Suppress agent JSON emission during nested (consume-pending) recursion. */
    private bool $silent = false;

    /** @var array<string, array<string, int>> entity => operation => count, over every host of the run */
    private array $counts = [];

    /** @var array{invalid: array<string, list<string>>, undeclared: array<string, int>, missing_required: array<string, int>} */
    private array $schemaReport = ['invalid' => [], 'undeclared' => [], 'missing_required' => []];

    public function __construct(
        private readonly FlatFileSync $flatFileSync,
        private readonly Stopwatch $stopWatch,
        private readonly BackgroundProcessManager $processManager,
        private readonly ProcessOutputStorage $outputStorage,
        private readonly FlatLockManager $lockManager,
        private readonly FlatChangeDetector $changeDetector,
        private readonly SqliteBackupManager $backupManager,
        private readonly DeferredExportProcessor $deferredExportProcessor,
        private readonly GitAutoCommitter $gitAutoCommitter,
    ) {
    }

    /** @param string[] $page */
    public function __invoke(
        InputInterface $input,
        OutputInterface $output,
        #[Argument(name: 'host')]
        ?string $host,
        #[Option(name: 'force', shortcut: 'f')]
        bool $force = false,
        #[Option(description: 'Entity type to sync (page, media, conversation, snippet, all)', name: 'entity')]
        string $entity = 'all',
        #[Option(description: 'Sync mode: auto (detect), import (flat to db), export (db to flat)', name: 'mode', shortcut: 'm')]
        string $mode = 'auto',
        #[Option(description: 'Create a database backup before import', name: 'backup')]
        bool $backup = false,
        #[Option(description: 'Consume pending export flag and run batched export', name: 'consume-pending')]
        bool $consumePending = false,
        #[Option(description: 'Page slug(s) to sync (repeatable, implies --entity=page)', name: 'page')]
        array $page = [],
        #[Option(description: 'Output format: auto (compact JSON when an AI agent is detected), agent (force JSON), or text', name: 'format')]
        string $format = 'auto',
    ): int {
        $this->agentMode = $this->isAgentFormat($format);

        if ($consumePending) {
            return $this->handleConsumePending($input, $output);
        }

        // Normalize entity to lowercase to avoid case-sensitivity issues
        $entity = strtolower($entity);

        if ([] !== $page) {
            $entity = 'page';
        }

        $willImport = 'import' === $mode || 'auto' === $mode;
        if ($willImport && $backup && ! $this->backupManager->isSupported()) {
            $message = 'The --backup option supports SQLite databases only. Back up the database server first, then rerun without --backup.';
            if ($this->agentMode) {
                $this->writeAgentJson($output, ['tool' => 'pw:flat:sync', 'result' => 'failed', 'message' => $message]);
            } else {
                $output->writeln('<error>'.$message.'</error>');
            }

            return Command::FAILURE;
        }

        $hosts = null !== $host ? [$host] : $this->flatFileSync->getHosts();
        $lockedHosts = array_values(array_filter($hosts, $this->lockManager->isWebhookLocked(...)));
        if ($lockedHosts === $hosts) {
            return $this->refuse('Sync blocked', 'webhook lock active', $lockedHosts, $output);
        }

        $syncedHosts = array_diff($hosts, $lockedHosts);

        // Check if same process type is already running (via PID file)
        $pidFile = $this->processManager->getPidFilePath(self::PROCESS_TYPE);
        $this->processManager->cleanupStaleProcess($pidFile);
        $processInfo = $this->processManager->getProcessInfo($pidFile);

        if ($processInfo['isRunning']) {
            if ($this->agentMode) {
                if (! $this->silent) {
                    $this->writeAgentJson($output, ['tool' => 'pw:flat:sync', 'result' => 'running', 'pid' => $processInfo['pid']]);
                }
            } else {
                $output->writeln('<error>Flat sync is already running (PID: '.$processInfo['pid'].').</error>');
            }

            return Command::FAILURE;
        }

        // Register this process and setup shared output
        $this->processManager->registerProcess($pidFile, self::COMMAND_PATTERN);

        // Only clear storage if not already initialized by web controller
        $currentStatus = $this->outputStorage->getStatus(self::PROCESS_TYPE);
        if ('running' !== $currentStatus) {
            $this->outputStorage->clear(self::PROCESS_TYPE);
            $this->outputStorage->setStatus(self::PROCESS_TYPE, 'running');
        }

        // Create tee output to write to both console and shared storage
        $sharedOutput = new SharedOutputInterface($this->outputStorage, self::PROCESS_TYPE);
        $teeOutput = new TeeOutput([$output, $sharedOutput]);

        try {
            if (! $this->agentMode) {
                $teeOutput->writeln('<comment>PID: '.getmypid().'</comment>');
            }

            $this->stopWatch->start('sync');

            // Set tee output and stopwatch for progress reporting (silenced for agents)
            $this->flatFileSync->setOutput($this->agentMode ? new NullOutput() : $teeOutput);
            $this->flatFileSync->setStopwatch($this->stopWatch);

            // Backup database before import (unless disabled)
            if ($willImport && $backup && $this->backupManager->databaseExists()) {
                $backupFileName = $this->backupManager->create();
                if (! $this->agentMode) {
                    $teeOutput->writeln(\sprintf('<comment>Database backup created: %s</comment>', $backupFileName));
                }
            }

            $this->counts = [];
            $this->schemaReport = ['invalid' => [], 'undeclared' => [], 'missing_required' => []];
            if (null !== $host) {
                $this->syncHost($host, $force, $entity, $mode, $page);
                $this->reportHost();
            } else {
                foreach ($syncedHosts as $appHost) {
                    if (! $this->agentMode) {
                        $teeOutput->writeln(\sprintf('<info>Syncing %s...</info>', $appHost));
                    }

                    $this->syncHost($appHost, $force, $entity, $mode, $page);
                    $this->reportHost($appHost.'/');
                }
            }

            $event = $this->stopWatch->stop('sync');
            $duration = $event->getDuration();

            if ($this->agentMode) {
                if (! $this->silent) {
                    $this->writeAgentJson($teeOutput, $this->buildSyncSummary($duration, $mode, $lockedHosts));
                }
            } else {
                $this->displaySummary(new SymfonyStyle($input, $teeOutput), $duration, $mode);
                $this->printTimingBreakdown($teeOutput);
                $teeOutput->writeln(\sprintf('<comment>:: peak memory: %.1f MB</comment>', memory_get_peak_usage(true) / 1024 / 1024));
            }

            $this->reportLeftOutHosts($lockedHosts, 'webhook lock active', $teeOutput);

            // Release auto-lock and invalidate change detector cache for synced hosts
            foreach ($syncedHosts as $syncedHost) {
                $this->lockManager->releaseAutoLock($syncedHost);
                $this->changeDetector->invalidateCache($syncedHost);
            }

            $this->outputStorage->setStatus(self::PROCESS_TYPE, 'completed');

            return Command::SUCCESS;
        } finally {
            // Clean up PID file
            $this->processManager->unregisterProcess($pidFile);
        }
    }

    /**
     * Every host of the run is locked.
     *
     * @param string[] $lockedHosts
     */
    private function refuse(string $outcome, string $cause, array $lockedHosts, OutputInterface $output): int
    {
        if (! $this->agentMode) {
            $output->writeln(\sprintf('<error>%s: %s.</error>', $outcome, $cause));
            foreach (array_unique(array_map($this->describeLock(...), $lockedHosts)) as $lock) {
                $output->writeln(\sprintf('<comment>%s</comment>', $lock));
            }

            $output->writeln('<info>CI/CD should retry after lock is released.</info>');
        } elseif (! $this->silent) {
            $this->writeAgentJson($output, ['tool' => 'pw:flat:sync', 'result' => 'blocked', 'message' => $cause]);
        }

        return Command::FAILURE;
    }

    /** @param string[] $lockedHosts */
    private function reportLeftOutHosts(array $lockedHosts, string $cause, OutputInterface $output): void
    {
        if ($this->agentMode) {
            return;
        }

        foreach ($lockedHosts as $lockedHost) {
            $output->writeln(\sprintf('<comment>%s left out, %s. %s</comment>', $lockedHost, $cause, $this->describeLock($lockedHost)));
        }
    }

    private function describeLock(string $host): string
    {
        $lockInfo = $this->lockManager->getActiveLock($host);

        return \sprintf(
            'Locked by: %s | Reason: %s | Remaining: %ds',
            $lockInfo['lockedByUser'] ?? $lockInfo['lockedBy'] ?? 'unknown',
            $lockInfo['reason'] ?? 'N/A',
            $this->lockManager->getRemainingTime($host),
        );
    }

    private function handleConsumePending(InputInterface $input, OutputInterface $output): int
    {
        $pending = $this->deferredExportProcessor->readPendingFlag();

        if (null === $pending) {
            if ($this->agentMode) {
                $this->writeAgentJson($output, ['tool' => 'pw:flat:sync', 'result' => 'passed', 'mode' => 'consume-pending', 'pending' => false]);
            } else {
                $output->writeln('<info>No pending export flag found.</info>');
            }

            return Command::SUCCESS;
        }

        $entityTypes = $pending['entityTypes'];
        $hosts = $pending['hosts'];

        $entity = 1 === \count($entityTypes) ? $entityTypes[0] : 'all';

        if (! $this->agentMode) {
            $output->writeln(\sprintf(
                '<info>Consuming pending export: entities=%s, hosts=%s</info>',
                implode(',', $entityTypes) ?: 'all',
                implode(',', $hosts) ?: 'all',
            ));
        }

        $pendingHosts = [] !== $hosts ? $hosts : $this->flatFileSync->getHosts();
        $lockedHosts = array_values(array_filter($pendingHosts, $this->lockManager->holdsAutomaticSync(...)));
        $hostsToExport = array_values(array_diff($pendingHosts, $lockedHosts));

        // Clear flag before export to avoid losing flags written during export
        $this->deferredExportProcessor->clearPendingFlag();

        if ([] !== $lockedHosts) {
            $this->deferredExportProcessor->postpone($entityTypes, $lockedHosts);
            if ([] === $hostsToExport) {
                return $this->refuse('Export postponed', 'lock active', $lockedHosts, $output);
            }

            $this->reportLeftOutHosts($lockedHosts, 'lock active', $output);
        }

        // Suppress the nested invocations' own output; emit a single summary here.
        $innerFormat = $this->agentMode ? 'agent' : 'text';
        $this->silent = true;

        try {
            foreach ($hostsToExport as $exportedCount => $host) {
                $result = $this->__invoke($input, $output, $host, force: true, entity: $entity, mode: 'export', format: $innerFormat);
                if (Command::SUCCESS !== $result) {
                    // Refused, by another sync running or a webhook lock taken meanwhile.
                    $postponedHosts = \array_slice($hostsToExport, $exportedCount);
                    $this->deferredExportProcessor->postpone($entityTypes, $postponedHosts);

                    if ($this->agentMode) {
                        $this->writeAgentJson($output, ['tool' => 'pw:flat:sync', 'result' => 'failed', 'mode' => 'consume-pending', 'host' => $host, 'postponed_hosts' => $postponedHosts]);
                    } else {
                        $output->writeln(\sprintf('<comment>Export postponed: %s.</comment>', implode(', ', $postponedHosts)));
                    }

                    return $result;
                }
            }
        } finally {
            $this->silent = false;
        }

        // Git auto-commit after successful export
        $committed = false;
        if ($this->gitAutoCommitter->isEnabled()) {
            $committed = $this->gitAutoCommitter->commitIfChanges();
            if ($committed && ! $this->agentMode) {
                $output->writeln('<info>Git auto-commit: changes committed and pushed.</info>');
            }
        }

        if ($this->agentMode) {
            $this->writeAgentJson($output, [
                'tool' => 'pw:flat:sync',
                'result' => 'passed',
                'mode' => 'consume-pending',
                'hosts' => $hostsToExport,
                'entities' => $entityTypes,
                'committed' => $committed,
                ...$this->lockedHostsSummary($lockedHosts),
            ]);
        }

        return Command::SUCCESS;
    }

    /**
     * @param string[] $lockedHosts
     *
     * @return array{locked_hosts?: string[]}
     */
    private function lockedHostsSummary(array $lockedHosts): array
    {
        return [] !== $lockedHosts ? ['locked_hosts' => $lockedHosts] : [];
    }

    /**
     * @param string[] $lockedHosts
     *
     * @return array<string, mixed>
     */
    private function buildSyncSummary(float $duration, string $mode, array $lockedHosts): array
    {
        $imported = array_sum(array_column($this->counts, 'imported'));
        $exported = array_sum(array_column($this->counts, 'exported'));
        $deleted = array_sum(array_column($this->counts, 'deleted'));

        $displayMode = match (true) {
            'auto' !== $mode => $mode,
            $imported > 0 => 'import',
            $exported > 0 => 'export',
            default => 'auto',
        };

        $summary = [
            'tool' => 'pw:flat:sync',
            'result' => 'passed',
            'mode' => $displayMode,
            'imported' => $imported,
            'exported' => $exported,
            'deleted' => $deleted,
            'yaml_errors' => $this->counts['page']['yamlErrors'] ?? 0,
            'duration_ms' => (int) $duration,
            ...$this->lockedHostsSummary($lockedHosts),
        ];

        // Import and report, never block: schema findings ride along without
        // touching the exit code.
        foreach ($this->schemaReport as $key => $findings) {
            if ([] !== $findings) {
                $summary[$key] = $findings;
            }
        }

        return $summary;
    }

    /** @param string[] $pageSlugs */
    private function syncHost(string $host, bool $force, string $entity, string $mode, array $pageSlugs = []): void
    {
        match ($mode) {
            'import' => $this->flatFileSync->import($host, $entity, $force, $pageSlugs),
            'export' => $this->flatFileSync->export($host, force: $force, entity: $entity, pageSlugs: $pageSlugs),
            default => $this->flatFileSync->sync($host, $force, null, $entity, $pageSlugs),
        };
    }

    /**
     * The syncs only know what they did for their last host: read alone at the end of a run
     * over every host, a change imported for an earlier one was reported as no change.
     */
    private function reportHost(string $slugPrefix = ''): void
    {
        $mediaSync = $this->flatFileSync->mediaSync;
        $pageSync = $this->flatFileSync->pageSync;
        $snippetSync = $this->flatFileSync->snippetSync;

        $hostCounts = [
            'media' => [
                'imported' => $mediaSync->getImportedCount(),
                'skipped' => $mediaSync->getSkippedCount(),
                'deleted' => $mediaSync->getDeletedCount(),
                'exported' => $mediaSync->getExportedCount(),
            ],
            'page' => [
                'imported' => $pageSync->getImportedCount(),
                'skipped' => $pageSync->getSkippedCount(),
                'deleted' => $pageSync->getDeletedCount(),
                'exported' => $pageSync->getExportedCount(),
                'exportSkipped' => $pageSync->getExportSkippedCount(),
                'yamlErrors' => $pageSync->getYamlErrorCount(),
            ],
        ];
        if ($snippetSync instanceof SnippetSync) {
            $hostCounts['snippet'] = [
                'imported' => $snippetSync->getImportedCount(),
                'skipped' => $snippetSync->getSkippedCount(),
                'deleted' => $snippetSync->getDeletedCount(),
                'exported' => $snippetSync->getExportedCount(),
                'exportSkipped' => $snippetSync->getSkippedCount(),
            ];
        }

        foreach ($hostCounts as $entity => $counts) {
            foreach ($counts as $operation => $count) {
                $this->counts[$entity][$operation] = ($this->counts[$entity][$operation] ?? 0) + $count;
            }
        }

        $report = $pageSync->getSchemaReport();
        foreach ($report['invalid'] as $slug => $messages) {
            $this->schemaReport['invalid'][$slugPrefix.$slug] = $messages;
        }

        foreach (['undeclared', 'missing_required'] as $finding) {
            foreach ($report[$finding] as $key => $count) {
                $this->schemaReport[$finding][$key] = ($this->schemaReport[$finding][$key] ?? 0) + $count;
            }
        }
    }

    private function displaySummary(SymfonyStyle $io, float $duration, string $mode): void
    {
        $hasImportOps = 0 < array_sum(array_column($this->counts, 'imported')) + array_sum(array_column($this->counts, 'deleted'));
        $hasExportOps = 0 < array_sum(array_column($this->counts, 'exported'));

        // Use requested mode unless it's 'auto', then detect from operations
        $displayMode = 'auto' === $mode
            ? ($hasImportOps ? 'import' : ($hasExportOps ? 'export' : 'auto'))
            : $mode;

        $yamlErrors = $this->counts['page']['yamlErrors'] ?? 0;

        if (! $hasImportOps && ! $hasExportOps && 0 === $yamlErrors) {
            $io->success(\sprintf('Sync completed (%s mode - no changes detected). (%dms)', $displayMode, $duration));

            return;
        }

        $io->success(\sprintf('Sync completed (%s mode). (%dms)', $displayMode, $duration));

        if ($hasImportOps) {
            $io->table(['Type', 'Imported', 'Skipped', 'Deleted'], $this->summaryRows('imported', 'skipped', 'deleted'));
        }

        if ($hasExportOps) {
            $io->table(['Type', 'Exported', 'Skipped'], $this->summaryRows('exported', 'exportSkipped'));
        }

        if ($yamlErrors > 0) {
            $io->warning(\sprintf('%d file(s) skipped due to YAML front matter errors. Run `pw:flat:lint` for details.', $yamlErrors));
        }

        if ([] !== $this->schemaReport['invalid']) {
            $io->warning(\sprintf('%d page(s) violate the declared page properties (imported anyway). Run `pw:schema:dump` for the schema.', \count($this->schemaReport['invalid'])));
        }

        if ([] !== $this->schemaReport['missing_required']) {
            $io->warning('Missing required page properties: '.json_encode($this->schemaReport['missing_required'], \JSON_UNESCAPED_UNICODE));
        }
    }

    /** @return list<list<string|int>> */
    private function summaryRows(string ...$operations): array
    {
        $rows = [];
        foreach (['media' => 'Media', 'page' => 'Pages', 'snippet' => 'Snippets'] as $entity => $label) {
            if (isset($this->counts[$entity])) {
                $rows[] = [$label, ...array_map(fn (string $operation): int => $this->counts[$entity][$operation] ?? 0, array_values($operations))];
            }
        }

        return $rows;
    }

    private function printTimingBreakdown(OutputInterface $output): void
    {
        $sections = $this->stopWatch->getSections();
        $timings = [];

        $allowedEvents = ['media.sync', 'page.sync', 'conversation.sync', 'snippet.sync', 'media.detection', 'page.detection'];

        foreach ($sections as $section) {
            foreach ($section->getEvents() as $name => $event) {
                if (\in_array($name, $allowedEvents, true)) {
                    $timings[$name] = ($timings[$name] ?? 0) + $event->getDuration();
                }
            }
        }

        if ([] === $timings) {
            return;
        }

        // Build display with detection sub-timings
        $parts = [];
        foreach (['media.sync', 'page.sync', 'conversation.sync', 'snippet.sync'] as $name) {
            if (! isset($timings[$name])) {
                continue;
            }

            $shortName = match ($name) {
                'media.sync' => 'media',
                'page.sync' => 'pages',
                'conversation.sync' => 'conversation',
                'snippet.sync' => 'snippets',
            };

            $detectionKey = str_replace('.sync', '.detection', $name);
            $detectionMs = $timings[$detectionKey] ?? null;

            $parts[] = null !== $detectionMs
                ? \sprintf('%s: %dms (detection: %dms)', $shortName, $timings[$name], $detectionMs)
                : \sprintf('%s: %dms', $shortName, $timings[$name]);
        }

        $output->writeln('<comment>⏱ '.implode(' | ', $parts).'</comment>');
    }
}
