<?php

declare(strict_types=1);

namespace Pushword\PageScanner\Command;

use Pushword\Core\Command\AgentOutputTrait;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Service\BackgroundProcessManager;
use Pushword\Core\Service\ProcessOutputStorage;
use Pushword\Core\Service\SharedOutputInterface;
use Pushword\Core\Service\TeeOutput;
use Pushword\Core\Service\WorkerCountResolver;
use Pushword\PageScanner\Controller\PageScannerController;
use Pushword\PageScanner\Scanner\PageBatchScanner;
use Pushword\PageScanner\Scanner\PageScannerService;
use Pushword\PageScanner\Scanner\PageScanResult;
use Pushword\PageScanner\Scanner\ParallelPageScanner;
use Pushword\PageScanner\Scanner\ParallelUrlChecker;
use Pushword\PageScanner\Service\ErrorIgnoreRules;
use Pushword\PageScanner\Service\LinkGraphStorage;

use function Safe\gzencode;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * @phpstan-import-type CorpusState from PageRepository
 *
 * @phpstan-type ScanError array{code: string, message: string, page: array{id: int, slug: string, h1: string, metaRobots: string, host: string}}
 */
#[AsCommand(
    name: 'pw:page-scan',
    description: 'Find dead links, 404, 301 and more in your content.'
)]
final class PageScannerCommand
{
    use AgentOutputTrait;

    private const string PROCESS_TYPE = 'page-scanner';

    private const string COMMAND_PATTERN = 'pw:page-scan';

    /** Below this, starting workers, each loading the corpus, costs more than it saves. */
    private const int MIN_PAGES_FOR_WORKERS = 100;

    /** Peak measured on hosts of 450 and 760 pages, rounded up. */
    private const int MEMORY_PER_WORKER_MB = 200;

    /**
     * @param string[] $errorsToIgnore
     */
    public function __construct(
        private readonly PageScannerService $scanner,
        private readonly Filesystem $filesystem,
        private readonly PageRepository $pageRepo,
        private readonly ParallelUrlChecker $parallelUrlChecker,
        private readonly BackgroundProcessManager $processManager,
        private readonly ProcessOutputStorage $outputStorage,
        private readonly LinkGraphStorage $linkGraphStorage,
        private readonly PageBatchScanner $batchScanner,
        private readonly ParallelPageScanner $parallelScanner,
        private readonly array $errorsToIgnore,
        private readonly int $maxWorkers,
        string $varDir,
    ) {
        PageScannerController::setFileCache($varDir);
    }

