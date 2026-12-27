<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator;

use DateTimeImmutable;
use LogicException;
use Psr\Log\LoggerInterface;
use Pushword\Core\Cache\RenderEpoch;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\ValueObject\PageRedirection;
use Pushword\Core\Image\ImageCachePolicy;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Service\EditorialTimezone;
use Pushword\Core\Service\WorkerCountResolver;
use Pushword\Core\Site\SiteConfig;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Utils\PathGuard;
use Pushword\StaticGenerator\Cache\PageCacheGeneratorInterface;
use Pushword\StaticGenerator\DependencyInjection\Configuration;
use Pushword\StaticGenerator\Event\StaticPostGenerateEvent;
use Pushword\StaticGenerator\Event\StaticPreGenerateEvent;
use Pushword\StaticGenerator\Generator\CompressionAlgorithm;
use Pushword\StaticGenerator\Generator\GeneratorInterface;
use Pushword\StaticGenerator\Generator\PageGenerator;
use Pushword\StaticGenerator\Generator\PagesGenerator;
use Pushword\StaticGenerator\Generator\RedirectionManager;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\Process;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Generate 1 App.
 *
 * @phpstan-import-type StaticPageMetadata from PageRepository
 */
final class StaticAppGenerator implements PageCacheGeneratorInterface
{
    private bool $abortGeneration = false;

    /** @var array<string> */
    private array $errors = [];

    private bool $incremental = false;

    private ?OutputInterface $output = null;

    private ?Stopwatch $stopwatch = null;

    private int $workers = 0;

    /** @var array<string, string> */
    private array $sampledEpochs = [];

    /** @var list<array{page: string, publishedAt: string}> */
    private array $scheduledPages = [];

    /** @var list<int> */
    private array $missingStaticPages = [];

    private ?LockFactory $lockFactory = null;

    public function __construct(
        private readonly SiteRegistry $apps,
        private readonly GeneratorBag $generatorBag,
        private readonly RedirectionManager $redirectionManager,
        private readonly LoggerInterface $logger,
        private readonly GenerationStateManager $stateManager,
        private readonly RenderEpoch $renderEpoch,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly PageRepository $pageRepository,
        private readonly EditorialTimezone $editorialTimezone,
        private readonly string $projectDir,
        private readonly string $environment,
        private readonly string $varDir,
        private readonly ?ImageCachePolicy $imageCachePolicy = null,
    ) {
    }

    /**
     * Epoch sampled once per host per generate() call. Pages are stamped with the
     * sample and the sample is recorded as sweptEpoch on success — never the
     * then-current value, so a bump landing mid-generation always reads as stale
     * on the next pass instead of being silently absorbed.
     */
    public function getSampledRenderEpoch(string $host): string
    {
        return $this->sampledEpochs[$host] ??= $this->renderEpoch->get($host);
    }

    /** A worker stamps its pages with the epoch its parent sampled, not with its own. */
    public function setSampledRenderEpoch(string $host, string $renderEpoch): void
    {
        $this->sampledEpochs[$host] = $renderEpoch;
    }

    public function setWorkers(int $workers): void
    {
        $this->workers = $workers;
    }

    public function setOutput(OutputInterface $output): void
    {
        $this->output = $output;
    }

    public function setStopwatch(Stopwatch $stopwatch): void
    {
        $this->stopwatch = $stopwatch;
    }

    public function getStopwatch(): ?Stopwatch
    {
        return $this->stopwatch;
    }

    public function writeln(string $message): void
    {
        $this->output?->writeln($message);
    }

    /**
     * @param ?string $hostToGenerate if null, generate all apps
     * @param bool    $incremental    if true, only regenerate changed pages
     *
     * @return int the number of site generated
     */
    public function generate(?string $hostToGenerate = null, bool $incremental = false): int
    {
        $this->incremental = $incremental;
        $this->errors = [];
        $this->abortGeneration = false;
        // A messenger worker reuses this service across messages: a sample kept
        // from a previous sweep would stamp post-bump renders with a pre-bump
        // epoch and the debounce would loop forever.
        $this->sampledEpochs = [];
        $this->scheduledPages = [];
        $i = 0;
        foreach ($this->apps->getHosts() as $host) {
            if (null !== $hostToGenerate && $hostToGenerate !== $host) {
                continue;
            }

            // Serialize whole-host runs (message handler, cron, manual): each run
            // read-modify-writes the shared state file. Flock releases on process
            // death, so no stale-lock TTL is needed. Workers spawned by this run
            // are not serialized — they write per-worker files the parent merges.
            $lock = $this->getLockFactory()->createLock('pw-static-'.$host);
            $lock->acquire(true);

            try {
                $this->stateManager->reload();
                $this->generateHost($host);
            } finally {
                $this->redirectionManager->reset();
                $this->stateManager->reset();
                $lock->release();
            }

            ++$i;
        }

        return $i;
    }

