<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator;

use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use FilesystemIterator;
use Iterator;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Pushword\Core\Cache\RenderEpoch;
use Pushword\Core\Entity\Page;
use Pushword\Core\Image\ImageCachePolicy;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Service\EditorialTimezone;
use Pushword\Core\Service\MediaCacheStorageAdapter;
use Pushword\Core\Site\SiteRegistry;
use Pushword\StaticGenerator\Event\StaticPostGenerateEvent;
use Pushword\StaticGenerator\Event\StaticPreGenerateEvent;
use Pushword\StaticGenerator\Generator\AbstractGenerator;
use Pushword\StaticGenerator\Generator\CaddyfileGenerator;
use Pushword\StaticGenerator\Generator\CNAMEGenerator;
use Pushword\StaticGenerator\Generator\CompressionAlgorithm;
use Pushword\StaticGenerator\Generator\Compressor;
use Pushword\StaticGenerator\Generator\CopierGenerator;
use Pushword\StaticGenerator\Generator\ErrorPageGenerator;
use Pushword\StaticGenerator\Generator\GeneratorInterface;
use Pushword\StaticGenerator\Generator\HtaccessGenerator;
use Pushword\StaticGenerator\Generator\HtmlMinification;
use Pushword\StaticGenerator\Generator\HtmlMinifier;
use Pushword\StaticGenerator\Generator\HtmlPublisher;
use Pushword\StaticGenerator\Generator\MediaGenerator;
use Pushword\StaticGenerator\Generator\PageGenerator;
use Pushword\StaticGenerator\Generator\PagesGenerator;
use Pushword\StaticGenerator\Generator\RedirectionHtmlGenerator;
use Pushword\StaticGenerator\Generator\RedirectionManager;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionProperty;
use SplFileInfo;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as ListenerDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\Process;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Group('integration')]
final class StaticGeneratorTest extends KernelTestCase
{
    private ?StaticAppGenerator $staticAppGenerator = null;

    private ?string $isolatedStaticDir = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Restore pristine DB: other tests in the same ParaTest worker may have
        // deleted fixture media, causing page rendering to fail on missing media.
        // The cache is a SQLite file, so on a server database this is a no-op and
        // this class runs on whatever the worker left behind — which is why the
        // pollution it shields against only ever turns the MariaDB and PostgreSQL
        // jobs red.
        $cacheFile = getenv('PUSHWORD_TEST_DB_CACHE_FILE');
        $dbUrl = getenv('PUSHWORD_TEST_DATABASE_URL');
        if (false !== $cacheFile && '' !== $cacheFile && false !== $dbUrl && str_starts_with($dbUrl, 'sqlite:') && file_exists($cacheFile)) {
            $dbPath = preg_replace('#^sqlite:///+#', '/', $dbUrl);
            if (null !== $dbPath && file_exists($dbPath)) {
                copy($cacheFile, $dbPath);
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Use a per-process temp dir to avoid cross-worker interference
        $this->isolatedStaticDir = sys_get_temp_dir().'/pushword-static-test-'.getmypid();
    }

    protected function tearDown(): void
    {
        if (null !== $this->isolatedStaticDir) {
            new Filesystem()->remove($this->isolatedStaticDir);
        }

        parent::tearDown();
    }

    private function overrideStaticDir(): void
    {
        $container = self::getContainer();
        $siteRegistry = $container->get(SiteRegistry::class);
        $siteConfig = $siteRegistry->switchSite('localhost.dev')->get();
        $siteConfig->setCustomProperty('static_dir', $this->isolatedStaticDir);
        // Force classic static mode (pushword.yaml sets `cache: static` for localhost.dev,
        // which would redirect output into the public cache dir instead of the static dir).
        $siteConfig->setCustomProperty('cache', 'none');

        // Clean up any leftover PID files in the per-worker var dir
        $varDir = (string) getenv('PUSHWORD_TEST_VAR_DIR');
        if ('' !== $varDir) {
            new Filesystem()->remove(glob($varDir.'/static-generator*.pid') ?: []);
        }
    }

    private function getStaticDir(): string
    {
        return $this->isolatedStaticDir ?? throw new LogicException('isolatedStaticDir not set');
    }

    private function getStateFilePath(): string
    {
        // Mirror GenerationStateManager::getStateFilePath(): tests isolate the
        // state file per ParaTest worker via PUSHWORD_TEST_VAR_DIR.
        $testVarDir = getenv('PUSHWORD_TEST_VAR_DIR');
        if (false !== $testVarDir && '' !== $testVarDir) {
            return $testVarDir.'/.static-generation-state.json';
        }

        return self::getContainer()->getParameter('kernel.project_dir').'/var/.static-generation-state.json';
    }

    public function testStandaloneExportRejectsOnDemandImagesBeforeWritingOutput(): void
    {
        self::bootKernel();
        self::getContainer()->set(ImageCachePolicy::class, new ImageCachePolicy(true, 0, $this->getStaticDir(), [], new LockFactory(new FlockStore())));
        $this->overrideStaticDir();

        try {
            self::getContainer()->get(StaticAppGenerator::class)->generate('localhost.dev');
            self::fail('An export with evictable images cannot be standalone.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('Standalone static exports require image_cache_on_demand: false', $logicException->getMessage());
            self::assertDirectoryDoesNotExist($this->getStaticDir());
        }
    }

    public function testHtmlCacheSupportsOnDemandImages(): void
    {
        self::bootKernel();
        self::getContainer()->set(ImageCachePolicy::class, new ImageCachePolicy(true, 0, $this->getStaticDir(), [], new LockFactory(new FlockStore())));
        $app = self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev')->get();
        $app->setCustomProperty('cache', 'static');

        $generator = self::getContainer()->get(StaticAppGenerator::class);
        $generator->generatePage('localhost.dev', 'homepage');

        self::assertFileExists($generator->getCacheDir($app).'/index.html');
    }

    public function testStaticCommand(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $application = new Application(self::$kernel); // @phpstan-ignore-line

        $command = $application->find('pw:static');
        $commandTester = new CommandTester($command);

        // No --workers: the one test that runs the command exactly as a user does, so the
        // default fan-out (WorkerCountResolver::resolve(0, …)) is exercised end to end.
        // Everywhere else in this class asks for a worker count explicitly — auto resolves
        // to one subprocess per page, and 16 kernel boots per generation cost more CPU than
        // the rest of the class put together.
        $commandTester->execute(['host' => 'localhost.dev', '--format' => 'text']);

        // the output of the command in the console
        $output = $commandTester->getDisplay();
        self::assertStringContainsString('success', $output, 'Static generation failed. Output: '.$output);
        self::assertStringNotContainsString('<error>', $output, 'Static generation had errors. Output: '.$output);

        $staticDir = $this->getStaticDir();
        self::assertFileExists($staticDir.'/.htaccess');
        self::assertFileExists($staticDir.'/.Caddyfile');
        self::assertFileExists($staticDir.'/index.html');
        self::assertFileExists($staticDir.'/index.html.zst');
        self::assertFileExists($staticDir.'/index.html.br');
        self::assertFileExists($staticDir.'/index.html.gz');
        self::assertFileExists($staticDir.'/robots.txt');
        self::assertFileExists($staticDir.'/favicon.ico');
    }

    public function testStaticCommandAgentOutputIsJson(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $application = new Application(self::$kernel); // @phpstan-ignore-line

        $command = $application->find('pw:static');
        $commandTester = new CommandTester($command);

        $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'agent']);

        $output = trim($commandTester->getDisplay());

        // No human noise leaks into agent output.
        self::assertStringNotContainsString('PID', $output);
        self::assertStringNotContainsString('peak memory', $output);
        self::assertStringNotContainsString('success', $output);

        $decoded = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('pw:static', $decoded['tool']);
        self::assertContains($decoded['result'], ['passed', 'failed']);
        self::assertArrayHasKey('errors_count', $decoded);
        self::assertArrayHasKey('errors', $decoded);
        self::assertArrayHasKey('duration_ms', $decoded);
        self::assertArrayNotHasKey('scheduled', $decoded, 'nothing is scheduled on the fixture host');
    }