    /**
     * @return array<int, array<ScanError>>
     */
    private function scanAll(string $host, int $requestedWorkers, bool $checkUnpublished): array
    {
        $this->scannedNodes = [];
        $this->edges = [];
        $this->pagesScanned = 0;
        $this->scanCompleted = true;

        // Fingerprint each corpus BEFORE rendering it, so that a page edited while
        // the scan runs reads as stale afterwards rather than as scanned. The hosts
        // come from the corpus itself: an all-hosts scan writes one snapshot per
        // host, and every node it can produce belongs to a page in this list.
        $corpus = $this->pageRepo->findPublishedHostsById($host);
        $this->corpusAtScanStart = [];
        foreach (array_unique($corpus) as $pageHost) {
            $this->corpusAtScanStart[$pageHost] = $this->pageRepo->getPublishedCorpusState($pageHost);
        }

        $pagesCount = \count($corpus);
        // A limit stops at the first page past it, which only one process can tell.
        $workers = $this->limit > 0 ? 1 : WorkerCountResolver::resolve(
            $requestedWorkers,
            $pagesCount,
            $this->maxWorkers,
            self::MIN_PAGES_FOR_WORKERS,
            self::MEMORY_PER_WORKER_MB,
        );

        $this->human(\sprintf('Scanning %d pages...', $pagesCount));

        $externalChecks = [];
        $errors = [];
        $errorNbr = 0;
        $lastLineWasError = false;

        foreach ($this->scanPages($host, array_keys($corpus), $workers, $checkUnpublished) as $result) {
            ++$this->pagesScanned;
            $route = $result->host.'/'.($result->slug ?: 'index');

            // Progress indicator: overwrite line unless previous was an error
            if (! $this->agentMode && 1 === $workers) {
                $this->output?->write(($lastLineWasError ? '' : "\r").\sprintf('Scanning... [%d/%d]', $this->pagesScanned, $pagesCount));
            }

            $lastLineWasError = false;
            array_push($externalChecks, ...$result->externalChecks);
            $this->edges += $result->edges;

            // The graph is the indexable graph, the corpus pages_list() builds by
            // default. A noindex page is scanned like any other — it still has links
            // to check — but it is not a node: as a target it is an orphan by design
            // (search, checkout, guest post), and as a source it hands out inbound
            // links no editor chose. A redirection is not a node either: a 301 is not
            // a page, and it renders no HTML to take links from.
            if ($result->indexable) {
                $this->scannedNodes[] = $result->host.'/'.$result->slug;
            }

            if (! $this->agentMode && $result->durationMs > 500 && $this->output instanceof OutputInterface && $this->output->isVerbose()) {
                $this->output->writeln("\n".\sprintf('<comment>⏱ %s: %dms (slow)</comment>', $route, $result->durationMs));
                $lastLineWasError = true;
            }

            if ([] !== $result->errors) {
                $errors[$result->id] = $result->errors;
                $visibleErrors = array_filter($result->errors, fn (array $error): bool => ! $this->mustIgnoreError($error));

                if (! $this->agentMode && [] !== $visibleErrors) {
                    $this->output?->writeln("\n".$route);
                    foreach ($visibleErrors as $error) {
                        $this->output?->writeln('  <error>➜ '.$this->formatErrorForCli($error['message']).'</error> <comment>['.$error['code'].']</comment>');
                    }

                    $lastLineWasError = true;
                }

                // An ignored error is one the site already decided to live with.
                $errorNbr += \count($visibleErrors);
            }

            if ($this->limit > 0 && $errorNbr > $this->limit) {
                $this->human("\n".\sprintf('Too many errors (>%d), stopping scan...', $this->limit));
                $this->scanCompleted = false;

                break;
            }
        }

        if (! $this->agentMode && ! $lastLineWasError) {
            $this->output?->writeln('');
        }

        if ($this->skipExternal) {
            return $errors;
        }

        $linkedDocsScanner = $this->scanner->linkedDocsScanner;
        $linkedDocsScanner->setDeferredExternalChecks($externalChecks);

        // Parallel external URL validation
        $externalUrls = $linkedDocsScanner->getCollectedExternalUrls();
        $urlCount = \count($externalUrls);
        if ($urlCount > 0) {
            $this->human(\sprintf('Checking %d external URLs in parallel...', $urlCount));
            $this->stopwatch?->start('external.urls');
            $urlResults = $this->parallelUrlChecker->checkUrls($externalUrls, $this->recheck);
            $this->stopwatch?->stop('external.urls');
            $linkedDocsScanner->setExternalUrlResults($urlResults);
        }

        // Resolve deferred external URL errors
        foreach ($linkedDocsScanner->resolveDeferredExternalErrors() as $pageId => $pageErrors) {
            foreach ($pageErrors as $error) {
                if (! $this->agentMode && ! $this->mustIgnoreError($error)) {
                    $route = $error['page']['host'].'/'.$error['page']['slug'];
                    $this->output?->writeln($route.' <error>➜ '.$this->formatErrorForCli($error['message']).'</error> <comment>['.$error['code'].']</comment>');
                }
            }

            $errors[$pageId] = [...($errors[$pageId] ?? []), ...$pageErrors];
        }

        return $errors;
    }