    private function getLockFactory(): LockFactory
    {
        return $this->lockFactory ??= new LockFactory(new FlockStore());
    }

    public function generatePage(string $host, string $page): void
    {
        $app = $this->apps->switchSite($host)->get();
        $this->assertImageCacheCompatible($app);

        if (self::isCacheMode($app)) {
            $app->setCustomProperty('static_dir', $this->getCacheDir($app));
        }

        $this->logger->info('Generating '.$host.'/'.$page);
        /** @var PagesGenerator $pagesGenerator */
        $pagesGenerator = $this->getGenerator(PagesGenerator::class);
        $pagesGenerator->generatePageBySlug($page);
    }

    public static function isCacheMode(SiteConfig $app): bool
    {
        return 'static' === $app->getStr('cache', 'none');
    }

    private function assertImageCacheCompatible(SiteConfig $app): void
    {
        if (true === $this->imageCachePolicy?->isOnDemand() && ! self::isCacheMode($app)) {
            throw new LogicException('Standalone static exports require image_cache_on_demand: false and a complete pw:image:cache warmup. HTML cache mode (cache: static) supports on-demand images.');
        }
    }

    public function getCacheDir(SiteConfig $app): string
    {
        // Tests isolate the cache dir per ParaTest worker to avoid races on public/cache/{host}/.
        $testVarDir = getenv('PUSHWORD_TEST_VAR_DIR');
        if (false !== $testVarDir && '' !== $testVarDir) {
            return $testVarDir.'/cache/'.$app->getMainHost();
        }

        return $this->projectDir.'/public/cache/'.$app->getMainHost();
    }