    public function testStaticCommandNamesTheScheduledPagesItSkips(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $scheduled = $this->makeProbePage('scheduled-probe');
        $scheduled->publishedAt = new DateTime('2099-01-01 10:00:00');
        // Unpublished too, but with no date to announce.
        $draft = $this->makeProbePage('scheduled-draft-probe');
        $draft->publishedAt = null;

        $em->persist($scheduled);
        $em->persist($draft);
        $em->flush();

        try {
            $commandTester = $this->rebootStaticCommandTester();
            $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);

            self::assertSame(0, $commandTester->getStatusCode(), $commandTester->getDisplay());
            self::assertStringContainsString(
                'Scheduled localhost.dev/scheduled-probe (not generated before 2099-01-01 10:00+00:00)',
                $commandTester->getDisplay(),
            );
            self::assertFileDoesNotExist($this->getStaticDir().'/scheduled-probe.html');
            self::assertStringNotContainsString('scheduled-draft-probe', $commandTester->getDisplay(), 'a draft is not scheduled');

            $commandTester = $this->rebootStaticCommandTester();
            $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'agent']);

            $decoded = json_decode(trim($commandTester->getDisplay()), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertIsArray($decoded['scheduled']);
            self::assertContains(['page' => 'localhost.dev/scheduled-probe', 'publishedAt' => '2099-01-01 10:00+00:00'], $decoded['scheduled']);
        } finally {
            $resetEm = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $pageRepository = self::getContainer()->get(PageRepository::class);
            foreach (['scheduled-probe', 'scheduled-draft-probe'] as $slug) {
                $planted = $pageRepository->findOneBy(['host' => 'localhost.dev', 'slug' => $slug]);
                if (null !== $planted) {
                    $resetEm->remove($planted);
                }
            }

            $resetEm->flush();
        }
    }

    #[DataProvider('fullBuildWorkerCounts')]
    public function testFullBuildReusesCompressedFilesOnlyForIdenticalRenderedPages(int $workers): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $tester = new CommandTester(new Application(self::$kernel)->find('pw:static')); // @phpstan-ignore-line
        $arguments = ['host' => 'localhost.dev', '--workers' => $workers, '--format' => 'text'];
        self::assertSame(0, $tester->execute($arguments), $tester->getDisplay());

        $index = $this->getStaticDir().'/index.html';
        $originalHtml = file_get_contents($index);
        self::assertNotFalse($originalHtml);
        $previousGzip = gzencode($originalHtml, 0);
        self::assertNotFalse($previousGzip);
        self::assertNotSame(CompressionAlgorithm::Gzip->nativeCompress($originalHtml), $previousGzip);
        file_put_contents($index.'.gz', $previousGzip);

        $tester = $this->rebootStaticCommandTester();
        self::assertSame(0, $tester->execute($arguments), $tester->getDisplay());
        self::assertSame($originalHtml, file_get_contents($index));
        self::assertSame($previousGzip, file_get_contents($index.'.gz'), 'A full atomic rebuild must reuse the previous matching sidecar.');
        self::assertDirectoryDoesNotExist($this->getStaticDir().'~');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $page = $em->getRepository(Page::class)->findOneBy(['host' => 'localhost.dev', 'slug' => 'homepage']);
        self::assertNotNull($page);
        $originalContent = $page->mainContent;

        try {
            $page->mainContent .= "\n\nFresh content after the compression reuse test.";
            $em->flush();
            $tester = $this->rebootStaticCommandTester();
            self::assertSame(0, $tester->execute($arguments), $tester->getDisplay());
            $changedHtml = file_get_contents($index);
            self::assertNotFalse($changedHtml);
            self::assertStringContainsString('Fresh content after the compression reuse test.', $changedHtml);
            $changedGzip = file_get_contents($index.'.gz');
            self::assertNotFalse($changedGzip);
            self::assertNotSame($previousGzip, $changedGzip);
            self::assertSame($changedHtml, gzdecode($changedGzip));
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $page = $em->getRepository(Page::class)->findOneBy(['host' => 'localhost.dev', 'slug' => 'homepage']);
            self::assertNotNull($page);
            $page->mainContent = $originalContent;
            $em->flush();
        }
    }

    public function testNewBrotliDefaultRebuildsExistingSidecars(): void
    {
        $tester = $this->rebootStaticCommandTester();
        self::getContainer()->get(SiteRegistry::class)->get('localhost.dev')->setCustomProperty('static_brotli_quality', 10);
        $arguments = ['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text'];
        self::assertSame(0, $tester->execute($arguments), $tester->getDisplay());
        self::assertSame(10, self::getContainer()->get(GenerationStateManager::class)->getBrotliQuality('localhost.dev'));

        $index = $this->getStaticDir().'/index.html';
        $html = file_get_contents($index);
        self::assertIsString($html);
        $previousGzip = gzencode($html, 0);
        self::assertIsString($previousGzip);
        file_put_contents($index.'.gz', $previousGzip);
        file_put_contents($index.'.br', 'previous Brotli sidecar');

        $tester = $this->rebootStaticCommandTester();
        self::assertSame(0, $tester->execute($arguments + ['--incremental' => true]), $tester->getDisplay());
        self::assertStringContainsString('Building a fresh staging tree', $tester->getDisplay());
        self::assertSame(7, self::getContainer()->get(GenerationStateManager::class)->getBrotliQuality('localhost.dev'));
        self::assertSame($html, file_get_contents($index));
        self::assertSame($previousGzip, file_get_contents($index.'.gz'));

        if (\in_array(CompressionAlgorithm::Brotli, new Compressor()->availableCompressors, true)) {
            $expected = \function_exists('brotli_compress')
                ? brotli_compress($html, 7)
                : new Process(['brotli', '--quality=7', '--stdout', '--', $index])->mustRun()->getOutput();
            self::assertSame($expected, file_get_contents($index.'.br'));
        } else {
            self::assertFileDoesNotExist($index.'.br');
        }
    }

    /** @return iterable<string, array{int}> */
    public static function fullBuildWorkerCounts(): iterable
    {
        yield 'sequential' => [1];
        yield 'parallel' => [2];
    }

    public function testIncrementalGeneration(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $application = new Application(self::$kernel); // @phpstan-ignore-line
        $staticDir = $this->getStaticDir();
        $stateFile = $this->getStateFilePath();

        $command = $application->find('pw:static');
        $commandTester = new CommandTester($command);

        // First full generation
        $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);

        $output = $commandTester->getDisplay();
        self::assertStringContainsString('success', $output);
        self::assertStringNotContainsString('incremental', $output);

        // State file should be created
        self::assertFileExists($stateFile);
        $stateContent = file_get_contents($stateFile);
        self::assertNotFalse($stateContent);
        self::assertStringContainsString('localhost.dev', $stateContent);

        // Get modification time of index.html
        $indexFile = $staticDir.'/index.html';
        self::assertFileExists($indexFile);
        // Set file mtime ahead so any regeneration produces a different (current-time) mtime
        touch($indexFile, time() + 2);
        clearstatcache();
        $originalMtime = filemtime($indexFile);

        // Reboot the kernel so the incremental run starts from a clean container,
        // exactly like the separate `pw:static --incremental` process it simulates.
        // Without this, transient render state cached on shared entities (e.g. a
        // Media's soft alt set while rendering another page) leaks from the full run
        // into the incremental render and produces non-deterministic HTML.
        $commandTester = $this->rebootStaticCommandTester();

        // Second generation with incremental flag
        $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--incremental' => true, '--format' => 'text']);

        $output = $commandTester->getDisplay();
        self::assertStringContainsString('success', $output);
        self::assertStringContainsString('incremental mode', $output);

        // Index.html should NOT be regenerated (same mtime since page unchanged)
        clearstatcache();
        $newMtime = filemtime($indexFile);
        self::assertSame($originalMtime, $newMtime, 'File should not be regenerated in incremental mode when unchanged');

        new Filesystem()->remove($indexFile);
        $commandTester = $this->rebootStaticCommandTester();
        $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--incremental' => true, '--format' => 'text']);
        self::assertSame(0, $commandTester->getStatusCode(), $commandTester->getDisplay());
        self::assertFileExists($indexFile, 'a previous export missing its expected homepage must be rebuilt');

        $orphan = $staticDir.'/former-pager/2.html';
        new Filesystem()->dumpFile($orphan, '<p>Outdated output</p>');
        self::getContainer()->get(RenderEpoch::class)->bump('localhost.dev');
        $commandTester = $this->rebootStaticCommandTester();
        $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--incremental' => true, '--format' => 'text']);
        self::assertSame(0, $commandTester->getStatusCode(), $commandTester->getDisplay());
        self::assertFileDoesNotExist($orphan, 'an epoch change must start with an empty staging directory');
    }

    public function testIncrementalValidationKeepsPublishedOutputAndStateAndCanRetry(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $staticDir = $this->getStaticDir();
        $filesystem = new Filesystem();
        $options = ['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text'];

        $tester = $this->rebootStaticCommandTester();
        self::assertSame(0, $tester->execute($options), $tester->getDisplay());
        $stateManager = self::getContainer()->get(GenerationStateManager::class);
        $stateManager->setLastGenerationTime('localhost.dev', new DateTimeImmutable('2000-01-01'));
        $stateManager->save();

        $state = file_get_contents($this->getStateFilePath());
        $index = file_get_contents($staticDir.'/index.html');

        $filesystem->dumpFile($staticDir.'/retained.html', '<a href="/localhost.dev/installation">Retained link</a>');
        $filesystem->symlink('index.html', $staticDir.'/index-link');

        $tester = $this->rebootStaticCommandTester();
        $dispatcher = self::getContainer()->get(ListenerDispatcher::class);
        $post = null;
        $dispatcher->addListener(StaticPostGenerateEvent::class, static function (StaticPostGenerateEvent $event) use (&$post): void {
            $post = $event;
        });
        $options['--incremental'] = true;

        self::assertSame(1, $tester->execute($options), $tester->getDisplay());
        self::assertStringContainsString('Host-prefixed internal link', $tester->getDisplay());
        self::assertInstanceOf(StaticPostGenerateEvent::class, $post);
        self::assertSame($staticDir, $post->staticDir);
        self::assertCount(1, $post->errors);
        self::assertFileExists($staticDir.'~/retained.html', 'validation must inspect the retained file in staging');
        self::assertSame($state, file_get_contents($this->getStateFilePath()));
        self::assertSame($index, file_get_contents($staticDir.'/index.html'));

        $filesystem->remove($staticDir.'/retained.html');
        $filesystem->rename($staticDir, $staticDir.'~~');

        $tester = $this->rebootStaticCommandTester();
        self::assertSame(0, $tester->execute($options), $tester->getDisplay());
        self::assertSame('index.html', readlink($staticDir.'/index-link'));
        self::assertSame($index, file_get_contents($staticDir.'/index.html'));
        self::assertNotSame($state, file_get_contents($this->getStateFilePath()));
        self::assertFileDoesNotExist($staticDir.'~~');
    }

    /**
     * Reboot the kernel and return a fresh CommandTester for `pw:static`, keeping
     * the per-process static dir override in place. Used by incremental tests so
     * the second run mirrors a real, separate command invocation rather than
     * reusing the first run's in-memory container state.
     */
    private function rebootStaticCommandTester(): CommandTester
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->overrideStaticDir();

        $application = new Application(self::$kernel); // @phpstan-ignore-line

        return new CommandTester($application->find('pw:static'));
    }

    public function testIncrementalRegeneratesParentFeedWhenScheduledChildBecomesPublished(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $staticDir = $this->getStaticDir();

        $parent = $this->makeProbePage('incremental-scheduled-parent');
        $existing = $this->makeProbePage('incremental-scheduled-existing');
        $existing->parentPage = $parent;

        $scheduled = $this->makeProbePage('incremental-scheduled-new');
        $scheduled->parentPage = $parent;
        $scheduled->publishedAt = new DateTime('+1 day');

        foreach ([$parent, $existing, $scheduled] as $page) {
            $em->persist($page);
        }
        $em->flush();

        try {
            $options = ['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text'];
            $tester = $this->rebootStaticCommandTester();
            self::assertSame(0, $tester->execute($options), $tester->getDisplay());

            $feed = $staticDir.'/incremental-scheduled-parent.xml';
            $scheduledOutput = $staticDir.'/incremental-scheduled-new.html';
            self::assertFileExists($feed);
            $initialFeed = (string) file_get_contents($feed);
            self::assertStringContainsString('/incremental-scheduled-existing', $initialFeed);
            self::assertStringNotContainsString('/incremental-scheduled-new', $initialFeed);
            self::assertFileDoesNotExist($scheduledOutput);

            // Simulate the deadline passing without an ORM write or an epoch bump.
            $epoch = self::getContainer()->get(RenderEpoch::class)->get('localhost.dev');
            self::getContainer()->get(EntityManagerInterface::class)->getConnection()->update(
                'page',
                ['published_at' => new DateTime('-1 minute')->format('Y-m-d H:i:s')],
                ['id' => $scheduled->id],
            );

            $tester = $this->rebootStaticCommandTester();
            self::assertSame($epoch, self::getContainer()->get(RenderEpoch::class)->get('localhost.dev'));
            $options['--incremental'] = true;
            self::assertSame(0, $tester->execute($options), $tester->getDisplay());
            self::assertFileExists($scheduledOutput);
            self::assertStringContainsString('/incremental-scheduled-new', (string) file_get_contents($feed));

            $tester = $this->rebootStaticCommandTester();
            self::assertSame(0, $tester->execute($options), $tester->getDisplay());
            self::assertStringContainsString('Skipped localhost.dev/incremental-scheduled-parent (unchanged)', $tester->getDisplay());
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            foreach ([$scheduled, $existing, $parent] as $page) {
                $stored = $em->find(Page::class, $page->id);
                if ($stored instanceof Page) {
                    $em->remove($stored);
                }
            }
            $em->flush();
        }
    }

    public function testIncrementalPrunesDeletedAndUnpublishedPages(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $staticDir = $this->getStaticDir();

        $doomed = $this->makeProbePage('prune-deleted-probe');
        $retired = $this->makeProbePage('prune-unpublished-probe');
        $em->persist($doomed);
        $em->persist($retired);
        $em->flush();

        try {
            // Workers=1 keeps the build in-process so it reads the just-committed
            // rows deterministically (see testHeldPageKeepsPublishedVersionAcrossFullRebuild).
            $commandTester = new CommandTester(new Application(self::$kernel)->find('pw:static')); // @phpstan-ignore-line
            $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);

            self::assertFileExists($staticDir.'/prune-deleted-probe.html');
            self::assertFileExists($staticDir.'/prune-deleted-probe.html.gz');
            self::assertFileExists($staticDir.'/prune-unpublished-probe.html');
            new Filesystem()->dumpFile($staticDir.'/prune-unpublished-probe/2.html', '<p>Old paginator</p>');

            $em->remove($doomed);
            $retired->publishedAt = null;
            $em->flush();

            $commandTester = $this->rebootStaticCommandTester();
            $commandTester->execute(['host' => 'localhost.dev', '--incremental' => true, '--workers' => 1, '--format' => 'text']);

            $output = $commandTester->getDisplay();
            self::assertStringContainsString('Removed localhost.dev/prune-deleted-probe', $output);
            self::assertStringContainsString('Removed localhost.dev/prune-unpublished-probe', $output);

            // A changed published list invalidates the incremental plan, including
            // old output such as pager files that has no direct page-state entry.
            self::assertFileDoesNotExist($staticDir.'/prune-deleted-probe.html');
            self::assertFileDoesNotExist($staticDir.'/prune-deleted-probe.html.gz');
            self::assertFileDoesNotExist($staticDir.'/prune-unpublished-probe.html');
            self::assertFileDoesNotExist($staticDir.'/prune-unpublished-probe/2.html');
            self::assertFileExists($staticDir.'/index.html');
        } finally {
            // Restore pristine state for the shared worker DB.
            $resetEm = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $pageRepository = self::getContainer()->get(PageRepository::class);
            foreach (['prune-deleted-probe', 'prune-unpublished-probe'] as $slug) {
                $leftover = $pageRepository->findOneBy(['host' => 'localhost.dev', 'slug' => $slug]);
                if (null !== $leftover) {
                    $resetEm->remove($leftover);
                }
            }

            $resetEm->flush();
        }
    }

    private function makeProbePage(string $slug): Page
    {
        $page = new Page();
        $page->host = 'localhost.dev';
        $page->slug = $slug;
        $page->title = 'Prune probe '.$slug;
        $page->h1 = 'Prune probe';
        $page->mainContent = 'Content destined for pruning.';
        $page->publishedAt = new DateTime('-1 hour');

        return $page;
    }

    public function testHeldPagesKeepPublishedAliasesAndOnlyExportedTargetsAppearInLists(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $shown = $this->makeProbePage('hold-visible');
        $shown->publishedAt = new DateTime('-1 second');
        // Aliases are sorted by path. The reclaimed one must precede the alias we still publish.
        $shown->redirectFrom = ['hold-claimed' => 301, 'hold-old-path' => 308];
        $listing = $this->makeProbePage('hold-list');
        $listing->mainContent = '{{ pages_list("slug:hold-visible OR slug:hold-missing", 1) }}';
        $missing = $this->makeProbePage('hold-missing');
        $missing->publishedAt = new DateTime();
        $missing->setHoldPublication(true);
        $missing->redirectFrom = ['hold-unpublished' => 301];
        $missing->parentPage = $listing;
        $shown->parentPage = $listing;
        $listing->addTranslation($missing);
        $reclaimed = $this->makeProbePage('hold-claimed');
        foreach ([$shown, $listing, $missing] as $page) {
            $page->locale = 'en';
            $em->persist($page);
        }
        $em->flush();

        try {
            $dir = $this->getStaticDir();
            $options = ['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text'];
            $tester = $this->rebootStaticCommandTester();
            self::assertSame(0, $tester->execute($options), $tester->getDisplay());
            self::assertFileExists($dir.'/hold-visible.html');
            self::assertStringContainsString('hold-old-path', (string) file_get_contents($dir.'/.Caddyfile'));

            $em = self::getContainer()->get(EntityManagerInterface::class);
            $held = $em->find(Page::class, $shown->id);
            self::assertInstanceOf(Page::class, $held);
            $held->setHoldPublication(true);
            $held->redirectFrom = ['hold-edited-path' => 301];
            $em->persist($reclaimed);
            $em->flush();

            foreach ([false, true] as $incremental) {
                $options['--workers'] = 2;
                $tester = $this->rebootStaticCommandTester();
                self::assertSame(0, $tester->execute($options + ['--incremental' => $incremental]), $tester->getDisplay());
                self::assertFileDoesNotExist($dir.'/hold-missing.html');
                self::assertFileExists($dir.'/hold-claimed.html');
                foreach (['.Caddyfile', '.htaccess'] as $file) {
                    $rules = (string) file_get_contents($dir.'/'.$file);
                    self::assertStringContainsString('hold-old-path', $rules);
                    self::assertStringNotContainsString('hold-edited-path', $rules);
                    self::assertStringNotContainsString('hold-claimed', $rules);
                    self::assertStringNotContainsString('hold-unpublished', $rules);
                }

                foreach (['hold-list.html', 'hold-list.xml', 'sitemap.xml', 'feed.xml'] as $file) {
                    $html = (string) file_get_contents($dir.'/'.$file);
                    self::assertStringNotContainsString('hold-missing', $html, $file);
                    self::assertStringContainsString('hold-visible', $html, $file);
                }
            }
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            foreach ([$missing, $shown, $listing, $reclaimed] as $page) {
                if (null === $page->id) {
                    continue;
                }

                $stored = $em->find(Page::class, $page->id);
                if ($stored instanceof Page) {
                    $em->remove($stored);
                }
            }
            $em->flush();
        }
    }

    public function testHeldPageKeepsPublishedVersionAcrossFullRebuild(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $container = self::getContainer();
        $pageRepository = $container->get(PageRepository::class);
        $em = $container->get('doctrine.orm.default_entity_manager');

        $application = new Application(self::$kernel); // @phpstan-ignore-line
        $staticDir = $this->getStaticDir();
        $commandTester = new CommandTester($application->find('pw:static'));

        // First full generation produces index.html for the homepage.
        $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1]);

        $indexFile = $staticDir.'/index.html';
        self::assertFileExists($indexFile);
        $publishedContent = (string) file_get_contents($indexFile);
        file_put_contents($indexFile.'.br', 'previous Brotli sidecar');

        $homepage = $pageRepository->findOneBy(['host' => 'localhost.dev', 'slug' => 'homepage']);
        self::assertNotNull($homepage);
        $originalH1 = $homepage->h1;

        try {
            // Edit the page AND hold it: the live DB changes but production must
            // keep serving the previously published version across a full rebuild.
            $homepage->setHoldPublication(true);
            $homepage->h1 = 'Held edit '.uniqid();
            $em->flush();

            $commandTester = $this->rebootStaticCommandTester();
            // workers=1 keeps the rebuild in-process, so the held check reads this
            // test's just-committed holdPublicationAt directly. With parallel workers
            // the check runs in freshly-spawned child processes whose DB read can race
            // the commit under load, intermittently missing the hold and regenerating
            // the page. That race is a test-harness timing artefact — production commits
            // content long before pw:static runs — so it must not gate the carry-over
            // behaviour under test here. Parallel generation mechanics are exercised by
            // the testParallelGeneration* tests; the worker's held-skip (generateSlugs)
            // mirrors the in-process guard this test drives.
            $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);

            // The generators write no index.html for a held homepage: the
            // missing-homepage guard must see the carried-over copy, not fail.
            self::assertSame(0, $commandTester->getStatusCode(), $commandTester->getDisplay());
            self::assertStringContainsString('Held', $commandTester->getDisplay());

            clearstatcache();
            self::assertFileExists($indexFile, 'Held page must survive a full (temp + swap) rebuild');
            self::assertFileExists($indexFile.'.gz', 'Held page compressed sidecars must be carried over');
            self::assertSame('previous Brotli sidecar', file_get_contents($indexFile.'.br'));
            self::assertSame(
                $publishedContent,
                (string) file_get_contents($indexFile),
                'Held page must keep serving its previously published version',
            );

            $commandTester = $this->rebootStaticCommandTester();
            self::getContainer()->get(SiteRegistry::class)->get('localhost.dev')->setCustomProperty('static_brotli_quality', 10);
            self::assertSame(0, $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']), $commandTester->getDisplay());
            self::assertFileDoesNotExist($indexFile.'.br');
            self::assertFileExists($indexFile.'.gz');
            self::assertSame($publishedContent, file_get_contents($indexFile));

            // The carried-over files become part of the candidate tree, so they
            // must be linted before that tree replaces the published one.
            $invalidContent = "<!DOCTYPE html><html><body>caf\xA9</body></html>";
            file_put_contents($indexFile, $invalidContent);
            $commandTester = $this->rebootStaticCommandTester();
            $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);

            self::assertSame(1, $commandTester->getStatusCode());
            self::assertStringContainsString('Invalid UTF-8 in index.html', $commandTester->getDisplay());
            self::assertSame($invalidContent, file_get_contents($indexFile), 'a rejected candidate tree must never be swapped in');
        } finally {
            new Filesystem()->remove($staticDir.'~');

            // Restore pristine state for the shared worker DB.
            $resetEm = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $reloaded = self::getContainer()->get(PageRepository::class)
                ->findOneBy(['host' => 'localhost.dev', 'slug' => 'homepage']);
            if (null !== $reloaded) {
                $reloaded->setHoldPublication(false);
                $reloaded->h1 = $originalH1;
                $resetEm->flush();
            }
        }
    }

    public function testGenerationStateManager(): void
    {
        // Use isolated temp dir for state file. Unset PUSHWORD_TEST_VAR_DIR so
        // GenerationStateManager honours the constructor projectDir under test
        // (it otherwise redirects the state file to the per-worker var dir).
        $previousVarDir = getenv('PUSHWORD_TEST_VAR_DIR');
        putenv('PUSHWORD_TEST_VAR_DIR');

        $tempDir = sys_get_temp_dir().'/pushword-state-test-'.getmypid();
        new Filesystem()->mkdir($tempDir.'/var');
        $stateFile = $tempDir.'/var/.static-generation-state.json';

        try {
            $stateManager = new GenerationStateManager($tempDir);

            // Initially no state
            self::assertFalse($stateManager->hasState('test.host'));
            self::assertNull($stateManager->getLastGenerationTime('test.host'));

            // Set generation time
            $now = new DateTimeImmutable();
            $stateManager->setLastGenerationTime('test.host', $now);
            $stateManager->save();

            // Verify state file created
            self::assertFileExists($stateFile);

            // Create new instance to verify persistence
            $stateManager2 = new GenerationStateManager($tempDir);
            self::assertTrue($stateManager2->hasState('test.host'));
            self::assertNotNull($stateManager2->getLastGenerationTime('test.host'));
            self::assertSame(10, $stateManager2->getBrotliQuality('test.host'));

            // Test page state
            $pageUpdatedAt = new DateTimeImmutable('2024-01-15 10:00:00');
            $redirects = [['/test-page', '/one', 301], ['/test-page/2', '/two', 302]];
            $stateManager2->setPageState('test.host', 'test-page', $pageUpdatedAt, 'epoch-1', $redirects);
            $stateManager2->setPagePlanSignature('test.host', 'published-plan');
            $stateManager2->save();
            $stateManager2->reload();
            self::assertSame($redirects, $stateManager2->getPageRedirects('test.host', 'test-page'));
            self::assertSame([], $stateManager2->getPageRedirects('test.host', 'missing-page'));
            self::assertSame('published-plan', $stateManager2->getPagePlanSignature('test.host'));

            // Verify page doesn't need regeneration with same timestamp and epoch
            self::assertFalse($stateManager2->needsRegeneration('test.host', 'test-page', $pageUpdatedAt, 'epoch-1'));

            // Verify page needs regeneration with different timestamp
            $newUpdatedAt = new DateTimeImmutable('2024-01-16 10:00:00');
            self::assertTrue($stateManager2->needsRegeneration('test.host', 'test-page', $newUpdatedAt, 'epoch-1'));

            // A bumped epoch makes the page stale even with an unchanged timestamp
            self::assertTrue($stateManager2->needsRegeneration('test.host', 'test-page', $pageUpdatedAt, 'epoch-2'));

            // Swept epoch is the sampled value recorded on success, absent until then
            self::assertNull($stateManager2->getSweptEpoch('test.host'));
            $stateManager2->setSweptEpoch('test.host', 'epoch-1');
            $stateManager2->save();
            self::assertSame('epoch-1', new GenerationStateManager($tempDir)->getSweptEpoch('test.host'));
        } finally {
            new Filesystem()->remove($tempDir);
            putenv(false === $previousVarDir ? 'PUSHWORD_TEST_VAR_DIR' : 'PUSHWORD_TEST_VAR_DIR='.$previousVarDir);
        }
    }

    private function getStaticAppGenerator(): StaticAppGenerator
    {
        if ($this->staticAppGenerator instanceof StaticAppGenerator) {
            return $this->staticAppGenerator;
        }

        $generatorBag = $this->getGeneratorBag();

        $container = self::getContainer();
        $logger = $container->get(LoggerInterface::class);

        $projectDir = self::getContainer()->getParameter('kernel.project_dir');

        return $this->staticAppGenerator = new StaticAppGenerator(
            self::getContainer()->get(SiteRegistry::class),
            $generatorBag,
            $generatorBag->get(RedirectionManager::class), // @phpstan-ignore-line
            $logger,
            new GenerationStateManager($projectDir),
            self::getContainer()->get(RenderEpoch::class),
            self::getContainer()->get(EventDispatcherInterface::class),
            self::getContainer()->get(PageRepository::class),
            new EditorialTimezone(),
            $projectDir,
            self::getContainer()->getParameter('kernel.environment'),
            self::getContainer()->getParameter('pw.var_dir'),
        );
    }

    public function testIt(): void
    {
        $generator = $this->getStaticAppGenerator();
        $this->overrideStaticDir();

        $generator->generate('localhost.dev');

        $staticDir = $this->getStaticDir();
        self::assertFileExists($staticDir);

        // A static host never proxies /admin, so exported HTML must not embed the
        // admin-toolbar live block: with a pw_auth cookie it would dead-POST the
        // unreachable fragment endpoint on every page view (page_default.html.twig
        // skips the admin_buttons block when isStatic is true).
        $indexFile = $staticDir.'/index.html';
        self::assertFileExists($indexFile);
        self::assertStringNotContainsString(
            'admin/fragment/page-buttons',
            (string) file_get_contents($indexFile),
        );
    }

    /**
     * A build writes no media, so it must not advance the media version: a bump
     * here invalidates every image-bearing markdown fragment on every build.
     * Media writes bump the version themselves (MediaCacheInvalidationListener).
     */
    public function testBuildLeavesTheMediaVersionUntouched(): void
    {
        $generator = $this->getStaticAppGenerator();
        $this->overrideStaticDir();

        $mediaRepository = AbstractGenerator::getKernel()->getContainer()->get(MediaRepository::class);
        $readVersion = new ReflectionMethod(MediaRepository::class, 'readVersion');
        $before = $readVersion->invoke($mediaRepository);

        $generator->generate('localhost.dev');

        self::assertSame($before, $readVersion->invoke($mediaRepository));
    }

    private function getGenerator(string $name): GeneratorInterface
    {
        return $this->getGeneratorBag()->get($name)->setStaticAppGenerator($this->getStaticAppGenerator());
    }

    public function testGenerateHtaccess(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $generator = $this->getGenerator(HtaccessGenerator::class);

        $generator->generate('localhost.dev');

        $htaccess = (string) file_get_contents($this->getStaticDir().'/.htaccess');
        self::assertFileExists($this->getStaticDir().'/.htaccess');
        self::assertStringContainsString('max-age=10800', $htaccess);
        self::assertStringContainsString('stale-while-revalidate=3600', $htaccess);
        self::assertStringContainsString('ErrorDocument 404 /404', $htaccess);

        // The error page answers 404 at its own URL, localized ones included. The rule
        // must run before `/slug` is rewritten to slug.html with END, which stops all
        // later rules; its REDIRECT_STATUS guard lets the ErrorDocument redirect through.
        $pattern = '^(?:(?:fr)/)?404$';
        $rule = 'RewriteRule '.$pattern.' - [NC,R=404]';
        self::assertStringContainsString("RewriteCond %{ENV:REDIRECT_STATUS} ^$\n".$rule, $htaccess);
        self::assertLessThan(strpos($htaccess, 'RewriteRule ^(.+)$ $1.html'), strpos($htaccess, $rule));
        foreach ([['404', true], ['fr/404', true], ['FR/404', true], ['seo/404', false], ['de/404', false], ['4040', false]] as [$path, $matches]) {
            self::assertSame($matches, 1 === preg_match('~'.$pattern.'~i', $path), $path);
        }

        self::assertStringContainsString("form-action 'self' https://localhost.dev", $htaccess);
        self::assertStringContainsString('Permissions-Policy', $htaccess);
        self::assertStringContainsString('Strict-Transport-Security', $htaccess);

        // localhost.dev is en|fr: the fr folder overrides the root ErrorDocument
        // so /fr/… errors serve the localized 404 dumped by ErrorPageGenerator.
        // Exact match: any mod_rewrite directive sneaking in here would stop the
        // root rewrite rules from being inherited under /fr/.
        self::assertSame(
            'ErrorDocument 403 /fr/404'.\PHP_EOL.'ErrorDocument 404 /fr/404'.\PHP_EOL.'ErrorDocument 500 /fr/404'.\PHP_EOL,
            (string) file_get_contents($this->getStaticDir().'/fr/.htaccess')
        );
    }

    /** @param list<array{string, string, int}> $redirections from, to, code */
    private function generateHtaccessWith(array $redirections): string
    {
        self::bootKernel();
        $this->overrideStaticDir();

        /** @var RedirectionManager $redirectionManager */
        $redirectionManager = $this->getGeneratorBag()->get(RedirectionManager::class);
        $redirectionManager->reset();
        foreach ($redirections as [$from, $to, $code]) {
            $redirectionManager->add($from, $to, $code);
        }

        try {
            $this->getGenerator(HtaccessGenerator::class)->generate('localhost.dev');
        } finally {
            $redirectionManager->reset();
        }

        return (string) file_get_contents($this->getStaticDir().'/.htaccess');
    }

    /** Apache's `Redirect` matches a path prefix: /tools would also send /tools/x to /free-tools/x. */
    public function testHtaccessRedirectionsMatchTheExactPath(): void
    {
        $htaccess = $this->generateHtaccessWith([
            ['/tools', '/free-tools', 301],
            ['/old-page.html', 'https://example.com/new', 308],
        ]);

        self::assertStringContainsString('RedirectMatch 301 ^/tools/?$ /free-tools'.\PHP_EOL, $htaccess);
        self::assertStringContainsString('RedirectMatch 308 ^/old-page\.html/?$ https://example.com/new'.\PHP_EOL, $htaccess);
        self::assertDoesNotMatchRegularExpression('/^Redirect /m', $htaccess);
    }

    /**
     * Apache runs RedirectMatch through PCRE, as preg_match does: the rule takes
     * the path with or without its trailing slash, and nothing longer.
     *
     * @param list<string> $redirected
     * @param list<string> $untouched
     */
    #[DataProvider('provideHtaccessRedirectionPaths')]
    public function testHtaccessRedirectionPatternMatchesOnlyItsPath(string $from, string $pattern, array $redirected, array $untouched): void
    {
        $htaccess = $this->generateHtaccessWith([[$from, '/target', 301]]);

        self::assertStringContainsString('RedirectMatch 301 '.$pattern.' /target'.\PHP_EOL, $htaccess);

        foreach ($redirected as $path) {
            self::assertMatchesRegularExpression('~'.$pattern.'~', $path);
        }

        foreach ($untouched as $path) {
            self::assertDoesNotMatchRegularExpression('~'.$pattern.'~', $path);
        }
    }

    /** @return iterable<string, array{string, string, list<string>, list<string>}> */
    public static function provideHtaccessRedirectionPaths(): iterable
    {
        $metacharacters = '/regex/\\.+*?[]^$(){}|';

        yield 'plain path' => ['/tools', '^/tools/?$', ['/tools', '/tools/'], ['/tools/x', '/toolsx', '/other/tools']];
        yield 'trailing slash' => ['/guides/', '^/guides/?$', ['/guides', '/guides/'], ['/guides/x']];
        yield 'homepage' => ['/', '^/?$', ['/'], ['/x']];
        yield 'dot' => ['/old-page.html', '^/old-page\.html/?$', ['/old-page.html'], ['/old-pagexhtml']];
        yield 'regex metacharacters' => [$metacharacters, '^'.preg_quote($metacharacters, '~').'/?$', [$metacharacters], ['/regex/plain']];
    }

    public function testLocaleErrorRoutingSkippedOnSingleLocaleSite(): void
    {
        self::bootKernel();

        // admin-block-editor.test keeps the default single locale: no scoped
        // error routing must be emitted at all.
        $siteRegistry = self::getContainer()->get(SiteRegistry::class);
        $siteRegistry->switchSite('admin-block-editor.test')->get()
            ->setCustomProperty('static_dir', $this->getStaticDir());

        $this->getGenerator(HtaccessGenerator::class)->generate('admin-block-editor.test');
        $this->getGenerator(CaddyfileGenerator::class)->generate('admin-block-editor.test');

        self::assertFileExists($this->getStaticDir().'/.htaccess');
        self::assertFileDoesNotExist($this->getStaticDir().'/en/.htaccess');

        $caddyfile = (string) file_get_contents($this->getStaticDir().'/.Caddyfile');
        self::assertStringNotContainsString('@error_', $caddyfile);
        self::assertStringContainsString('rewrite * /404.html', $caddyfile);
        self::assertStringContainsString("@not_found_page path /404.html\n\terror @not_found_page 404", $caddyfile);
        self::assertStringContainsString("form-action 'self' https://admin-block-editor.test", $caddyfile);
        self::assertStringContainsString('Permissions-Policy', $caddyfile);
        self::assertStringContainsString('Strict-Transport-Security', $caddyfile);
        self::assertStringContainsString('@svg path *.svg', $caddyfile);
        self::assertStringContainsString("header @svg Content-Security-Policy \"sandbox; default-src 'none'", $caddyfile);

        $htaccess = (string) file_get_contents($this->getStaticDir().'/.htaccess');
        self::assertStringContainsString('RewriteRule ^404$ - [NC,R=404]', $htaccess);
        self::assertStringContainsString('<FilesMatch "\.svg(\.(br|zst|gz))?$">', $htaccess);
        self::assertStringContainsString("Header set Content-Security-Policy \"sandbox; default-src 'none'", $htaccess);
    }

    public function testGenerateCaddyfile(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $generator = $this->getGenerator(CaddyfileGenerator::class);

        $generator->generate('localhost.dev');

        $caddyfile = (string) file_get_contents($this->getStaticDir().'/.Caddyfile');
        self::assertFileExists($this->getStaticDir().'/.Caddyfile');
        self::assertStringContainsString('max-age=10800', $caddyfile);
        self::assertStringContainsString('stale-while-revalidate=3600', $caddyfile);
        self::assertStringContainsString('rewrite * /fr/404.html', $caddyfile);
        self::assertStringContainsString('rewrite * /404.html', $caddyfile);

        // The error page answers 404 at its own URL. `error` runs after `rewrite`, so
        // the matcher names the rewritten .html paths.
        self::assertStringContainsString("@not_found_page path /404.html /fr/404.html\n\terror @not_found_page 404", $caddyfile);
    }

    /**
     * Twig drops the newline after a closing tag, which once glued both directives to
     * the comment above them: the text was in the file, the header never served.
     */
    #[TestWith([3600, 'max-age=10800, public, stale-while-revalidate=3600'])]
    #[TestWith([0, 'max-age=10800, public'])]
    public function testGeneratedServerConfigsSendTheHtmlCacheControl(int $staleWhileRevalidate, string $expected): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev')->get()
            ->setCustomProperty('static_html_stale_while_revalidate', $staleWhileRevalidate);

        $this->getGenerator(CaddyfileGenerator::class)->generate('localhost.dev');
        $this->getGenerator(HtaccessGenerator::class)->generate('localhost.dev');

        $caddyfile = explode("\n", (string) file_get_contents($this->getStaticDir().'/.Caddyfile'));
        self::assertContains("\theader ?Cache-Control \"".$expected.'"', $caddyfile);

        $htaccess = explode("\n", (string) file_get_contents($this->getStaticDir().'/.htaccess'));
        self::assertContains('    Header set Cache-Control "'.$expected.'"', $htaccess);
    }

    /**
     * The rewrite serves `app.css.br` for `app.css`, and Apache matches <FilesMatch>
     * against the rewritten name: a pattern ending on the bare extension drops the
     * one-year cache of every compressed asset, and the CSP sandbox of every SVG.
     */
    #[TestWith(['app-Bzi2n59e.css', 'max-age=31536000'])]
    #[TestWith(['app-Bzi2n59e.js', 'max-age=31536000'])]
    #[TestWith(['logo.svg', 'max-age=31536000'])]
    #[TestWith(['logo.svg', 'sandbox;'])]
    public function testHtaccessFileRulesCoverPrecompressedVariants(string $file, string $header): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $this->getGenerator(HtaccessGenerator::class)->generate('localhost.dev');
        $htaccess = (string) file_get_contents($this->getStaticDir().'/.htaccess');

        self::assertSame(1, preg_match('/<filesMatch "([^"]+)">\s*Header set [^\n]*'.preg_quote($header, '/').'/i', $htaccess, $match));
        foreach (CompressionAlgorithm::fileSuffixes() as $suffix) {
            self::assertMatchesRegularExpression('/'.$match[1].'/', $file.$suffix);
        }

        self::assertDoesNotMatchRegularExpression('/'.$match[1].'/', 'index.html.br');
    }

    /**
     * Both server configs have to offer the brotli sidecar before the zstd one: brotli
     * is written at quality 11 and zstd at its default level, so brotli is consistently
     * the smaller file (pinned by CompressorTest).
     *
     * Caddy negotiates on the order of `encode`, not on the order of `precompressed`,
     * which only declares which variants exist on disk. Apache stops at the first
     * matching `RewriteRule`, so there the order of the rules is what decides.
     */
    public function testGeneratedServerConfigsPreferBrotliOverZstd(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $this->getGenerator(CaddyfileGenerator::class)->generate('localhost.dev');
        $this->getGenerator(HtaccessGenerator::class)->generate('localhost.dev');

        $caddyfile = (string) file_get_contents($this->getStaticDir().'/.Caddyfile');
        self::assertStringContainsString('encode br zstd gzip', $caddyfile);
        self::assertStringContainsString('precompressed br zstd gzip', $caddyfile);

        $htaccess = (string) file_get_contents($this->getStaticDir().'/.htaccess');
        self::assertMatchesRegularExpression(
            '/\$1\.br \[L\].*\$1\.zst \[L\]/s',
            $htaccess,
            'Apache stops at the first matching rewrite, so the brotli rule has to come first.',
        );
    }

    /**
     * Caddy evaluates the matchers of one named set in non-deterministic order (a Go
     * map walk, caddyserver/caddy#6904), so a `file` submatcher reading {re.webp.1}
     * from its path_regexp sibling probes garbage (/media/.jpg) on the config loads
     * where it evaluates first, and the fallback goes silently inert. The
     * capture-dependent probing must live in a directive guarded by the matcher —
     * directives run after the whole set has matched, when the capture is reliably
     * set — and a missing original must keep the URI intact for handle_errors.
     */
    public function testCaddyfileWebpFallbackProbesOriginalsOutsideTheMatcherSet(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $this->getGenerator(CaddyfileGenerator::class)->generate('localhost.dev');

        $caddyfile = (string) file_get_contents($this->getStaticDir().'/.Caddyfile');

        // The named matcher uses only the request's own placeholders, never a sibling's capture.
        self::assertMatchesRegularExpression(
            '/@webp_fallback\s*\{\s*path_regexp webp \^\/media\/\(\.\+\)\\\.webp\$\s*not file \{path\}\s*\}/',
            $caddyfile,
        );
        // The probing runs as a try_files directive, ending with {path} so a genuine
        // miss keeps its .webp URI instead of rewriting to a mangled one.
        self::assertMatchesRegularExpression(
            '/route @webp_fallback\s*\{\s*try_files \/media\/\{re\.webp\.1\}\.jpg \/media\/\{re\.webp\.1\}\.jpeg \/media\/\{re\.webp\.1\}\.png \/media\/\{re\.webp\.1\}\.gif \{path\}\s*\}/',
            $caddyfile,
        );
        self::assertStringNotContainsString(
            'rewrite @webp_fallback',
            $caddyfile,
            'A rewrite reading {http.matchers.file.relative} implies the file submatcher shape this test pins out.',
        );
        self::assertStringNotContainsString(
            '{http.request.uri.path_regexp',
            $caddyfile,
            'The extension-stripping placeholder is an older regression this test also pins down.',
        );
    }

    public function testGenerateRedirectionHtml(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $siteRegistry = self::getContainer()->get(SiteRegistry::class);
        $locale = $siteRegistry->switchSite('localhost.dev')->get()->locale;

        /** @var RedirectionManager $redirectionManager */
        $redirectionManager = $this->getGeneratorBag()->get(RedirectionManager::class);
        $redirectionManager->reset();
        $redirectionManager->add('/cms-comparison', '/blog/cms-comparison', 301);

        $this->getGenerator(RedirectionHtmlGenerator::class)->generate('localhost.dev');

        $stub = $this->getStaticDir().'/cms-comparison.html';
        self::assertFileExists($stub);

        $html = (string) file_get_contents($stub);
        self::assertStringContainsString('<link rel="canonical" href="/blog/cms-comparison">', $html);
        self::assertStringContainsString('content="0; url=/blog/cms-comparison"', $html);
        self::assertStringContainsString('<html lang="'.$locale.'">', $html);
    }

    public function testRedirectFromFeedsRedirectionManager(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev');

        /** @var RedirectionManager $redirectionManager */
        $redirectionManager = $this->getGeneratorBag()->get(RedirectionManager::class);
        $redirectionManager->reset();

        $page = new Page(false);
        $page->host = 'localhost.dev';
        $page->slug = 'redirect-dest-test';
        $page->mainContent = 'content';
        $page->redirectFrom = ['old-incoming' => 308];

        $redirectionManager->addRedirectFrom($page);

        $redirections = $redirectionManager->get();
        self::assertCount(1, $redirections);
        [$from, $to, $code] = $redirections[0];
        self::assertStringContainsString('old-incoming', $from);
        self::assertStringContainsString('redirect-dest-test', $to);
        self::assertSame(308, $code);
    }

    /**
     * The static redirect map is served from the host root, so its "from"/"to"
     * paths must never carry a /{host}/ prefix — even on a non-default host. This
     * host-less output is what AbstractGenerator's setUseCustomHostPath(false) aims
     * to guarantee (belt-and-suspenders: PushwordRouteGenerator::mayUseCustomPath()
     * also drops the prefix here because RedirectionManager generates with no host
     * argument and no current page).
     */
    public function testRedirectFromPathsAreHostLessOnNonDefaultHost(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        self::getContainer()->get(SiteRegistry::class)->switchSite('pushword.piedweb.com');

        /** @var RedirectionManager $redirectionManager */
        $redirectionManager = $this->getGeneratorBag()->get(RedirectionManager::class);
        $redirectionManager->reset();

        $page = new Page(false);
        $page->host = 'pushword.piedweb.com';
        $page->slug = 'redirect-dest-test';
        $page->mainContent = 'content';
        $page->redirectFrom = ['old-incoming' => 308];

        $redirectionManager->addRedirectFrom($page);

        [$from, $to] = $redirectionManager->get()[0];
        self::assertStringStartsWith('/old-incoming', $from);
        self::assertStringNotContainsString('pushword.piedweb.com', $from);
        self::assertStringNotContainsString('pushword.piedweb.com', $to);
    }

    /**
     * Regression guard for the parallel/worker static-generation link bug.
     *
     * A brand static host is served from its own root, so every internal link a
     * rendered page carries must be host-less (`/slug`, never `/{host}/slug`). The
     * /{host}/ prefix is produced by PushwordRouteGenerator when useCustomHostPath is
     * on; AbstractGenerator turns it off once, in its constructor. But the generator
     * implements ResetInterface, so under a long-lived worker the framework's
     * services_resetter runs reset() between page renders and flips it back on. A
     * worker renders many pages, so only the *first* stayed host-less — every later
     * page re-prefixed its links with /{host}/ and 404'd on the live static host.
     * saveAsStatic must therefore re-assert the flag before *every* render.
     *
     * In production the worker resets the very kernel that renders the page; here the
     * generator renders through its own sub-kernel (AbstractGenerator::$appKernel), so
     * we reset that kernel's services_resetter — the faithful boundary. Without the
     * per-render re-assert the probe page renders href="/pushword.piedweb.com/installation".
     */
    public function testWorkerResetBetweenRendersKeepsLinksHostLess(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get('doctrine.orm.default_entity_manager');

        // The render sub-kernel (KernelTrait::$appKernel) is a process-wide singleton
        // that accumulates state across tests. Start from a fresh one so this test's
        // worker-reset simulation is deterministic whether run alone or in the suite.
        AbstractGenerator::$appKernel = null;

        // A real, persisted page on a NON-default host: localhost.dev is the default
        // host (prefix suppressed regardless of the flag), so persist a real
        // pushword.piedweb.com page.
        $probe = new Page(false);
        $probe->host = 'pushword.piedweb.com';
        $probe->slug = 'worker-reset-probe';
        $probe->locale = 'en';
        $probe->h1 = 'Worker reset probe';
        $probe->mainContent = 'Probe body.';
        $probe->createdAt = new DateTime('2 days ago');
        $probe->publishedAt = new DateTime('2 days ago');

        $em->persist($probe);
        $em->flush();

        try {
            // Constructor sets useCustomHostPath=false on the render kernel's router.
            $generator = $this->getGenerator(PagesGenerator::class);
            self::assertInstanceOf(PageGenerator::class, $generator);

            // The exact boundary a long-lived worker crosses between page renders:
            // services_resetter runs PushwordRouteGenerator::reset() on the SAME kernel
            // that renders the HTML (getGenerator() just booted it), flipping the
            // /{host}/ prefix back on.
            AbstractGenerator::getKernel()->getContainer()->get('services_resetter')->reset();

            $container->get(SiteRegistry::class)->switchSite('pushword.piedweb.com');
            new ReflectionMethod(AbstractGenerator::class, 'init')->invoke($generator, 'pushword.piedweb.com');
            $page = $container->get(PageRepository::class)
                ->findOneBy(['host' => 'pushword.piedweb.com', 'slug' => 'worker-reset-probe']);
            self::assertNotNull($page);

            // Render the SAME page twice. The second render is the one that
            // crosses the real boundary: the first handle() marks services for
            // reset, so the second handle() runs the services_resetter inside its
            // boot() — after anything saveAsStatic could set before the call.
            // Without the pinned flag, only the first render stays host-less.
            $saveAsStatic = new ReflectionMethod(PageGenerator::class, 'saveAsStatic');
            foreach (['first', 'second'] as $render) {
                $destination = $this->getStaticDir().'/worker-reset-regression-'.$render.'.html';
                $saveAsStatic->invoke($generator, $generator->generateLivePathFor($page), $destination, $page);

                self::assertFileExists(
                    $destination,
                    $render.' render must be 200 (errors: '.implode(' | ', $this->getStaticAppGenerator()->getErrors()).')',
                );
                $html = (string) file_get_contents($destination);

                // The bug's fingerprint: a root-relative link that begins with the host
                // segment — href="/pushword.piedweb.com/…". Distinct from the legitimate
                // absolute canonical href="https://pushword.piedweb.com/…".
                self::assertStringNotContainsString(
                    'href="/pushword.piedweb.com',
                    $html,
                    $render.' render: internal links must not carry the /{host}/ prefix on a static host',
                );
                // Non-vacuity: a page()-built nav link rendered host-less.
                self::assertStringContainsString('href="/installation"', $html, $render.' render');
            }
        } finally {
            $resetEm = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $planted = self::getContainer()->get(PageRepository::class)
                ->findOneBy(['host' => 'pushword.piedweb.com', 'slug' => 'worker-reset-probe']);
            if (null !== $planted) {
                $resetEm->remove($planted);
                $resetEm->flush();
            }
        }
    }

    /**
     * StaticOutputLinter end-to-end: any emitted href whose first path segment is
     * a configured host (href="/pushword.piedweb.com/…") must fail the run — no
     * matter what produced it (route-prefix regressions, stale cached fragments,
     * hand-written content links). The failure must reach the exit code (cron
     * visibility) and abort the atomic swap so the last good export keeps serving.
     */
    public function testLintRefusesToPublishHostPrefixedLinks(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $container = self::getContainer();
        $em = $container->get('doctrine.orm.default_entity_manager');
        $staticDir = $this->getStaticDir();

        $application = new Application(self::$kernel); // @phpstan-ignore-line
        $commandTester = new CommandTester($application->find('pw:static'));

        // Clean full generation: publishes and exits 0.
        $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);
        self::assertSame(0, $commandTester->getStatusCode(), $commandTester->getDisplay());
        self::assertFileExists($staticDir.'/index.html');

        // A markdown link renders its href verbatim (raw HTML would be stripped
        // by CommonMark's default html_input).
        $probe = new Page(); // default ctor sets publishedAt — getPublishedPages() must pick it up
        $probe->host = 'localhost.dev';
        $probe->slug = 'lint-probe';
        $probe->locale = 'en';
        $probe->h1 = 'Lint probe';
        $probe->mainContent = '[poisoned](/pushword.piedweb.com/installation)';
        $probe->publishedAt = new DateTime('2 days ago');

        $em->persist($probe);
        $em->flush();

        try {
            $commandTester = $this->rebootStaticCommandTester();
            $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);

            self::assertSame(1, $commandTester->getStatusCode(), 'lint errors must reach the exit code');
            self::assertStringContainsString('Host-prefixed internal link', $commandTester->getDisplay());

            clearstatcache();
            self::assertFileDoesNotExist(
                $staticDir.'/lint-probe.html',
                'a poisoned export must never replace the published one (swap aborted)',
            );
            self::assertFileExists($staticDir.'/index.html', 'the last good export must keep serving');
        } finally {
            new Filesystem()->remove($staticDir.'~'); // aborted swap leaves the temp dir

            $resetEm = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $planted = self::getContainer()->get(PageRepository::class)
                ->findOneBy(['host' => 'localhost.dev', 'slug' => 'lint-probe']);
            if (null !== $planted) {
                $resetEm->remove($planted);
                $resetEm->flush();
            }
        }
    }

    #[Group('serial')]
    public function testFullBuildKeepsPublishedSiteWhenTheNewExportHasNoHomePage(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $site = self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev')->get();
        $generators = $site->getArray('static_generators');
        $staticDir = $this->getStaticDir();

        $tester = new CommandTester(new Application(self::$kernel)->find('pw:static')); // @phpstan-ignore-line
        $tester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $publishedHomeContent = (string) file_get_contents($staticDir.'/index.html');
        $withoutPagesGenerator = array_values(array_filter(
            $generators,
            static fn (mixed $generator): bool => PagesGenerator::class !== $generator,
        ));

        try {
            // A misconfigured generator list can produce assets and an error page
            // without any content pages, which must not replace the live site.
            $site->setCustomProperty('static_generators', $withoutPagesGenerator);

            $tester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);

            self::assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
            self::assertStringContainsString('Generated site for localhost.dev is missing index.html; keeping the last published site.', $tester->getDisplay());
            self::assertSame($publishedHomeContent, file_get_contents($staticDir.'/index.html'));
            self::assertFileExists($staticDir.'/kitchen-sink.html');

            // The documented escape hatch: once the old index.html is gone, a
            // homepage-less export is intended and must be swapped in. Rebooted
            // like a separate run: the generator service keeps its errors.
            new Filesystem()->remove($staticDir.'/index.html');
            $tester = $this->rebootStaticCommandTester();
            $site = self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev')->get();
            $site->setCustomProperty('static_generators', $withoutPagesGenerator);
            $tester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);

            self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
            self::assertFileDoesNotExist($staticDir.'/kitchen-sink.html', 'the new export must replace the old one');
        } finally {
            $site->setCustomProperty('static_generators', $generators);
            new Filesystem()->remove($staticDir.'~');
        }
    }

    #[Group('serial')]
    public function testFullBuildRefusesToReplacePublishedSiteWhenAllPagesAreUnpublished(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $pageRepository = self::getContainer()->get(PageRepository::class);
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $staticDir = $this->getStaticDir();
        $staticAppGenerator = $this->getStaticAppGenerator();

        $staticAppGenerator->generate('localhost.dev');

        $indexFile = $staticDir.'/index.html';
        self::assertFileExists($indexFile);
        $publishedHomeContent = (string) file_get_contents($indexFile);

        $publishedPages = $pageRepository->getPublishedPages('localhost.dev');
        self::assertNotEmpty($publishedPages);
        $publishedAt = [];
        foreach ($publishedPages as $page) {
            $publishedAt[spl_object_id($page)] = $page->publishedAt;
            $page->publishedAt = null;
        }

        $em->flush();

        try {
            $staticAppGenerator->generate('localhost.dev');
        } finally {
            foreach ($publishedPages as $page) {
                $page->publishedAt = $publishedAt[spl_object_id($page)];
            }

            $em->flush();
        }

        self::assertSame(['No published pages found for localhost.dev; keeping the last published site.'], $staticAppGenerator->getErrors());
        self::assertSame($publishedHomeContent, file_get_contents($indexFile));
    }

    /**
     * An incremental build writes in place, so the missing-index.html check (full
     * build only) never runs: with nothing published, its prune would delete every
     * page file. The no-published-pages pre-check is its only guard.
     */
    #[Group('serial')]
    public function testIncrementalBuildRefusesToPruneTheSiteWhenAllPagesAreUnpublished(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $staticDir = $this->getStaticDir();

        $tester = new CommandTester(new Application(self::$kernel)->find('pw:static')); // @phpstan-ignore-line
        $tester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $publishedHomeContent = (string) file_get_contents($staticDir.'/index.html');
        self::assertFileExists($staticDir.'/kitchen-sink.html');

        $publishedAt = [];
        foreach (self::getContainer()->get(PageRepository::class)->getPublishedPages('localhost.dev') as $page) {
            $publishedAt[(int) $page->id] = $page->publishedAt;
            $page->publishedAt = null;
        }

        self::getContainer()->get('doctrine.orm.default_entity_manager')->flush();

        try {
            $tester = $this->rebootStaticCommandTester();
            $tester->execute(['host' => 'localhost.dev', '--incremental' => true, '--workers' => 1, '--format' => 'text']);

            self::assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
            self::assertStringContainsString('No published pages found for localhost.dev; keeping the last published site.', $tester->getDisplay());
            self::assertSame($publishedHomeContent, file_get_contents($staticDir.'/index.html'));
            self::assertFileExists($staticDir.'/kitchen-sink.html');

            // The documented escape hatch: without the old index.html, emptying
            // the site is taken as intended.
            new Filesystem()->remove($staticDir.'/index.html');
            $tester = $this->rebootStaticCommandTester();
            $tester->execute(['host' => 'localhost.dev', '--incremental' => true, '--workers' => 1, '--format' => 'text']);

            self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
            self::assertFileDoesNotExist($staticDir.'/kitchen-sink.html');
        } finally {
            // Restore pristine state for the shared worker DB.
            $pageRepository = self::getContainer()->get(PageRepository::class);
            foreach ($publishedAt as $id => $date) {
                $page = $pageRepository->find($id);
                if (null !== $page) {
                    $page->publishedAt = $date;
                }
            }

            self::getContainer()->get('doctrine.orm.default_entity_manager')->flush();
        }
    }

    /**
     * Without a host argument every host is built in turn: one left with no
     * published page must be reported by name and skipped, not stop the hosts
     * after it. Empty pushword.piedweb.com explicitly: earlier flat imports can
     * populate it on server databases, which cannot use the SQLite fixture reset.
     */
    public function testAHostWithNoPublishedPagesDoesNotStopTheOtherHosts(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $siteRegistry = self::getContainer()->get(SiteRegistry::class);
        self::assertSame(
            ['localhost.dev', 'pushword.piedweb.com', 'admin-block-editor.test'],
            $siteRegistry->getHosts(),
            'every host must get an isolated static_dir below',
        );
        $staticDir = $this->getStaticDir();
        $emptyHostDir = $staticDir.'-pushword.piedweb.com';
        $nextHostDir = $staticDir.'-admin-block-editor.test';
        $siteRegistry->switchSite('pushword.piedweb.com')->get()->setCustomProperty('static_dir', $emptyHostDir);
        $siteRegistry->switchSite('admin-block-editor.test')->get()->setCustomProperty('static_dir', $nextHostDir);
        new Filesystem()->dumpFile($emptyHostDir.'/index.html', 'last published homepage');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();
        $publishedPages = $connection->fetchAllAssociative(
            'SELECT id, published_at FROM page WHERE host = ? AND published_at IS NOT NULL',
            ['pushword.piedweb.com'],
        );

        try {
            // SQL avoids queuing flat exports or changing version history for fixture setup.
            $connection->executeStatement('UPDATE page SET published_at = NULL WHERE host = ?', ['pushword.piedweb.com']);
            $entityManager->clear();
            self::assertSame([], self::getContainer()->get(PageRepository::class)->findPublishedSlugs('pushword.piedweb.com'));

            $postErrors = [];
            self::getContainer()->get(ListenerDispatcher::class)->addListener(
                StaticPostGenerateEvent::class,
                static function (StaticPostGenerateEvent $event) use (&$postErrors): void {
                    $postErrors[$event->app->getMainHost()] = $event->errors;
                },
            );
            $tester = new CommandTester(new Application(self::$kernel)->find('pw:static')); // @phpstan-ignore-line
            $tester->execute(['--workers' => 1, '--format' => 'text']);

            $display = $tester->getDisplay();
            self::assertSame(1, $tester->getStatusCode(), $display);
            self::assertStringContainsString('No published pages found for pushword.piedweb.com; keeping the last published site.', $display);
            self::assertSame('last published homepage', file_get_contents($emptyHostDir.'/index.html'));
            self::assertCount(1, new FilesystemIterator($emptyHostDir), 'the skipped host must be left as it was');
            self::assertFileExists($staticDir.'/index.html');
            self::assertFileExists($nextHostDir.'/index.html', 'the host after the skipped one must still be built');
            self::assertSame([], $postErrors['admin-block-editor.test']);
        } finally {
            foreach ($publishedPages as $page) {
                $connection->update('page', ['published_at' => $page['published_at']], ['id' => $page['id']]);
            }

            $entityManager->clear();
            new Filesystem()->remove([$emptyHostDir, $nextHostDir]);
        }
    }

    public function testWorkerFiltersTranslationsOnlyDuringItsExport(): void
    {
        $kernel = self::bootKernel();
        $this->overrideStaticDir();
        $dir = $this->getStaticDir();
        $french = self::getContainer()->get(PageRepository::class)->getPage('fr/homepage', 'localhost.dev');
        self::assertInstanceOf(Page::class, $french);

        $tester = new CommandTester(new Application($kernel)->find('pw:static-worker'));
        $status = $tester->execute([
            'host' => 'localhost.dev',
            '--slugs' => 'homepage,pushword',
            '--missing-page-ids' => (string) $french->id,
            '--state-file' => $dir.'/state.json',
            '--redirections-file' => $dir.'/redirects.json',
        ]);
        self::assertSame(0, $status, $tester->getDisplay());
        $html = (string) file_get_contents($dir.'/index.html');
        self::assertStringNotContainsString('hreflang="fr"', $html);
        self::assertStringContainsString('hreflang="fr-CA"', $html);
        $redirects = json_decode((string) file_get_contents($dir.'/redirects.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($redirects);
        self::assertContains(['/pushword', 'https://pushword.piedweb.com', 301], $redirects);

        $renderManager = PageGenerator::getKernel()->getContainer()->get('doctrine.orm.entity_manager');
        self::assertContains('fr/homepage', $renderManager->getRepository(Page::class)->findPublishedSlugs('localhost.dev'));
    }

    public function testWorkerRejectsMissingPublishedSlugs(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $generator = $this->getGenerator(PagesGenerator::class);
        self::assertInstanceOf(PagesGenerator::class, $generator);
        $scratch = sys_get_temp_dir().'/pushword-missing-slug-'.getmypid();
        $workerStateFile = $scratch.'.json';
        $workerRedirectionsFile = $scratch.'-redirections.json';

        try {
            $generator->generateSlugs(['homepage', 'missing-1', 'missing-2', 'missing-3', 'missing-4'], $workerStateFile, $workerRedirectionsFile, 'localhost.dev');

            // homepage is published, so it is neither counted nor named; the other
            // four are counted, and the message names only the first three.
            self::assertSame(
                ['Worker could not load 4 published page(s) of localhost.dev, including missing-1, missing-2, missing-3; refusing an incomplete static export.'],
                $this->getStaticAppGenerator()->getErrors(),
            );
            self::assertFileDoesNotExist($workerStateFile, 'the worker must stop before rendering the pages it did load');
        } finally {
            new Filesystem()->remove([$workerStateFile, $workerRedirectionsFile]);
        }
    }

    /**
     * The missing-pages check records an error instead of throwing, so only the
     * worker's exit code and stderr tell the parent process the export is incomplete.
     */
    public function testAWorkerMissingPublishedSlugsExitsNonZero(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $scratch = sys_get_temp_dir().'/pushword-worker-missing-slug-'.getmypid();
        $workerStateFile = $scratch.'.json';
        $workerRedirectionsFile = $scratch.'-redirections.json';

        try {
            $tester = new CommandTester(new Application(self::$kernel)->find('pw:static-worker')); // @phpstan-ignore-line
            $tester->execute([
                'host' => 'localhost.dev',
                '--slugs' => 'homepage,missing-1',
                '--state-file' => $workerStateFile,
                '--redirections-file' => $workerRedirectionsFile,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
            self::assertSame(
                'Worker could not load 1 published page(s) of localhost.dev, including missing-1; refusing an incomplete static export.',
                trim($tester->getErrorOutput()),
            );
        } finally {
            new Filesystem()->remove([$workerStateFile, $workerRedirectionsFile]);
        }
    }

    public function testGenerateCNAME(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $generator = $this->getGenerator(CNAMEGenerator::class);

        $generator->generate('localhost.dev');

        self::assertFileExists($this->getStaticDir().'/CNAME');
    }

    public function testCopier(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $generator = $this->getGenerator(CopierGenerator::class);

        $generator->generate('localhost.dev');

        self::assertFileExists($this->getStaticDir().'/assets');
    }

    public function testError(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $generator = $this->getGenerator(ErrorPageGenerator::class);

        $generator->generate('localhost.dev');

        self::assertFileExists($this->getStaticDir().'/404.html');

        // One 404 per extra locale, rendered with that locale's translations;
        // the root one stays in the default locale.
        $localized = (string) file_get_contents($this->getStaticDir().'/fr/404.html');
        self::assertStringContainsString('Une erreur', $localized);
        $root = (string) file_get_contents($this->getStaticDir().'/404.html');
        self::assertStringContainsString('An error', $root);

        // The error page is the only render the generator runs on the kernel that
        // serves live traffic, so it is the only one that flips isStatic there.
        // It must hand the shared SiteConfig objects back untouched: under a
        // FrankenPHP worker they outlive the request, and every later one would
        // render as if it were being exported.
        /** @var SiteRegistry $registry */
        $registry = self::getContainer()->get(SiteRegistry::class);
        foreach ($registry->getAll() as $host => $site) {
            self::assertFalse($site->isStatic, $host.' must not stay flagged as a static export');
        }
    }

    /**
     * Only cache mode leaves the error page to PHP. A full export has no PHP behind
     * it, so the page is written like any other — the one /fr/ serves for a missing
     * URL included — and the 404 status show() gives it at its own URL does not turn
     * the render into an error.
     */
    public function testFullStaticExportStillWritesTheErrorPages(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $pages = [];
        foreach ([['404', 'en', 'Root error probe'], ['fr/404', 'fr', 'Localized error probe']] as [$slug, $locale, $h1]) {
            $page = $this->makeProbePage($slug);
            $page->locale = $locale;
            $page->h1 = $h1;
            $em->persist($page);
            $pages[] = $page;
        }

        $em->flush();

        try {
            $generator = $this->getGenerator(PagesGenerator::class);
            self::assertInstanceOf(PagesGenerator::class, $generator);
            $generator->generatePageBySlug('404', 'localhost.dev');
            $generator->generatePageBySlug('fr/404', 'localhost.dev');

            self::assertSame([], $this->getStaticAppGenerator()->getErrors());
            self::assertStringContainsString('Root error probe', (string) file_get_contents($this->getStaticDir().'/404.html'));
            self::assertStringContainsString('Localized error probe', (string) file_get_contents($this->getStaticDir().'/fr/404.html'));
        } finally {
            foreach ($pages as $page) {
                $em->remove($page);
            }

            $em->flush();
        }
    }

    /** A long-lived worker keeps what its last build pinned until the next one pins again. */
    public function testGeneratingOnePageReadsTheCorpusAgain(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $generator = $this->getGenerator(PagesGenerator::class);
        self::assertInstanceOf(PagesGenerator::class, $generator);
        $repository = $generator::getKernel()->getContainer()->get('doctrine.orm.entity_manager')->getRepository(Page::class);
        $repository->pinLightCache();
        $pages = $repository->getPublishedCorpusState('localhost.dev')['pages'];

        $page = $this->makeProbePage('pinned-probe');
        $em->persist($page);
        $em->flush();

        try {
            $generator->generatePageBySlug('pinned-probe', 'localhost.dev');

            self::assertSame($pages + 1, $repository->getPublishedCorpusState('localhost.dev')['pages']);
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    public function testPagesOfABatchShareEntitiesButNotCaptions(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $contents = [
            'batch-probe-a' => "{% set image = media_from_string('1.jpg', 'Caption of the first page') %}[{{ image.alt }}]",
            'batch-probe-b' => "[{{ media_from_string('1.jpg').alt }}]",
            'batch-probe-c' => 'Last page of the batch.',
        ];
        foreach ($contents as $slug => $content) {
            $page = $this->makeProbePage($slug);
            $page->mainContent = $content;
            $em->persist($page);
        }

        $em->flush();

        $generator = $this->getGenerator(PagesGenerator::class);
        self::assertInstanceOf(PagesGenerator::class, $generator);
        $clears = $this->countEntityManagerClears($generator);

        try {
            $generator->generateSlugs(array_keys($contents), $this->getStaticDir().'/state.json', $this->getStaticDir().'/redirections.json', 'localhost.dev');

            self::assertSame(1, $clears->count, 'Only the first page of a batch starts from an empty entity manager.');
            self::assertStringContainsString('[Caption of the first page]', (string) file_get_contents($this->getStaticDir().'/batch-probe-a.html'));
            $second = (string) file_get_contents($this->getStaticDir().'/batch-probe-b.html');
            self::assertStringNotContainsString('Caption of the first page', $second);

            $generator->generatePageBySlug('batch-probe-c', 'localhost.dev');
            self::assertGreaterThan(1, $clears->count, 'A page generated on its own starts afresh.');
        } finally {
            foreach ($em->getRepository(Page::class)->findBy(['slug' => array_keys($contents)]) as $page) {
                $em->remove($page);
            }

            $em->flush();
        }
    }

    public function testALongBatchDropsItsEntitiesNowAndThen(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $generator = $this->getGenerator(PagesGenerator::class);
        self::assertInstanceOf(PagesGenerator::class, $generator);
        $generator->generatePageBySlug('homepage', 'localhost.dev');
        $page = self::getContainer()->get(PageRepository::class)->findOneBy(['host' => 'localhost.dev', 'slug' => 'kitchen-sink']);
        self::assertInstanceOf(Page::class, $page);
        $clears = $this->countEntityManagerClears($generator);

        new ReflectionProperty(PageGenerator::class, 'batchRenders')->setValue($generator, 49);
        $generator->generatePage($page);
        self::assertSame(0, $clears->count);
        $generator->generatePage($page);
        $generator->finishCompression();
        self::assertSame(1, $clears->count);
    }

    /** @return object{count: int} */
    private function countEntityManagerClears(PagesGenerator $generator): object
    {
        $clears = new class {
            public int $count = 0;

            public function onClear(): void
            {
                ++$this->count;
            }
        };
        $generator::getKernel()->getContainer()->get('doctrine.orm.entity_manager')->getEventManager()->addEventListener('onClear', $clears);

        return $clears;
    }

    public function testAnExportHandsItsPagesToTheNativeWorker(): void
    {
        $generator = $this->nativeGenerator('normal');
        $generator->generatePageBySlug('homepage', 'localhost.dev');

        $index = $this->getStaticDir().'/index.html';
        self::assertMatchesRegularExpression('/^\d+:<!DOCTYPE html>/', (string) file_get_contents($index));
        /** @var array{operation: string, algorithms: list<string>, brotli_quality: int, previous: ?string} $job */
        $job = json_decode((string) file_get_contents($index.'.job'), true);
        self::assertStringStartsWith('minify_html', $job['operation']);
        self::assertContains('gzip', $job['algorithms']);
        self::assertSame(CompressionAlgorithm::BROTLI_QUALITY, $job['brotli_quality']);
        self::assertNull($job['previous']);
    }

    public function testABatchKeepsOneWorkerAndTellsItWhereThePreviousExportIs(): void
    {
        $generator = $this->nativeGenerator('normal');
        $previous = $this->getStaticDir().'/previous';
        $generator->setPreviousStaticDir($previous);
        $generator->generateSlugs(['homepage', 'kitchen-sink'], $this->getStaticDir().'/state.json', $this->getStaticDir().'/redirections.json', 'localhost.dev');

        $pids = [];
        foreach (['index.html', 'kitchen-sink.html'] as $file) {
            $pids[] = explode(':', (string) file_get_contents($this->getStaticDir().'/'.$file))[0];
            /** @var array{previous: ?string} $job */
            $job = json_decode((string) file_get_contents($this->getStaticDir().'/'.$file.'.job'), true);
            self::assertSame($previous.'/'.$file, $job['previous']);
        }

        self::assertCount(1, array_unique($pids), 'Resetting render services between pages must not restart the worker.');
    }

    public function testTheNativeWorkerCompressesNothingWithoutTheCompressor(): void
    {
        $generator = $this->nativeGenerator('normal');
        $site = self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev')->get();
        $site->setCustomProperty('static_generators', [PagesGenerator::class]);
        $generator->generatePageBySlug('homepage', 'localhost.dev');

        self::assertStringContainsString('"algorithms":[]', (string) file_get_contents($this->getStaticDir().'/index.html.job'));
    }

    /** The page is already the right one: only its compressed files are missing. */
    public function testAPageTheNativeWorkerLeftHalfPublishedIsCompleted(): void
    {
        $generator = $this->nativeGenerator('half', minifierMode: 'php');
        $generator->generatePageBySlug('homepage', 'localhost.dev');

        $index = $this->getStaticDir().'/index.html';
        $html = file_get_contents($index);
        self::assertNotFalse($html);
        self::assertStringStartsWith('<!DOCTYPE html>', $html);
        self::assertSame($html, gzdecode((string) file_get_contents($index.'.gz')));
    }

    /** The lock that refuses an outdated render is released once PHP has written the page. */
    public function testCacheModeKeepsPublishingInPhp(): void
    {
        $generator = $this->nativeGenerator('normal');
        self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev')->get()->setCustomProperty('cache', 'static');
        $generator->generatePageBySlug('homepage', 'localhost.dev');

        // The fake minifier's output, not the fake publisher's.
        self::assertStringStartsWith('native:', (string) file_get_contents($this->getStaticDir().'/index.html'));
    }

    private function nativeGenerator(string $publisherMode, string $minifierMode = 'normal'): PagesGenerator
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $generator = $this->getGenerator(PagesGenerator::class);
        self::assertInstanceOf(PagesGenerator::class, $generator);
        $generator->htmlMinification = new HtmlMinification($this->installFakeBinary('html-worker', $minifierMode));
        $generator->htmlPublisher = new HtmlPublisher($this->installFakeBinary('html-publisher', $publisherMode));

        return $generator;
    }

    private function installFakeBinary(string $fixture, string $mode): string
    {
        $binary = $this->getStaticDir().'/'.$fixture;
        new Filesystem()->copy(__DIR__.'/Generator/fixtures/'.$fixture.'.php', $binary);
        chmod($binary, 0700);
        file_put_contents($binary.'.mode', $mode);

        return $binary;
    }

    public function testGetDebugKernelIsAlwaysDebug(): void
    {
        self::bootKernel();
        $this->getGenerator(PagesGenerator::class); // ensures loadKernel was called

        self::assertTrue(AbstractGenerator::getDebugKernel()->isDebug());
    }

    public function testFiveHundredResponseUsesDebugKernelForDetail(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        // Get generator first so the real kernel is loaded into static properties
        $generator = $this->getGenerator(PagesGenerator::class);

        $mainKernel = self::createStub(KernelInterface::class);
        $mainKernel->method('isDebug')->willReturn(false);
        $mainKernel->method('handle')->willReturn(new Response('', Response::HTTP_INTERNAL_SERVER_ERROR));

        $debugKernel = self::createStub(KernelInterface::class);
        $debugKernel->method('handle')->willReturn(
            new Response('<html><body><p>Twig error: variable not found</p></body></html>', Response::HTTP_INTERNAL_SERVER_ERROR),
        );

        $originalAppKernel = AbstractGenerator::$appKernel;
        $debugKernelProp = new ReflectionProperty(AbstractGenerator::class, 'debugKernel');
        $originalDebugKernel = $debugKernelProp->getValue();

        AbstractGenerator::$appKernel = $mainKernel;
        $debugKernelProp->setValue(null, $debugKernel);

        try {
            new ReflectionMethod(AbstractGenerator::class, 'init')->invoke($generator, 'localhost.dev');
            new ReflectionMethod(PageGenerator::class, 'saveAsStatic')
                ->invoke($generator, '/test-500', $this->getStaticDir().'/test-500.html', null);
        } finally {
            AbstractGenerator::$appKernel = $originalAppKernel;
            $debugKernelProp->setValue(null, $originalDebugKernel);
        }

        $errors = $this->getStaticAppGenerator()->getErrors();
        self::assertCount(1, $errors);
        self::assertStringContainsString('status code 500', $errors[0]);
        self::assertStringContainsString('Twig error: variable not found', $errors[0]);
    }

    public function testInvalidUtf8ResponseNeverReplacesStaticFile(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $generator = $this->getGenerator(PagesGenerator::class);
        $kernel = self::createStub(KernelInterface::class);
        $kernel->method('handle')->willReturn(
            new Response("<!DOCTYPE html><html><body>caf\xA9</body></html>", Response::HTTP_OK, ['Content-Type' => 'text/html']),
        );

        $originalAppKernel = AbstractGenerator::$appKernel;
        AbstractGenerator::$appKernel = $kernel;
        $destination = $this->getStaticDir().'/invalid-utf8.html';
        new Filesystem()->mkdir($this->getStaticDir());
        file_put_contents($destination, '<!DOCTYPE html><html><body>last good</body></html>');

        try {
            new ReflectionMethod(AbstractGenerator::class, 'init')->invoke($generator, 'localhost.dev');
            new ReflectionMethod(PageGenerator::class, 'saveAsStatic')
                ->invoke($generator, '/invalid-utf8', $destination, null);
        } finally {
            AbstractGenerator::$appKernel = $originalAppKernel;
        }

        self::assertSame('<!DOCTYPE html><html><body>last good</body></html>', file_get_contents($destination));
        self::assertStringContainsString('invalid UTF-8 before minification', implode(' | ', $this->getStaticAppGenerator()->getErrors()));
    }

    public function testNonPageRouteFallsBackToHttpRendering(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $generator = $this->getGenerator(PagesGenerator::class);
        new ReflectionMethod(AbstractGenerator::class, 'init')->invoke($generator, 'localhost.dev');
        $page = self::getContainer()->get(PageRepository::class)->getPage('homepage', 'localhost.dev');
        self::assertInstanceOf(Page::class, $page);

        $destination = $this->getStaticDir().'/route-fallback.txt';
        new ReflectionMethod(PageGenerator::class, 'saveAsStatic')
            ->invoke($generator, '/localhost.dev/robots.txt', $destination, $page);

        self::assertFileExists($destination);
        self::assertStringContainsString('Sitemap: https://localhost.dev/sitemap.xml', (string) file_get_contents($destination));
    }

    #[Group('serial')]
    public function testDownload(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $generator = $this->getGenerator(MediaGenerator::class);

        $generator->generate('localhost.dev');

        $mediaDir = $this->getStaticDir().'/media';
        self::assertFileExists($mediaDir);

        // Verify media files are readable (not broken symlinks)
        $this->assertMediaFilesAccessible($mediaDir);
    }

    public function testDownloadCopiesRemoteMediaCache(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $storage = new Flysystem(new InMemoryFilesystemAdapter());
        $storage->write('md/remote-only.webp', 'remote-variant');

        $generator = $this->getGenerator(MediaGenerator::class);
        self::assertInstanceOf(MediaGenerator::class, $generator);
        $defaultCache = self::getContainer()->get(MediaCacheStorageAdapter::class);
        $generator->setMediaCacheStorage(new MediaCacheStorageAdapter($storage, isLocal: false));

        try {
            $generator->generate('localhost.dev');

            self::assertSame('remote-variant', file_get_contents($this->getStaticDir().'/media/md/remote-only.webp'));
        } finally {
            $generator->setMediaCacheStorage($defaultCache);
        }
    }

    /**
     * Both image writers put their throwaway next to the file they produce, so a
     * build running while any image is optimized or encoded meets one. Copying it
     * either publishes a truncated image or — because the file is renamed away as
     * soon as the writer is done — kills the build with a half-finished copy. Each
     * naming form the media tree can hold is seeded here: the optimizer's, the
     * encoder's, and the writer-less one the encoder wrote before rc865.
     */
    #[Group('serial')]
    #[DataProvider('mediaBuildModeProvider')]
    public function testDownloadIgnoresImageScratchFiles(bool $incremental): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $generator = $this->getGenerator(MediaGenerator::class);
        self::assertInstanceOf(MediaGenerator::class, $generator);

        // An incremental run only reaches its own copy path once the target exists;
        // a first full build is what puts it there.
        if ($incremental) {
            $generator->generate('localhost.dev');
            $generator->setIncremental(true);
        }

        // Seed the trees the build actually walks: derivatives under
        // pw.media_cache_dir, masters under pw.media_dir. Seeding public/media —
        // where derivatives lived until they were isolated per worker — plants the
        // files where nothing looks, which is how this test stopped proving anything.
        $mediaCacheDir = self::getContainer()->getParameter('pw.media_cache_dir');
        $mediaDir = self::getContainer()->getParameter('pw.media_dir');

        $tmpFiles = [];
        foreach ([$mediaCacheDir.'/md', $mediaDir] as $sourceDir) {
            foreach ([
                'optimizer-race.webp.opt-4242.abcdef123456.tmp',
                'encoder-race.webp.enc-4242.abcdef123456.tmp',
                'encoder-legacy.webp.4242.abcdef123456.tmp',
            ] as $name) {
                $tmpFiles[] = $sourceDir.'/'.$name;
            }
        }

        foreach ($tmpFiles as $tmpFile) {
            if (! is_dir(\dirname($tmpFile))) {
                mkdir(\dirname($tmpFile), 0o777, true);
            }

            file_put_contents($tmpFile, 'half-written');
        }

        try {
            $generator->generate('localhost.dev');

            $staticMediaDir = $this->getStaticDir().'/media';
            self::assertFileExists($staticMediaDir);

            foreach (glob($staticMediaDir.'/{,*/}*.tmp', \GLOB_BRACE) ?: [] as $leaked) {
                self::fail('An image scratch file reached the build: '.$leaked);
            }
        } finally {
            $generator->setIncremental(false);
            foreach ($tmpFiles as $tmpFile) {
                if (is_file($tmpFile)) {
                    unlink($tmpFile);
                }
            }
        }
    }

    /**
     * @return Iterator<string, array{bool}>
     */
    public static function mediaBuildModeProvider(): Iterator
    {
        // mirror() copies the whole directory; the incremental path walks it file by
        // file instead, so each has to drop the throwaway on its own.
        yield 'full build' => [false];
        yield 'incremental build' => [true];
    }

    #[Group('serial')]
    public function testDownloadWithSymlink(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $container = self::getContainer();
        $siteRegistry = $container->get(SiteRegistry::class);
        $siteConfig = $siteRegistry->switchSite('localhost.dev')->get();
        $siteConfig->setCustomProperty('static_symlink', true);

        try {
            $generator = $this->getGenerator(MediaGenerator::class);
            $generator->generate('localhost.dev');

            $mediaDir = $this->getStaticDir().'/media';
            self::assertFileExists($mediaDir);

            $this->assertMediaFilesAccessible($mediaDir);
            $this->assertSymlinksAreRelative($mediaDir);
        } finally {
            $siteConfig->setCustomProperty('static_symlink', false);
        }
    }

    public function testSelectiveSymlinkMediaOnly(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $container = self::getContainer();
        $siteRegistry = $container->get(SiteRegistry::class);
        $siteConfig = $siteRegistry->switchSite('localhost.dev')->get();
        $siteConfig->setCustomProperty('static_symlink', ['media']);

        try {
            // Media should be symlinked
            $mediaGenerator = $this->getGenerator(MediaGenerator::class);
            $mediaGenerator->generate('localhost.dev');

            $mediaDir = $this->getStaticDir().'/media';
            self::assertFileExists($mediaDir);
            $this->assertMediaFilesAccessible($mediaDir);
            $this->assertContainsSymlinks($mediaDir);
            $this->assertSymlinksAreRelative($mediaDir);

            // Assets should be copied (not symlinked)
            $copierGenerator = $this->getGenerator(CopierGenerator::class);
            $copierGenerator->generate('localhost.dev');

            $assetsDir = $this->getStaticDir().'/assets';
            self::assertFileExists($assetsDir);
            self::assertFalse(is_link($assetsDir), 'Assets should be copied, not symlinked, when static_symlink is [media]');
        } finally {
            $siteConfig->setCustomProperty('static_symlink', false);
        }
    }

    public function testSelectiveSymlinkAssetsOnly(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $container = self::getContainer();
        $siteRegistry = $container->get(SiteRegistry::class);
        $siteConfig = $siteRegistry->switchSite('localhost.dev')->get();
        $siteConfig->setCustomProperty('static_symlink', ['assets']);

        try {
            // Media should be copied (not symlinked)
            $mediaGenerator = $this->getGenerator(MediaGenerator::class);
            $mediaGenerator->generate('localhost.dev');

            $mediaDir = $this->getStaticDir().'/media';
            self::assertFileExists($mediaDir);
            $this->assertMediaFilesAccessible($mediaDir);
            $this->assertContainsNoSymlinks($mediaDir);

            // Assets should be symlinked
            $copierGenerator = $this->getGenerator(CopierGenerator::class);
            $copierGenerator->generate('localhost.dev');

            $assetsDir = $this->getStaticDir().'/assets';
            self::assertFileExists($assetsDir);
            self::assertTrue(is_link($assetsDir), 'Assets should be symlinked when static_symlink is [assets]');
        } finally {
            $siteConfig->setCustomProperty('static_symlink', false);
        }
    }

    private function assertMediaFilesAccessible(string $dir): void
    {
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = $file->getPathname();
            if (is_link($path)) {
                self::assertFileExists($path, \sprintf('Broken symlink: %s -> %s', $path, (string) readlink($path)));
            }
        }
    }

    private function assertContainsSymlinks(string $dir): void
    {
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (is_link($file->getPathname())) {
                return;
            }
        }

        self::fail('Expected at least one symlink in '.$dir);
    }

    private function assertContainsNoSymlinks(string $dir): void
    {
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = $file->getPathname();
            self::assertFalse(is_link($path), \sprintf('Unexpected symlink: %s', $path));
        }
    }

    private function assertSymlinksAreRelative(string $dir): void
    {
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = $file->getPathname();
            if (is_link($path)) {
                $target = readlink($path);
                self::assertNotFalse($target);
                self::assertStringStartsNotWith('/', $target, \sprintf('Absolute symlink found: %s -> %s', $path, $target));
            }
        }
    }

    public function testPages(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $generator = $this->getGenerator(PagesGenerator::class);

        $generator->generate('localhost.dev');

        self::assertFileExists($this->getStaticDir().'/index.html');
    }

    public function testEventsAreDispatched(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $preEvents = [];
        $postEvents = [];

        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $dispatcher->addListener(StaticPreGenerateEvent::class, static function (StaticPreGenerateEvent $event) use (&$preEvents): void {
            $preEvents[] = $event;
        });
        $dispatcher->addListener(StaticPostGenerateEvent::class, static function (StaticPostGenerateEvent $event) use (&$postEvents): void {
            $postEvents[] = $event;
        });

        $application = new Application(self::$kernel); // @phpstan-ignore-line
        $command = $application->find('pw:static');
        $commandTester = new CommandTester($command);
        $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1]);

        self::assertCount(1, $preEvents, 'StaticPreGenerateEvent should be dispatched once per host');
        self::assertCount(1, $postEvents, 'StaticPostGenerateEvent should be dispatched once per host');
        self::assertSame('localhost.dev', $preEvents[0]->app->getMainHost());
        self::assertSame([], $postEvents[0]->errors);
        self::assertFalse($preEvents[0]->incremental);
    }

    public function testGeneratorBagResolvesAllBuiltinGenerators(): void
    {
        self::bootKernel();
        $bag = $this->getGeneratorBag();

        $generatorClasses = [
            PagesGenerator::class,
            CopierGenerator::class,
            MediaGenerator::class,
            HtaccessGenerator::class,
            ErrorPageGenerator::class,
            CNAMEGenerator::class,
            RedirectionManager::class,
        ];

        foreach ($generatorClasses as $generatorClass) {
            $generator = $bag->get($generatorClass);
            self::assertSame($generator::class, $generatorClass);
        }
    }

    public function testGeneratorBagThrowsOnUnknownGenerator(): void
    {
        self::bootKernel();
        $bag = $this->getGeneratorBag();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/not registered/');
        $bag->get('App\\NonExistent\\Generator');
    }

    public function testStaticAssetsCleanRemovesStaleFiles(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $container = self::getContainer();
        $siteRegistry = $container->get(SiteRegistry::class);
        $siteConfig = $siteRegistry->switchSite('localhost.dev')->get();
        $siteConfig->setCustomProperty('static_symlink', false);
        $siteConfig->setCustomProperty('static_assets_clean', true);

        try {
            $staticDir = $this->getStaticDir();
            $filesystem = new Filesystem();

            // First generation to create assets dir
            $generator = $this->getGenerator(CopierGenerator::class);
            $generator->generate('localhost.dev');
            self::assertFileExists($staticDir.'/assets');

            // Plant a stale file that doesn't exist in public/assets
            $staleFile = $staticDir.'/assets/old-hash-abc123.js';
            $filesystem->dumpFile($staleFile, 'stale content');
            self::assertFileExists($staleFile);

            // Regenerate with clean enabled — stale file should be gone
            $generator->generate('localhost.dev');
            self::assertFileDoesNotExist($staleFile, 'Stale file should be removed when static_assets_clean is true');
            self::assertFileExists($staticDir.'/assets');
        } finally {
            $siteConfig->setCustomProperty('static_symlink', false);
            $siteConfig->setCustomProperty('static_assets_clean', false);
        }
    }

    public function testStaleTempDirCleanup(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $staticDir = $this->getStaticDir();
        $filesystem = new Filesystem();

        // Create a stale temp dir (older than 1 hour)
        $staleTempDir = $staticDir.'~';
        $filesystem->mkdir($staleTempDir);
        touch($staleTempDir, time() - 7200);

        $staleBackupDir = $staticDir.'~~';
        $filesystem->mkdir($staleBackupDir);
        touch($staleBackupDir, time() - 7200);

        self::assertDirectoryExists($staleTempDir);
        self::assertDirectoryExists($staleBackupDir);

        $application = new Application(self::$kernel); // @phpstan-ignore-line
        $command = $application->find('pw:static');
        $commandTester = new CommandTester($command);
        $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1]);

        self::assertDirectoryDoesNotExist($staleTempDir, 'Stale temp dir should be cleaned up');
        self::assertDirectoryDoesNotExist($staleBackupDir, 'Stale backup dir should be cleaned up');
    }

    /**
     * The temp dir must not survive the atomic swap on the SiteConfig. The other
     * multi-run tests reboot the kernel between generations (they simulate separate
     * processes), so only an in-process second run catches the leak: it would take
     * `<dir>~` for the real static dir and leave `<dir>` frozen on the first export.
     */
    public function testStaticDirIsRestoredAfterTheAtomicSwap(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $staticDir = $this->getStaticDir();
        $siteConfig = self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev')->get();
        $staticAppGenerator = self::getContainer()->get(StaticAppGenerator::class);

        $staticAppGenerator->generate('localhost.dev');
        self::assertSame($staticDir, $siteConfig->getStr('static_dir'), 'the temp dir must not leak into the SiteConfig');

        // Drop the first export before regenerating: without this the file left by
        // the run above would satisfy the assertion even when the second generation
        // published into `<dir>~` instead.
        new Filesystem()->remove($staticDir.'/index.html');
        $staticAppGenerator->generate('localhost.dev');
        self::assertFileExists($staticDir.'/index.html');
    }

    public function testNativeGzipCompression(): void
    {
        $compressor = new Compressor();

        // Gzip should be available natively via zlib
        self::assertTrue(CompressionAlgorithm::Gzip->hasNativeSupport());

        $content = str_repeat('Hello World! This is test content for compression. ', 100);
        $compressed = CompressionAlgorithm::Gzip->nativeCompress($content);
        self::assertNotNull($compressed);
        self::assertLessThan(\strlen($content), \strlen($compressed));

        // Verify decompression produces original content
        $decompressed = gzdecode($compressed);
        self::assertIsString($decompressed);
        self::assertSame($content, $decompressed);
    }

    public function testNativeCompressionFallbackForMissingExtensions(): void
    {
        // Brotli and zstd are not installed as PHP extensions
        // nativeCompress should return null, not crash
        if (! \function_exists('brotli_compress')) {
            self::assertNull(CompressionAlgorithm::Brotli->nativeCompress('test'));
            self::assertFalse(CompressionAlgorithm::Brotli->hasNativeSupport());
        }

        if (! \function_exists('zstd_compress')) {
            self::assertNull(CompressionAlgorithm::Zstd->nativeCompress('test'));
            self::assertFalse(CompressionAlgorithm::Zstd->hasNativeSupport());
        }
    }

    public function testCompressorUsesNativeGzipInsteadOfProcess(): void
    {
        $tempFile = sys_get_temp_dir().'/pushword-compress-test-'.getmypid().'.html';
        file_put_contents($tempFile, '<html><body>Test content for native compression</body></html>');

        try {
            $compressor = new Compressor();
            $compressor->compress($tempFile, CompressionAlgorithm::Gzip);

            // Native compression is synchronous — file should exist immediately
            // (no need to call waitForCompressionToFinish for native)
            self::assertFileExists($tempFile.'.gz');

            $gzContent = file_get_contents($tempFile.'.gz');
            self::assertIsString($gzContent);
            $decompressed = gzdecode($gzContent);
            self::assertIsString($decompressed);
            self::assertSame(file_get_contents($tempFile), $decompressed);
        } finally {
            @unlink($tempFile);
            @unlink($tempFile.'.gz');
        }
    }

    public function testPreloadedPageSkipsDbQuery(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $generator = $this->getGenerator(PagesGenerator::class);
        $generator->generate('localhost.dev');

        // The static dir should have index.html — this proves the page was rendered
        // successfully using the pre-loaded page entity
        self::assertFileExists($this->getStaticDir().'/index.html');

        $content = file_get_contents($this->getStaticDir().'/index.html');
        self::assertNotEmpty($content);
        self::assertStringContainsString('Pushword', $content);
    }

    public function testContentUnchangedSkipsRewriteInIncremental(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();

        $application = new Application(self::$kernel); // @phpstan-ignore-line
        $command = $application->find('pw:static');
        $commandTester = new CommandTester($command);

        // First run (full)
        $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1]);

        $indexFile = $this->getStaticDir().'/index.html';
        self::assertFileExists($indexFile);

        // Set mtime to a known value
        touch($indexFile, time() + 100);
        clearstatcache();
        $originalMtime = filemtime($indexFile);

        // Reboot so the incremental run mirrors a real, separate command invocation
        // (avoids transient render state leaking from the full run; see
        // rebootStaticCommandTester).
        $commandTester = $this->rebootStaticCommandTester();

        // Incremental run — content is unchanged, file should NOT be rewritten
        $commandTester->execute(['host' => 'localhost.dev', '--workers' => 1, '--incremental' => true]);

        clearstatcache();
        $newMtime = filemtime($indexFile);
        self::assertSame($originalMtime, $newMtime, 'File should not be rewritten when content is unchanged in incremental mode');
    }

    #[Group('serial')]
    public function testParallelGenerationProducesSameOutput(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        $siteRegistry = $container->get(SiteRegistry::class);

        // Sequential run
        $seqDir = sys_get_temp_dir().'/pushword-static-seq-'.getmypid();
        $siteConfig = $siteRegistry->switchSite('localhost.dev')->get();
        $siteConfig->setCustomProperty('static_dir', $seqDir);
        $siteConfig->setCustomProperty('cache', 'none');
        $this->cleanupPidFiles();

        $application = new Application(self::$kernel); // @phpstan-ignore-line
        $command = $application->find('pw:static');
        $tester = new CommandTester($command);
        $tester->execute(['host' => 'localhost.dev', '--workers' => 1, '--format' => 'text']);

        $seqOutput = $tester->getDisplay();
        self::assertStringContainsString('success', $seqOutput, 'Sequential generation failed: '.$seqOutput);

        // Parallel run
        $parDir = sys_get_temp_dir().'/pushword-static-par-'.getmypid();
        $siteConfig->setCustomProperty('static_dir', $parDir);
        $this->cleanupPidFiles();

        $tester->execute(['host' => 'localhost.dev', '--workers' => 2, '--format' => 'text']);
        $parOutput = $tester->getDisplay();
        self::assertStringContainsString('success', $parOutput, 'Parallel generation failed: '.$parOutput);

        // Compare HTML file list (same pages generated)
        $seqFiles = $this->getHtmlFiles($seqDir);
        $parFiles = $this->getHtmlFiles($parDir);

        self::assertSame(array_keys($seqFiles), array_keys($parFiles), 'Parallel should produce same files as sequential');

        // Verify all parallel files have non-empty content
        foreach ($parFiles as $relativePath => $content) {
            self::assertNotEmpty($content, 'Empty content for '.$relativePath);
        }

        new Filesystem()->remove([$seqDir, $parDir]);
    }

    /**
     * Workers stamp state entries through their own path (generateSlugs → worker
     * state file → parent merge), separate from the sequential loop. If they
     * stamped a wrong or missing epoch, every page would read as stale on the
     * next incremental run and the "Skipped" branch would never be taken.
     */
    #[Group('serial')]
    public function testIncrementalAfterParallelBuildSkipsUnchangedPages(): void
    {
        self::bootKernel();

        $parDir = sys_get_temp_dir().'/pushword-static-par-incr-'.getmypid();
        $siteConfig = self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev')->get();
        $siteConfig->setCustomProperty('static_dir', $parDir);
        $siteConfig->setCustomProperty('cache', 'none');
        $this->cleanupPidFiles();

        $application = new Application(self::$kernel); // @phpstan-ignore-line
        $tester = new CommandTester($application->find('pw:static'));

        try {
            $tester->execute(['host' => 'localhost.dev', '--workers' => 2, '--format' => 'text']);
            self::assertStringContainsString('success', $tester->getDisplay(), 'Parallel build failed: '.$tester->getDisplay());
            $caddyfile = file_get_contents($parDir.'/.Caddyfile');
            $htaccess = file_get_contents($parDir.'/.htaccess');
            self::assertIsString($caddyfile);
            self::assertIsString($htaccess);

            $this->cleanupPidFiles();
            $tester->execute(['host' => 'localhost.dev', '--workers' => 2, '--incremental' => true, '--format' => 'text']);

            $output = $tester->getDisplay();
            self::assertStringContainsString('success', $output, 'Incremental run failed: '.$output);
            self::assertStringContainsString('Skipped localhost.dev/kitchen-sink (unchanged)', $output);
            self::assertStringNotContainsString('Generating localhost.dev/', $output);
            self::assertStringNotContainsString('[W0]', $output);
            self::assertSame($caddyfile, file_get_contents($parDir.'/.Caddyfile'));
            self::assertSame($htaccess, file_get_contents($parDir.'/.htaccess'));
        } finally {
            new Filesystem()->remove($parDir);
        }
    }

    #[Group('serial')]
    public function testParallelGenerationShowsWorkerPrefix(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $this->cleanupPidFiles();

        $application = new Application(self::$kernel); // @phpstan-ignore-line
        $command = $application->find('pw:static');
        $tester = new CommandTester($command);
        $tester->execute(['host' => 'localhost.dev', '--workers' => 2, '--format' => 'text']);

        $output = $tester->getDisplay();
        self::assertStringContainsString('[W0]', $output);
        self::assertStringContainsString('workers', $output);
        self::assertStringContainsString('success', $output);
    }

    /**
     * A worker killed by a signal writes nothing before dying, so its exit code
     * is everything the parent gets — reported as a bare number, every crash read
     * `failed (exit 139):` with nothing after the colon. `exit(139)` stands in for
     * the segfault here: Symfony reports a signaled child as 128 + the signal, so
     * a real SIGSEGV reaches this code as that same exit code and empty stderr.
     */
    public function testAFailedWorkerIsReportedWithWhatKilledItAndItsStderr(): void
    {
        self::bootKernel();
        $staticAppGenerator = self::getContainer()->get(StaticAppGenerator::class);

        $output = new BufferedOutput();
        $staticAppGenerator->setOutput($output);

        // A worker that dies leaves no state files behind, as here.
        $missing = sys_get_temp_dir().'/pushword-no-such-worker-file-'.getmypid().'.json';

        $workers = [];
        foreach ([0 => 'exit(139);', 1 => 'fwrite(STDERR, "PHP Fatal error: boom\n"); exit(255);'] as $i => $code) {
            $process = new Process(['php', '-r', $code]);
            $process->start();
            $workers[$i] = ['process' => $process, 'stateFile' => $missing, 'redirectionsFile' => $missing];
        }

        new ReflectionMethod(StaticAppGenerator::class, 'waitForWorkers')->invoke($staticAppGenerator, $workers);

        $errors = $staticAppGenerator->getErrors();
        self::assertCount(2, $errors);
        self::assertSame('Worker 0 failed (exit 139: Segmentation violation): no error output', $errors[0]);
        self::assertStringContainsString('Worker 1 failed (exit 255:', $errors[1]);
        self::assertStringContainsString('PHP Fatal error: boom', $errors[1]);

        // Stderr also reaches the operator while the build runs, not only after it.
        self::assertStringContainsString('[W1] PHP Fatal error: boom', $output->fetch());
    }

    /**
     * A page that fails to render is an error the worker records in its own
     * process. Unless the worker hands it back, the parent swaps the incomplete
     * export into place and reports success.
     */
    #[Group('serial')]
    public function testAPageFailingInAWorkerFailsTheBuild(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $staticDir = $this->getStaticDir();

        $probe = $this->makeProbePage('worker-failure-probe');
        $probe->template = '/page/no-such-template.html.twig';

        $em->persist($probe);
        $em->flush();

        try {
            $commandTester = $this->rebootStaticCommandTester();
            $commandTester->execute(['host' => 'localhost.dev', '--workers' => 2, '--format' => 'text']);

            $display = $commandTester->getDisplay();
            self::assertSame(1, $commandTester->getStatusCode(), $display);
            self::assertMatchesRegularExpression('#Worker \d failed \(exit 1: [^)]+\): An error occured when generating \[\S*/worker-failure-probe\]#', $display);
            self::assertStringNotContainsString('generated with success', $display);
            self::assertFileDoesNotExist($staticDir.'/index.html', 'an incomplete export must not be swapped into place');
        } finally {
            new Filesystem()->remove($staticDir.'~'); // aborted swap leaves the temp dir

            $resetEm = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $planted = self::getContainer()->get(PageRepository::class)
                ->findOneBy(['host' => 'localhost.dev', 'slug' => 'worker-failure-probe']);
            if (null !== $planted) {
                $resetEm->remove($planted);
                $resetEm->flush();
            }
        }
    }

    /**
     * A page that throws, rather than rendering a 500, is caught inside the
     * worker's chunk loop. That catch used to echo the message to stdout, which
     * the parent only relays, so the build still reported success.
     */
    public function testAPageThrowingInAWorkerChunkIsABuildError(): void
    {
        self::bootKernel();
        $this->overrideStaticDir();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        // The invalid slug survives normalization and makes URL or output path generation throw.
        $probe = $this->makeProbePage('../worker-throw-probe');
        self::assertSame('../worker-throw-probe', $probe->slug, 'slug normalization changed: pick another way to throw');
        $em->persist($probe);
        $em->flush();

        $scratch = sys_get_temp_dir().'/pushword-worker-throw-'.getmypid();
        $staticAppGenerator = $this->getStaticAppGenerator();

        try {
            /** @var PagesGenerator $pagesGenerator */
            $pagesGenerator = $this->getGenerator(PagesGenerator::class);
            ob_start();

            try {
                $pagesGenerator->generateSlugs([$probe->slug], $scratch.'.json', $scratch.'-redirections.json', 'localhost.dev');
            } finally {
                $stdout = (string) ob_get_clean();
            }

            $errors = $staticAppGenerator->getErrors();
            self::assertCount(1, $errors);
            self::assertStringStartsWith('Failed to generate localhost.dev/'.$probe->slug.': ', $errors[0]);
            self::assertStringNotContainsString('[ERROR]', $stdout);
        } finally {
            new Filesystem()->remove([$scratch.'.json', $scratch.'-redirections.json']);

            $resetEm = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $planted = self::getContainer()->get(PageRepository::class)
                ->findOneBy(['host' => 'localhost.dev', 'slug' => '../worker-throw-probe']);
            if (null !== $planted) {
                $resetEm->remove($planted);
                $resetEm->flush();
            }
        }
    }

    public function testStateMergeFromFile(): void
    {
        $tempDir = sys_get_temp_dir().'/pushword-state-merge-'.getmypid();
        new Filesystem()->mkdir($tempDir.'/var');

        try {
            $stateManager = new GenerationStateManager($tempDir);
            $stateManager->setLastGenerationTime('test.host');

            // Create a worker state file — page-b simulates a legacy entry written
            // before the epoch existed: it must read as stale whatever the epoch.
            $workerFile = $tempDir.'/var/.worker-0.json';
            file_put_contents($workerFile, json_encode([
                'test.host' => [
                    'pages' => [
                        'page-a' => ['generatedAt' => '2025-01-01T00:00:00+00:00', 'pageUpdatedAt' => '2025-01-01T00:00:00+00:00', 'epoch' => 'epoch-1'],
                        'page-b' => ['generatedAt' => '2025-01-01T00:00:00+00:00', 'pageUpdatedAt' => '2025-01-01T00:00:00+00:00'],
                    ],
                ],
            ]));

            $stateManager->mergeFromFile($workerFile);

            self::assertFalse($stateManager->needsRegeneration('test.host', 'page-a', new DateTimeImmutable('2025-01-01T00:00:00+00:00'), 'epoch-1'));
            self::assertTrue($stateManager->needsRegeneration('test.host', 'page-b', new DateTimeImmutable('2025-01-01T00:00:00+00:00'), 'epoch-1'));
            self::assertFileDoesNotExist($workerFile, 'Worker file should be cleaned up after merge');
        } finally {
            new Filesystem()->remove($tempDir);
        }
    }

    public function testRedirectionExportImport(): void
    {
        self::bootKernel();

        /** @var RedirectionManager $manager */
        $manager = $this->getGeneratorBag()->get(RedirectionManager::class);
        $manager->reset();
        $manager->add('/old', '/new', 301);
        $manager->add('/legacy', '/modern', 302);

        $tempFile = sys_get_temp_dir().'/pushword-redir-'.getmypid().'.json';

        try {
            $manager->exportToFile($tempFile);
            self::assertFileExists($tempFile);

            // Reset and import
            $manager->reset();
            self::assertSame([], $manager->get());

            $manager->importFromFile($tempFile);
            self::assertCount(2, $manager->get());
            self::assertSame('/old', $manager->get()[0][0]);
            self::assertSame('/new', $manager->get()[0][1]);
            self::assertFileDoesNotExist($tempFile, 'Import should clean up the file');
        } finally {
            @unlink($tempFile);
        }
    }

    private function cleanupPidFiles(): void
    {
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');
        $filesystem = new Filesystem();
        foreach (glob($projectDir.'/var/static-generator*.pid') ?: [] as $pid) {
            $filesystem->remove($pid);
        }
    }

    /**
     * @return array<string, string> relativePath => content
     */
    private function getHtmlFiles(string $dir): array
    {
        $files = [];
        $prefixLen = \strlen($dir) + 1;

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('html' !== $file->getExtension()) {
                continue;
            }

            $relativePath = substr($file->getPathname(), $prefixLen);
            $files[$relativePath] = (string) file_get_contents($file->getPathname());
        }

        ksort($files);

        return $files;
    }

    public function getGeneratorBag(): GeneratorBag
    {
        return self::getContainer()->get(GeneratorBag::class);
    }

    /**
     * HtmlMinifier's skip counter is process-wide, so hosts sharing a process
     * would each report their predecessors' pages if the notice did not take a
     * delta. Reported counts drive the "upgrade libxml" hint; an inflated one
     * would blame a healthy host for its neighbour's pages.
     */
    public function testMinificationNoticeReportsOnlyItsOwnPages(): void
    {
        $generator = $this->getGenerator(PagesGenerator::class);
        $notice = new ReflectionMethod(PageGenerator::class, 'minificationSkippedNotice');
        $reported = new ReflectionProperty(PageGenerator::class, 'minificationSkippedReported');

        $skipped = HtmlMinifier::$skippedOnBrokenLibxml;
        $reported->setValue($generator, 0);
        HtmlMinifier::$skippedOnBrokenLibxml = 0;

        try {
            self::assertNull($notice->invoke($generator), 'nothing skipped yet');

            HtmlMinifier::$skippedOnBrokenLibxml = 3;
            self::assertStringContainsString('3 page(s)', (string) $notice->invoke($generator));

            self::assertNull($notice->invoke($generator), 'a reported count must not be reported twice');

            HtmlMinifier::$skippedOnBrokenLibxml = 5;
            self::assertStringContainsString(
                '2 page(s)',
                (string) $notice->invoke($generator),
                'the next host reports its own delta, not the running total',
            );
        } finally {
            HtmlMinifier::$skippedOnBrokenLibxml = $skipped;
            $reported->setValue($generator, 0);
        }
    }
}