    /**
     * @param list<int> $ids
     *
     * @return iterable<PageScanResult> in the order of the ids, whatever the number of workers
     */
    private function scanPages(string $host, array $ids, int $workers, bool $checkUnpublished): iterable
    {
        if (1 >= $workers) {
            return $this->batchScanner->scan($this->pageRepo->getPublishedPages($host, orderBy: ['id ASC']), $checkUnpublished, $this->stopwatch);
        }

        $this->human(\sprintf('Using %d workers', $workers));

        return $this->parallelScanner->scan($ids, $workers, $checkUnpublished, function (int $scanned) use ($ids): void {
            if (! $this->agentMode) {
                $this->output?->write("\r".\sprintf('Scanning... [%d/%d]', $scanned, \count($ids)));
            }
        });
    }

    private ?OutputInterface $output = null;

    private bool $skipExternal = false;

    private bool $recheck = false;

    private int $limit = 0;

    private bool $agentMode = false;

    private int $pagesScanned = 0;

    /** @var list<string> `host/slug` of every page actually rendered, the link graph's nodes. */
    private array $scannedNodes = [];

    /** @var array<string, list<string>> */
    private array $edges = [];

    /** @var array<string, CorpusState> what each scanned host's corpus looked like when the loop started. */
    private array $corpusAtScanStart = [];

    /** False when the error limit aborted the loop: the graph would then be missing edges. */
    private bool $scanCompleted = true;

    private ?Stopwatch $stopwatch = null;

    /**
     * Write a human-facing line, suppressed when emitting agent-optimized output.
     */
    private function human(string $message): void
    {
        if (! $this->agentMode) {
            $this->output?->writeln($message);
        }
    }

    /**
     * Emit a single compact JSON document for AI agents: pages grouped, ignored
     * errors filtered out, no ANSI/progress noise. Inspired by laravel/pao.
     *
     * @param array<int, array<ScanError>> $errors
     */
    private function printAgentSummary(OutputInterface $output, array $errors, int $durationMs): void
    {
        $issues = [];
        $errorCount = 0;

        foreach ($errors as $pageErrors) {
            $route = '';
            $reported = [];
            foreach ($pageErrors as $error) {
                $route = $error['page']['host'].'/'.$error['page']['slug'];
                if ($this->mustIgnoreError($error)) {
                    continue;
                }

                // The code is what `errors_to_ignore` takes, so an agent reading this
                // can silence a finding without having to guess its identity.
                $reported[] = ['code' => $error['code'], 'message' => $this->formatErrorForCli($error['message'])];
            }

            if ([] !== $reported) {
                $issues[] = ['page' => $route, 'errors' => $reported];
                $errorCount += \count($reported);
            }
        }

        $summary = [
            'tool' => 'pw:page-scan',
            'result' => [] === $issues ? 'passed' : 'failed',
            'pages_scanned' => $this->pagesScanned,
            'pages_with_errors' => \count($issues),
            'errors' => $errorCount,
            'issues' => $issues,
            'duration_ms' => $durationMs,
        ];

        $this->writeAgentJson($output, $summary);
    }

    private function formatErrorForCli(string $message): string
    {
        // Replace HTML formatting with CLI-friendly equivalents
        $message = str_replace(['<code>', '</code>'], '`', $message);
        $message = str_replace('<br>', ' ', $message);

        // Extract content from textarea (error excerpts)
        if (1 === preg_match('/<textarea[^>]*>([^<]*)<\/textarea>/i', $message, $matches)) {
            $excerpt = trim($matches[1]);
            $message = (string) preg_replace('/<textarea[^>]*>[^<]*<\/textarea>/i', '', $message);
            $message = trim($message);
            if ('' !== $excerpt) {
                $message .= ' → `'.$excerpt.'`';
            }
        }

        // Remove any remaining HTML tags
        $message = strip_tags($message);

        // Clean up multiple spaces
        $message = (string) preg_replace('/\s+/', ' ', $message);

        return trim($message);
    }