    /**
     * @throws RuntimeException
     * @throws LogicException
     */
    private function generateHost(string $host): void
    {
        $errorOffset = \count($this->errors);
        $app = $this->apps->switchSite($host)->get();
        $this->assertImageCacheCompatible($app);

        // Sample before any rendering: pages must never be stamped with an epoch
        // newer than the content they were rendered from.
        $sampledEpoch = $this->getSampledRenderEpoch($app->getMainHost());

        $this->reportScheduledPages($app->getMainHost());

        if (self::isCacheMode($app)) {
            $this->generateHostInCacheMode($app, $errorOffset);

            return;
        }

        $originalStaticDir = $app->getStr('static_dir');
        $filesystem = new Filesystem();
        $backupDir = $originalStaticDir.'~~';
        if (! $filesystem->exists($originalStaticDir) && $filesystem->exists($backupDir)) {
            $filesystem->rename($backupDir, $originalStaticDir);
        }

        $hasExistingHomePage = is_file($originalStaticDir.'/index.html');
        if ($hasExistingHomePage && [] === $this->pageRepository->findPublishedSlugs($host)) {
            $this->setError(\sprintf('No published pages found for %s; keeping the last published site.', $host));
            // The abort is per host: the next host must still build.
            $this->abortGeneration = false;

            return;
        }

        $this->cleanupStaleTempDirs($originalStaticDir, $filesystem);

        $this->eventDispatcher->dispatch(
            new StaticPreGenerateEvent($app, $originalStaticDir, $this->incremental),
        );

        $pages = $this->pageRepository->findPublishedStaticMetadata($host);
        // Only a previously exported file makes a held page a valid link target.
        $missing = [];
        foreach ($pages as $index => $page) {
            if (null !== $page['holdPublicationAt'] && ! is_file(PathGuard::joinUnder($originalStaticDir, $this->staticRelativePathForSlug($page['slug'])))) {
                $missing[] = $page['id'];
                unset($pages[$index]);
            }
        }

        $pages = array_values($pages);
        $missingHomePage = false;
        if (! $hasExistingHomePage) {
            foreach ($pages as $page) {
                if ('homepage' === $page['slug'] && ! PageRedirection::fromContent($page['redirectContent']) instanceof PageRedirection) {
                    $missingHomePage = true;

                    break;
                }
            }
        }

        // Changes to the published tree or its dependencies may leave old
        // aliases, feeds and pagers behind in a copy of the previous export.
        $planSignature = hash('sha256', 'published-aliases:'.serialize(array_map(
            static fn (array $page): array => [$page['slug'], null !== $page['holdPublicationAt'], $page['redirectContent'], $page['redirectFrom']],
            $pages,
        )));
        $brotliQuality = Configuration::brotliQuality($app);
        $reuseBrotli = $brotliQuality === $this->stateManager->getBrotliQuality($host);
        $incremental = $this->incremental && $reuseBrotli && ! $missingHomePage && is_dir($originalStaticDir)
            && $planSignature === $this->stateManager->getPagePlanSignature($host)
            && $sampledEpoch === $this->stateManager->getSweptEpoch($host);
        $tempDir = $originalStaticDir.'~';
        $filesystem->remove($tempDir);
        $filesystem->mkdir($tempDir);
        if ($incremental) {
            $this->logger->info('Incremental generation for '.$host);
            $this->seedIncrementalOutput($originalStaticDir, $tempDir, $filesystem);
        } elseif ($this->incremental) {
            $this->writeln('Building a fresh staging tree for '.$host.' (no compatible previous export)');
        }

        $app->setCustomProperty('static_dir', $tempDir);

        try {
            $this->setMissingStaticPages($missing);
            $this->runGenerators($app, $originalStaticDir, $incremental, $pages);
        } finally {
            $app->setCustomProperty('static_dir', $originalStaticDir);
            $this->setMissingStaticPages([]);
        }

        if (! $this->abortGeneration) {
            if (! $incremental) {
                $this->carryOverHeldPages($originalStaticDir, $tempDir, $app, $filesystem, $reuseBrotli);
            }

            if ($hasExistingHomePage && ! is_file($tempDir.'/index.html')) {
                $this->setError(\sprintf('Generated site for %s is missing index.html; keeping the last published site.', $host));
            }
        }

        if (! $this->abortGeneration) {
            $this->lintGeneratedOutput($tempDir);
        }

        if (! $this->abortGeneration) {
            $this->publishOutput($originalStaticDir, $tempDir, $backupDir, $filesystem);
            $this->stateManager->setLastGenerationTime($host);
            $this->stateManager->setSweptEpoch($app->getMainHost(), $sampledEpoch);
            $this->stateManager->setPagePlanSignature($host, $planSignature);
            $this->stateManager->setBrotliQuality($host, $brotliQuality);
            $this->stateManager->save();
        }

        $this->eventDispatcher->dispatch(
            new StaticPostGenerateEvent($app, $originalStaticDir, $this->incremental, \array_slice($this->errors, $errorOffset)),
        );

        $this->abortGeneration = false;
    }

    /** @param list<int> $ids */
    public function setMissingStaticPages(array $ids): void
    {
        $this->missingStaticPages = $ids;
        $renderManager = PageGenerator::getKernel()->getContainer()->get('doctrine.orm.entity_manager');
        $renderManager->getRepository(Page::class)->setMissingStaticPages($ids);
    }

    private function seedIncrementalOutput(string $original, string $staging, Filesystem $filesystem): void
    {
        // A reflink keeps unchanged files cheap and isolates generators that write in-place.
        // The staging directory is a sibling, so relative symlink targets stay valid.
        $copy = new Process(['cp', '-a', '--reflink=auto', '--', $original.'/.', $staging]);
        $copy->setTimeout(null);
        if (0 !== $copy->run()) {
            $filesystem->remove($staging);
            $filesystem->mirror($original, $staging);
        }
    }

    private function publishOutput(string $original, string $staging, string $backup, Filesystem $filesystem): void
    {
        $filesystem->remove($backup);
        if ($filesystem->exists($original)) {
            $filesystem->rename($original, $backup);
        }

        try {
            $filesystem->rename($staging, $original);
        } catch (Throwable $throwable) {
            if ($filesystem->exists($backup)) {
                $filesystem->rename($backup, $original);
            }

            throw $throwable;
        }

        $filesystem->remove($backup);
    }