    /**
     * @param ScanError $error
     */
    private function mustIgnoreError(array $error): bool
    {
        return ErrorIgnoreRules::isIgnored(
            $this->errorsToIgnore,
            $error['page']['host'].'/'.$error['page']['slug'],
            $error['code'],
            $error['message'],
        );
    }

    /**
     * A scan takes minutes and only writes its caches at the very end, so a path
     * it cannot write is worth catching before the work, not after losing it.
     * Checked, never cleaned: these names are ours, but a directory sitting on one
     * was put there by something we do not know, and deleting it blind is worse
     * than saying so.
     */
    private function findBlockedCachePath(?string $host): ?string
    {
        $candidates = [PageScannerController::fileCache()];
        if (null !== $host && '' !== $host) {
            $candidates[] = PageScannerController::fileCache().'--'.$host;
        }

        foreach ($candidates as $candidate) {
            if (is_dir($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function __invoke(
        OutputInterface $output,
        #[Argument(name: 'host')]
        ?string $host,
        #[Option(description: 'Skip external link checks', name: 'skip-external')]
        bool $skipExternal = false,
        #[Option(description: 'Re-check every external URL instead of reading the cached verdict', name: 'recheck')]
        bool $recheck = false,
        #[Option(description: 'Stop after N errors (0 = no limit)', name: 'limit')]
        int $limit = 0,
        #[Option(description: 'Report links pointing to unpublished pages (off by default — those links are hidden at render time)', name: 'check-unpublished')]
        bool $checkUnpublished = false,
        #[Option(description: 'Number of parallel workers (0=auto, 1=sequential)', name: 'workers', shortcut: 'w')]
        int $workers = 0,
        #[Option(description: 'Output format: auto (compact JSON when an AI agent is detected), agent (force JSON), or text', name: 'format')]
        string $format = 'auto',
    ): int {
        $this->skipExternal = $skipExternal;
        $this->recheck = $recheck;
        $this->limit = $limit;
        $this->agentMode = $this->isAgentFormat($format);

        if (null !== ($blocked = $this->findBlockedCachePath($host))) {
            $message = $blocked.' is a directory, but the scan writes its cache there as a file. '
                .'Nothing in Pushword creates it — move it aside, and check what does.';
            if ($this->agentMode) {
                $this->writeAgentJson($output, ['tool' => 'pw:page-scan', 'result' => 'failed', 'message' => $message]);
            } else {
                $output->writeln('<error>'.$message.'</error>');
            }

            return Command::FAILURE;
        }

        $processType = null === $host || '' === $host ? self::PROCESS_TYPE : self::PROCESS_TYPE.'--'.$host;

        // Check if same process type is already running (via PID file)
        $pidFile = $this->processManager->getPidFilePath($processType);
        $this->processManager->cleanupStaleProcess($pidFile);
        $processInfo = $this->processManager->getProcessInfo($pidFile);

        if ($processInfo['isRunning'] && null !== $processInfo['pid']) {
            if ($this->agentMode) {
                // Never stream the other process's human output into agent output.
                $this->writeAgentJson($output, [
                    'tool' => 'pw:page-scan',
                    'result' => 'running',
                    'pid' => $processInfo['pid'],
                    'message' => 'A scan is already running; re-run once it completes.',
                ]);

                return Command::SUCCESS;
            }

            return $this->streamRunningOutput($output, $processInfo['pid'], $processType);
        }

        // Register this process and setup shared output
        $this->processManager->registerProcess($pidFile, self::COMMAND_PATTERN);

        // Only clear storage if not already initialized by web controller
        // (web controller sets status to 'running' before starting background process)
        $currentStatus = $this->outputStorage->getStatus($processType);
        if ('running' !== $currentStatus) {
            $this->outputStorage->clear($processType);
            $this->outputStorage->setStatus($processType, 'running');
        }

        // Create tee output to write to both console and shared storage
        $sharedOutput = new SharedOutputInterface($this->outputStorage, $processType);
        $teeOutput = new TeeOutput([$output, $sharedOutput]);
        $this->output = $teeOutput;

        try {
            if (! $this->agentMode) {
                $teeOutput->writeln('<comment>PID: '.getmypid().'</comment>');
            }

            $this->stopwatch = new Stopwatch();
            $this->stopwatch->start('scan');

            $errors = $this->scanAll($host ?? '', $workers, $checkUnpublished);
            $cacheFile = null === $host || '' === $host
                ? PageScannerController::fileCache()
                : PageScannerController::fileCache().'--'.$host;
            $this->filesystem->dumpFile($cacheFile, gzencode(serialize($errors), 1));

            // An aborted loop leaves the graph missing every edge of the pages it
            // never rendered, which would read as orphans. Keep the last good one.
            if ($this->scanCompleted) {
                $this->linkGraphStorage->writeAll(
                    $this->scannedNodes,
                    $this->edges,
                    $this->corpusAtScanStart,
                );
            }

            $event = $this->stopwatch->stop('scan');

            if ($this->agentMode) {
                $this->printAgentSummary($teeOutput, $errors, (int) $event->getDuration());
            } else {
                $teeOutput->writeln(\sprintf('done... (%dms)', $event->getDuration()));
                $this->printTimingBreakdown($teeOutput);
                $teeOutput->writeln(\sprintf('<comment>:: peak memory: %.1f MB</comment>', memory_get_peak_usage(true) / 1024 / 1024));
            }

            $this->outputStorage->setStatus($processType, 'completed');

            return Command::SUCCESS;
        } finally {
            // Clean up PID file
            $this->processManager->unregisterProcess($pidFile);
        }
    }

    private function printTimingBreakdown(OutputInterface $output): void
    {
        if (! $this->stopwatch instanceof Stopwatch) {
            return;
        }

        $sections = $this->stopwatch->getSections();
        $timings = [];

        foreach ($sections as $section) {
            foreach ($section->getEvents() as $name => $event) {
                // Skip our main event and internal Symfony events
                if ('scan' === $name) {
                    continue;
                }

                if ('__section__' === $name) {
                    continue;
                }

                // Only include our custom timing events
                if (! \in_array($name, ['preload.caches', 'external.urls', 'scanPage'], true)) {
                    continue;
                }

                $timings[$name] = ($timings[$name] ?? 0) + $event->getDuration();
            }
        }

        if ([] === $timings) {
            return;
        }

        arsort($timings);

        $parts = [];
        foreach ($timings as $name => $duration) {
            $shortName = match ($name) {
                'preload.caches' => 'preload',
                'external.urls' => 'external',
                default => 'scan',
            };
            $parts[] = \sprintf('%s: %dms', $shortName, $duration);
        }

        $output->writeln('<comment>⏱ '.implode(' | ', $parts).'</comment>');
    }

    private function streamRunningOutput(OutputInterface $output, int $pid, string $processType): int
    {
        $output->writeln('<info>A page scan is already running (PID: '.$pid.'). Streaming its output...</info>');

        $offset = 0;
        while (true) {
            $result = $this->outputStorage->read($processType, $offset);
            if ('' !== $result['content']) {
                $output->write($result['content']);
                $offset = $result['offset'];
            }

            if ('running' !== $this->outputStorage->getStatus($processType)) {
                break;
            }

            if (! $this->processManager->isProcessAlive($pid, self::COMMAND_PATTERN)) {
                $output->writeln('<error>Process '.$pid.' is no longer running.</error>');

                break;
            }

            usleep(500_000);
        }

        // Final read to capture any output written after last check
        $result = $this->outputStorage->read($processType, $offset);
        if ('' !== $result['content']) {
            $output->write($result['content']);
        }

        return Command::SUCCESS;
    }
}