    /**
     * Pages dated in the future are not published yet, so no generator sees them:
     * name them, or the build reads as complete while they are missing from it.
     */
    private function reportScheduledPages(string $host): void
    {
        /** @var Page[] $pages */
        $pages = $this->pageRepository
            ->getUnpublishedPageQueryBuilder($host, [['publishedAt', 'IS NOT', null]], ['publishedAt ASC'])
            ->getQuery()->getResult();

        foreach ($pages as $page) {
            \assert(null !== $page->publishedAt);
            $path = $host.'/'.$page->slug;
            $publishedAt = $this->editorialTimezone->format($page->publishedAt);
            $this->scheduledPages[] = ['page' => $path, 'publishedAt' => $publishedAt];
            $this->writeln(\sprintf('<comment>Scheduled</comment> %s (not generated before %s)', $path, $publishedAt));
        }
    }

    /**
     * Cache mode writes directly into public/cache/{host}/ — no temp dir, no atomic swap.
     * Operators run `pw:cache:clear` for a hard reset; per-page refreshes land in place.
     */
    private function generateHostInCacheMode(SiteConfig $app, int $errorOffset): void
    {
        $sampledEpoch = $this->getSampledRenderEpoch($app->getMainHost());
        $cacheDir = $this->getCacheDir($app);
        $app->setCustomProperty('static_dir', $cacheDir);

        new Filesystem()->mkdir($cacheDir);

        $this->eventDispatcher->dispatch(
            new StaticPreGenerateEvent($app, $cacheDir, $this->incremental),
        );

        $currentSlugs = $this->runGenerators($app, incremental: $this->incremental);

        if (! $this->abortGeneration) {
            // Cache mode always writes in place: deleted pages must be pruned
            // on every build, not just incremental ones.
            $this->pruneDeletedPages($app, $cacheDir, $currentSlugs);
            $this->stateManager->setLastGenerationTime($app->getMainHost());
            $this->stateManager->setSweptEpoch($app->getMainHost(), $sampledEpoch);
            $this->stateManager->setPagePlanSignature($app->getMainHost(), null);
            $this->stateManager->save();
        }

        $this->eventDispatcher->dispatch(
            new StaticPostGenerateEvent($app, $cacheDir, $this->incremental, \array_slice($this->errors, $errorOffset)),
        );

        $this->abortGeneration = false;
    }

    /**
     * Copy the previously generated files of each held page from a source dir
     * into a destination dir, so a rebuild keeps serving their published version
     * instead of dropping them (the generators skip held pages). Used by the full
     * (temp + swap) rebuild and by `pw:cache:clear` after wiping the cache dir.
     * Paginated feed pages keep only their primary files (extra pager files are
     * rebuilt on release).
     */
    public function carryOverHeldPages(string $originalStaticDir, string $tempDir, SiteConfig $app, Filesystem $filesystem, bool $reuseBrotli = true): void
    {
        if (! $filesystem->exists($originalStaticDir)) {
            return;
        }

        $suffixes = CompressionAlgorithm::fileSuffixes();
        if (! $reuseBrotli) {
            $suffixes = array_diff($suffixes, [CompressionAlgorithm::Brotli->getExtension()]);
        }

        $heldPages = $this->pageRepository->getPublishedPages($app->getMainHost(), [['holdPublicationAt', 'IS NOT', null]]);
        foreach ($heldPages as $page) {
            $relative = $this->staticRelativePathFor($page);
            $bases = [$relative];
            if (str_ends_with($relative, '.html')) {
                $bases[] = substr($relative, 0, -5).'.xml'; // children feed variant
            }

            foreach ($bases as $base) {
                foreach ($suffixes as $suffix) {
                    $source = PathGuard::joinUnder($originalStaticDir, $base.$suffix);
                    if ($filesystem->exists($source)) {
                        $filesystem->copy($source, PathGuard::joinUnder($tempDir, $base.$suffix), true);
                    }
                }
            }
        }
    }

    /** Mirrors PageGenerator::generateFilePath for the static-dir-relative path. */
    private function staticRelativePathFor(Page $page): string
    {
        return $this->staticRelativePathForSlug($page->slug);
    }

    /** @param string $slug the raw entity slug, as keyed in the generation state */
    private function staticRelativePathForSlug(string $slug): string
    {
        if ('homepage' === $slug || '' === $slug) {
            return 'index.html';
        }

        if (str_ends_with($slug, '.json') || str_ends_with($slug, '.xml')) {
            return $slug;
        }

        return $slug.'.html';
    }

    private function cleanupStaleTempDirs(string $staticDir, Filesystem $filesystem): void
    {
        foreach ([$staticDir.'~', $staticDir.'~~'] as $dir) {
            if ($filesystem->exists($dir) && is_dir($dir) && filemtime($dir) < time() - 3600) {
                $this->logger->info('Removing stale temp directory: '.$dir);
                $filesystem->remove($dir);
            }
        }
    }

    /**
     * @param list<StaticPageMetadata>|null $metadata
     *
     * @return string[] the published slugs of the host — the witness list for pruning
     */
    private function runGenerators(SiteConfig $app, ?string $previousStaticDir = null, bool $incremental = false, ?array $metadata = null): array
    {
        $host = $app->getMainHost();
        $cacheMode = self::isCacheMode($app);
        $generators = $cacheMode
            ? Configuration::DEFAULT_GENERATOR_CACHE
            : $app->getArray('static_generators');

        $slugs = null === $metadata ? $this->pageRepository->findPublishedSlugs($host) : array_column($metadata, 'slug');
        $maxWorkers = (int) $app->getStr('static_max_workers', '0');
        $workerCount = WorkerCountResolver::resolve($this->workers, \count($slugs), $maxWorkers);

        if (! $cacheMode) {
            $this->pruneDeletedPages($app, $app->getStr('static_dir'), $slugs);
        }

        foreach ($generators as $generator) {
            if (! \is_string($generator)) {
                throw new LogicException();
            }

            if (PagesGenerator::class === $generator && null !== $metadata) {
                $this->generatePlannedPages($app, $metadata, $workerCount, $maxWorkers, $previousStaticDir, $incremental);

                continue;
            }

            if (PagesGenerator::class === $generator && $workerCount > 1) {
                $this->generatePagesInParallel($app, $slugs, $workerCount, $previousStaticDir, $incremental);

                continue;
            }

            $generatorInstance = $this->getGenerator($generator);
            if ($generatorInstance instanceof PageGenerator) {
                $generatorInstance->setPreviousStaticDir($previousStaticDir);
            }

            if ($generatorInstance instanceof IncrementalGeneratorInterface) {
                $generatorInstance->setIncremental($incremental);
            }

            $generatorInstance->generate();
        }

        return $slugs;
    }

    /** @param list<StaticPageMetadata> $pages */
    private function generatePlannedPages(SiteConfig $app, array $pages, int $fullWorkers, int $maxWorkers, ?string $previousStaticDir, bool $incremental): void
    {
        $host = $app->getMainHost();
        $epoch = $this->getSampledRenderEpoch($host);
        $render = [];
        $redirects = [];
        foreach ($pages as $page) {
            $slug = $page['slug'];
            if (null !== $page['holdPublicationAt']) {
                $this->writeln(\sprintf('<comment>Held</comment> %s/%s (publication on hold)', $host, $slug ?: 'index'));

                continue;
            }

            $redirect = PageRedirection::fromContent($page['redirectContent']);
            if ($redirect instanceof PageRedirection) {
                $redirects[$slug] = $redirect;

                continue;
            }

            if ($incremental && ! $this->stateManager->needsRegeneration($host, $slug, DateTimeImmutable::createFromInterface($page['updatedAt']), $epoch)) {
                $this->writeln(\sprintf('<comment>Skipped</comment> %s/%s (unchanged)', $host, $slug ?: 'index'));

                continue;
            }

            $render[] = $slug;
        }

        $workers = $incremental ? WorkerCountResolver::resolve($this->workers, \count($render), $maxWorkers) : $fullWorkers;
        if ($workers > 1) {
            $this->generatePagesInParallel(
                $app,
                $render,
                $workers,
                $previousStaticDir,
                incremental: false,
                planned: true,
                partition: $incremental ? null : array_column($pages, 'slug'),
            );
        } elseif ([] !== $render) {
            /** @var PagesGenerator $generator */
            $generator = $this->getGenerator(PagesGenerator::class);
            $generator->setPreviousStaticDir($previousStaticDir);
            $generator->generateSelectedSlugs($render);
        }

        $publishedSlugs = array_fill_keys(array_column($pages, 'slug'), true);
        // Keep the precedence and bytes of the original full-corpus worker merge.
        // Render workers can now use a smaller, different partition.
        for ($worker = 0; $worker < $fullWorkers; ++$worker) {
            for ($index = $worker; isset($pages[$index]); $index += $fullWorkers) {
                $page = $pages[$index];
                $slug = $page['slug'];
                if (isset($redirects[$slug])) {
                    $this->redirectionManager->addDeclaration('homepage' === $slug ? '' : $slug, $redirects[$slug], []);

                    continue;
                }

                foreach ($this->stateManager->getPageRedirects($host, $slug) as [$from, $to, $code]) {
                    // A new page can reclaim an alias while its former owner is on hold.
                    $source = ltrim($from, '/');
                    if ($source !== $slug && isset($publishedSlugs[$source])) {
                        continue;
                    }

                    $this->redirectionManager->add($from, $to, $code);
                }
            }
        }
    }

    /**
     * Drop state and output of pages deleted or unpublished since the last run.
     * Pager files (`slug/2.html`) are left to the next full build: the pager
     * directory also holds child pages' output.
     *
     * @param string[] $currentSlugs
     */
    private function pruneDeletedPages(SiteConfig $app, string $staticDir, array $currentSlugs): void
    {
        $host = $app->getMainHost();
        foreach ($this->stateManager->cleanupDeletedPages($host, $currentSlugs) as $slug) {
            $this->removePageFiles($staticDir, $slug);
            $this->writeln(\sprintf('<comment>Removed</comment> %s/%s (no longer published)', $host, '' === $slug ? 'index' : $slug));
        }
    }

    private function removePageFiles(string $staticDir, string $slug): void
    {
        $filesystem = new Filesystem();
        $relativePath = $this->staticRelativePathForSlug($slug);
        $bases = [$relativePath];
        if (str_ends_with($relativePath, '.html')) {
            $bases[] = substr($relativePath, 0, -5).'.xml'; // children feed variant
        }

        foreach ($bases as $base) {
            foreach (CompressionAlgorithm::fileSuffixes() as $suffix) {
                $filesystem->remove(PathGuard::joinUnder($staticDir, $base.$suffix));
            }
        }
    }

    /**
     * @param string[]      $slugs
     * @param string[]|null $partition full builds preserve the original worker assignment
     */
    private function generatePagesInParallel(
        SiteConfig $app,
        array $slugs,
        int $workerCount,
        ?string $previousStaticDir,
        bool $incremental,
        bool $planned = false,
        ?array $partition = null,
    ): void {
        $host = $app->getMainHost();

        $this->writeln(\sprintf('<info>Generating %d pages with %d workers</info>', \count($slugs), $workerCount));

        $render = array_flip($slugs);
        $chunks = array_fill(0, $workerCount, []);
        foreach ($partition ?? $slugs as $i => $slug) {
            if (isset($render[$slug])) {
                $chunks[$i % $workerCount][] = $slug;
            }
        }

        // %pw.var_dir%, not projectDir/var: under ParaTest that is the per-worker dir, so
        // two suites building at once stop sharing the scratch below.
        $stateDir = $this->varDir;

        $processes = [];

        foreach ($chunks as $i => $chunk) {
            if ([] === $chunk) {
                continue;
            }

            // Host-keyed, not just indexed: two hosts generating at once both wrote
            // `.static-worker-0.json`, and each parent read back whichever worker
            // saved last.
            $workerScratch = $stateDir.'/.static-worker-'.$host.'-'.$i;
            $stateFile = $workerScratch.'.json';
            $redirectionsFile = $workerScratch.'-redirections.json';

            // No opcache flags. Workers used to be spawned with `opcache.enable=1
            // opcache.enable_cli=1 opcache.file_cache=<dir>` to keep compiled
            // scripts across their short lives (~-18% on a fresh pass), and that
            // combination kills them: `Worker N failed (exit 139: Segmentation
            // violation)` with no output, losing the build. It was reported first
            // on alt-php 8.4.3 and answered by giving each worker its own cache
            // directory; it came back on stock 8.4 and 8.5 with the directories
            // already unshared, so the sharing was never the whole of it. A build
            // that finishes beats a build that is 18% faster when it survives.
            $cmd = [
                'php',
                'bin/console', 'pw:static-worker', $host,
                '--slugs='.implode(',', $chunk),
                '--state-file='.$stateFile,
                '--redirections-file='.$redirectionsFile,
                '--static-dir='.$app->getStr('static_dir'),
                '--render-epoch='.$this->getSampledRenderEpoch($host),
                // Workers must run in the parent's environment: without this they
                // re-resolve APP_ENV from .env and would read another database.
                '--env='.$this->environment,
                '--no-debug',
            ];

            if ($incremental) {
                $cmd[] = '--incremental';
            }

            if ([] !== $this->missingStaticPages) {
                $cmd[] = '--missing-page-ids='.implode(',', $this->missingStaticPages);
            }

            if ($planned) {
                $cmd[] = '--planned';
            }

            if (null !== $previousStaticDir) {
                $cmd[] = '--previous-static-dir='.$previousStaticDir;
            }

            $process = new Process($cmd, $this->projectDir);
            $process->setTimeout(null);
            $process->start();
            $processes[$i] = ['process' => $process, 'stateFile' => $stateFile, 'redirectionsFile' => $redirectionsFile];
        }

        $this->waitForWorkers($processes);
    }

    /**
     * @param array<int, array{process: Process, stateFile: string, redirectionsFile: string}> $workers
     */
    private function waitForWorkers(array $workers): void
    {
        $running = true;

        while ($running) {
            $running = false;

            foreach ($workers as $i => $worker) {
                $process = $worker['process'];
                $running = $running || $process->isRunning();

                foreach ($this->outputLines($process->getIncrementalOutput()) as $line) {
                    $this->writeln(\sprintf('<comment>[W%d]</comment> %s', $i, $line));
                }

                // Warnings and fatals reach the parent only here: a worker that
                // dies mid-chunk, or survives while complaining, said it on stderr.
                foreach ($this->outputLines($process->getIncrementalErrorOutput()) as $line) {
                    $this->writeln(\sprintf('<comment>[W%d]</comment> <fg=red>%s</>', $i, $line));
                }
            }

            if ($running) {
                usleep(100_000);
            }
        }

        foreach ($workers as $i => $worker) {
            $process = $worker['process'];

            if (! $process->isSuccessful()) {
                // A worker killed by a signal — segfault, OOM killer — writes
                // nothing before dying, so the exit code is the whole diagnosis:
                // spell it out instead of reporting a bare number and no message.
                $errorOutput = trim($process->getErrorOutput());

                $this->setError(\sprintf(
                    'Worker %d failed (exit %d: %s): %s',
                    $i,
                    $process->getExitCode() ?? -1,
                    $process->getExitCodeText() ?? 'unknown',
                    '' === $errorOutput ? 'no error output' : $errorOutput,
                ));
            }

            $this->stateManager->mergeFromFile($worker['stateFile']);
            $this->redirectionManager->importFromFile($worker['redirectionsFile']);
        }
    }

    /** @return string[] */
    private function outputLines(string $output): array
    {
        return '' === $output ? [] : explode("\n", rtrim($output, "\n"));
    }

    /** See StaticOutputLinter — every configured host (aliases included) is a forbidden first path segment. */
    private function lintGeneratedOutput(string $dir): void
    {
        $hosts = array_merge(...array_map(
            static fn (SiteConfig $siteConfig): array => $siteConfig->hosts,
            array_values($this->apps->getAll()),
        ));

        foreach (StaticOutputLinter::lint($dir, $hosts) as $error) {
            $this->setError($error);
        }
    }

    private function getGenerator(string $name): GeneratorInterface
    {
        return $this->generatorBag->get($name)->setStaticAppGenerator($this);
    }

    public function setError(string $errorMessage): void
    {
        $this->errors[] = $errorMessage;
        $this->abortGeneration = true;
    }

    /**
     * @return array<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /** @return list<array{page: string, publishedAt: string}> */
    public function getScheduledPages(): array
    {
        return $this->scheduledPages;
    }

    public function getStateManager(): GenerationStateManager
    {
        return $this->stateManager;
    }
}
