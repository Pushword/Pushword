<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\Generator;

use ArrayObject;
use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Pushword\StaticGenerator\Event\StaticPageRenderedEvent;
use Pushword\StaticGenerator\Generator\AbstractGenerator;
use Pushword\StaticGenerator\Generator\PagesGenerator;
use Pushword\StaticGenerator\Generator\StaticPageRenderer;
use Pushword\StaticGenerator\StaticAppGenerator;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class StaticPageRendererTest extends KernelTestCase
{
    private const string PROBE_SLUG = 'static-link-collector-probe';

    protected function setUp(): void
    {
        parent::setUp();

        // KernelTestCase only shuts down the main kernel, not the render kernel.
        AbstractGenerator::$appKernel?->shutdown();
        AbstractGenerator::$appKernel = null;
    }

    protected function tearDown(): void
    {
        AbstractGenerator::$appKernel?->shutdown();
        AbstractGenerator::$appKernel = null;

        parent::tearDown();
    }

    public function testPagePagerAndFeedMatchHttpRendering(): void
    {
        self::bootKernel();
        self::getContainer()->get(PagesGenerator::class);
        $renderKernel = AbstractGenerator::getKernel();
        $renderer = $renderKernel->getContainer()->get(StaticPageRenderer::class);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $properties = $connection->fetchOne('SELECT custom_properties FROM media WHERE media = ?', ['1.jpg']);
        self::assertIsString($properties);

        // A licensed image exposes a leaked soft alt through its JSON-LD name.
        $connection->update('media', ['custom_properties' => '{"creditText":"Renderer test credit"}'], ['media' => '1.jpg']);

        try {
            $renderKernel->getContainer()->get('services_resetter')->reset();
            $previous = $this->syntheticPage('static-previous-image-caption', '{{ image("1.jpg", alt: "Previous page caption") }}');
            $previousResponse = $renderer->render(Request::create('/localhost.dev/'.$previous->slug), $previous);
            self::assertSame(200, $previousResponse->getStatusCode());
            self::assertStringContainsString('"name":"Previous page caption"', (string) $previousResponse->getContent());

            $parent = $this->pageWithChildren();

            foreach (['page', 'pager', 'feed'] as $kind) {
                $feed = 'feed' === $kind;
                $path = '/localhost.dev/'.$parent->getRealSlug().match ($kind) {
                    'pager' => '/2',
                    'feed' => '.xml',
                    default => '',
                };
                $httpRequest = Request::create($path);
                $httpRequest->attributes->set('_pushword_page', $parent);
                // Direct renders do not schedule Kernel::handle()'s automatic reset.
                // Both paths must start with clean services.
                $renderKernel->getContainer()->get('services_resetter')->reset();
                $expected = $renderKernel->handle($httpRequest);

                $renderKernel->getContainer()->get('services_resetter')->reset();
                $actual = $renderer->render(Request::create($path), $parent, $feed);

                self::assertSame($expected->getStatusCode(), $actual->getStatusCode());
                self::assertSame($expected->headers->get('content-type'), $actual->headers->get('content-type'));
                self::assertSame($expected->getContent(), $actual->getContent());
            }
        } finally {
            $connection->update('media', ['custom_properties' => $properties], ['media' => '1.jpg']);
            $renderKernel->getContainer()->get('services_resetter')->reset();
        }
    }

    /** Its pagers and its feed render the same body: a listener would do its work three times. */
    public function testOnlyThePageItselfIsAnnouncedAndOnlyDuringABuild(): void
    {
        self::bootKernel();
        self::getContainer()->get(PagesGenerator::class);
        $announced = $this->collectRenderedPages();
        $services = AbstractGenerator::getKernel()->getContainer();
        $page = $this->pageWithChildren();
        $path = '/localhost.dev/'.$page->getRealSlug();

        foreach ([['', false, 'epoch-1'], ['/2', false, 'epoch-1'], ['.xml', true, 'epoch-1'], ['', false, null]] as [$suffix, $feed, $epoch]) {
            $services->get('services_resetter')->reset();
            $services->get(StaticPageRenderer::class)->render(Request::create($path.$suffix), $page, $feed, $epoch);
        }

        self::assertSame([[$page->slug, 'epoch-1']], $announced->getArrayCopy());
    }

    /** A worker's own epoch may have moved since the build started: its pages carry the plan's. */
    public function testAWorkerAnnouncesItsPagesUnderTheEpochOfTheBuild(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $generator = $container->get(PagesGenerator::class);
        $generator->setStaticAppGenerator($container->get(StaticAppGenerator::class));
        $scratch = sys_get_temp_dir().'/pushword-worker-epoch-'.getmypid();
        $generator->setStaticDirOverride($scratch);
        $announced = $this->collectRenderedPages();

        try {
            ob_start();
            $generator->generateSlugs(['homepage'], $scratch.'/state.json', $scratch.'/redirections.json', 'localhost.dev', 'build-epoch', planned: true);
        } finally {
            ob_end_clean();
            new Filesystem()->remove($scratch);
        }

        self::assertSame([['homepage', 'build-epoch']], $announced->getArrayCopy());
    }

    private function pageWithChildren(): Page
    {
        $pages = self::getContainer()->get(PageRepository::class)->getPublishedPages('localhost.dev');
        $parent = array_find($pages, static fn (Page $page): bool => $page->hasChildrenPages());
        self::assertInstanceOf(Page::class, $parent);

        return $parent;
    }

    /** @return ArrayObject<int, array{string, string}> slug and epoch of each page announced from now on */
    private function collectRenderedPages(): ArrayObject
    {
        /** @var ArrayObject<int, array{string, string}> $announced */
        $announced = new ArrayObject();
        AbstractGenerator::getKernel()->getContainer()->get('event_dispatcher')->addListener(
            StaticPageRenderedEvent::class,
            static fn (StaticPageRenderedEvent $event) => $announced->append([$event->page->slug, $event->renderEpoch]),
        );

        return $announced;
    }

    public function testStaticPaginationFollowsOnlyTheNextPage(): void
    {
        self::bootKernel();
        $generator = self::getContainer()->get(PagesGenerator::class);
        $app = self::getContainer()->get(StaticAppGenerator::class);
        $generator->setStaticAppGenerator($app);
        $filesystem = new Filesystem();
        $dir = sys_get_temp_dir().'/static-pager-'.getmypid();
        $generator->setStaticDirOverride($dir);
        new ReflectionMethod(AbstractGenerator::class, 'init')->invoke($generator, 'localhost.dev');

        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $listing = $this->syntheticPage('static-listing', '{{ paginate(["First card", "Second card", "Last card"], 1).currentPageResults|first }}');
        $broken = $this->syntheticPage('static-broken', '<!-- pager:2 -->');
        $malformed = $this->syntheticPage('static-malformed', '<!-- pager:wrong -->');
        $numeric = $this->syntheticPage('static-listing/2', 'Real numeric page');
        $manager->persist($listing);
        $manager->persist($broken);
        $manager->persist($malformed);
        $manager->flush();

        try {
            $generator->generatePage($listing);
            self::assertSame('', implode("\n", $app->getErrors()));
            self::assertFileExists($dir.'/static-listing.html');
            self::assertFileDoesNotExist($dir.'/static-listing/1.html');
            self::assertFileExists($dir.'/static-listing/2.html');
            self::assertFileExists($dir.'/static-listing/3.html');
            self::assertFileDoesNotExist($dir.'/static-listing/4.html');
            self::assertStringContainsString('Second card', (string) file_get_contents($dir.'/static-listing/2.html'));
            $filesystem->remove($dir.'/static-listing/3.html');
            $generator->generatePage($listing);
            self::assertFileExists($dir.'/static-listing/3.html');

            // A repeated marker must stop the export before it requests the same URL again.
            $generator->generatePage($broken);
            $generator->generatePage($malformed);

            $manager->persist($numeric);
            $manager->flush();
            $filesystem->dumpFile($dir.'/static-listing/2.html', 'Previous publication');
            $generator->generatePage($listing);
            $errors = $app->getErrors();
            self::assertCount(3, $errors);
            self::assertStringContainsString('Invalid pager 2, expected 3', $errors[0]);
            self::assertStringContainsString('Invalid pager 0, expected 2', $errors[1]);
            self::assertStringContainsString('Pager conflicts with page static-listing/2', $errors[2]);
            self::assertSame('Previous publication', file_get_contents($dir.'/static-listing/2.html'));
        } finally {
            $generator->finishCompression();
            $filesystem->remove($dir);
            $manager->remove($listing);
            $manager->remove($broken);
            $manager->remove($malformed);
            $manager->remove($numeric);
            $manager->flush();
        }
    }

    public function testNonPageRouteIsRejected(): void
    {
        self::bootKernel();
        self::getContainer()->get(PagesGenerator::class);
        $renderer = AbstractGenerator::getKernel()->getContainer()->get(StaticPageRenderer::class);
        $page = self::getContainer()->get(PageRepository::class)->getPage('homepage', 'localhost.dev');
        self::assertInstanceOf(Page::class, $page);

        $this->expectException(LogicException::class);
        $renderer->render(Request::create('/localhost.dev/robots.txt'), $page);
    }

    public function testInlineTwigCanReadTheSyntheticRequest(): void
    {
        self::bootKernel();
        self::getContainer()->get(PagesGenerator::class);
        $renderKernel = AbstractGenerator::getKernel();
        $renderer = $renderKernel->getContainer()->get(StaticPageRenderer::class);

        $page = $this->syntheticPage('static-request-context', '{{ app.request.attributes.get("_route") }} / {{ app.request.attributes.get("pager") }}');

        $renderer->render(Request::create('/localhost.dev/static-request-context'), $page);
        self::assertSame('en', $page->locale);

        $renderKernel->getContainer()->get('services_resetter')->reset();
        $response = $renderer->render(Request::create('/localhost.dev/static-request-context/2'), $page);

        self::assertStringContainsString('custom_host_pushword_page / 2', (string) $response->getContent());
    }

    /**
     * The export renders every page in one process, without dispatching
     * kernel.request, so LinkCollectorResetListener never fires: the only thing
     * separating two pages is the services_resetter call PageGenerator makes.
     * Without it, the slugs one page links filter every later page's listings
     * (pages_list(excludeAlreadyLinked), exclude_linked, taxonomy card rows),
     * which silently empties whole sections of an exported site.
     */
    public function testLinksCollectedByOneRenderDoNotLeakIntoTheNext(): void
    {
        self::bootKernel();
        self::getContainer()->get(PagesGenerator::class);
        $renderKernel = AbstractGenerator::getKernel();
        $renderer = $renderKernel->getContainer()->get(StaticPageRenderer::class);

        $linking = $this->syntheticPage('static-link-collector-source', '<a href="/'.self::PROBE_SLUG.'">probe</a>');
        $listing = $this->syntheticPage('static-link-collector-listing', 'collected[{{ linked_slugs()|join(",") }}]');

        $renderKernel->getContainer()->get('services_resetter')->reset();
        $first = $renderer->render(Request::create('/localhost.dev/'.$linking->slug), $linking);
        self::assertStringContainsString(self::PROBE_SLUG, (string) $first->getContent(), 'the first page must link the probe slug');

        // Exactly what PageGenerator::saveAsStatic() runs between two exported pages.
        $renderKernel->getContainer()->get('services_resetter')->reset();
        $response = $renderer->render(Request::create('/localhost.dev/'.$listing->slug), $listing);

        // A measured empty, not an absent one: the marker proves linked_slugs() ran
        // on the second page, and the capture proves it came back with nothing.
        self::assertSame(1, preg_match('/collected\[(.*)]/', (string) $response->getContent(), $collected), 'the marker must render');
        self::assertSame('', $collected[1], 'the second exported page must inherit no link from the first');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testWorkerOnlyMapsTheRenderConnectionWhenEnabled(bool $enabled): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $generator = $container->get(PagesGenerator::class);
        $staticGenerator = $container->get(StaticAppGenerator::class);
        $generator->setStaticAppGenerator($staticGenerator);
        new ReflectionProperty(AbstractGenerator::class, 'params')->setValue(
            $generator,
            new ParameterBag(['pw.static_generator.sqlite_mmap' => $enabled]),
        );
        $scratch = sys_get_temp_dir().'/pushword-worker-mmap-'.getmypid();
        $generator->setStaticDirOverride($scratch);
        $renderManager = AbstractGenerator::getKernel()->getContainer()->get('doctrine.orm.entity_manager');
        $renderConnection = $renderManager->getConnection();
        $mainConnection = self::getContainer()->get('doctrine.orm.entity_manager')->getConnection();
        $sqlite = $renderConnection->getDatabasePlatform() instanceof SQLitePlatform;

        $previousSize = null;
        if ($sqlite) {
            $previousSize = $renderConnection->fetchOne('PRAGMA main.mmap_size');
            $mainSize = $mainConnection->fetchOne('PRAGMA main.mmap_size');
            // SQLite may be compiled without mmap support or with a lower limit.
            $renderConnection->executeStatement('PRAGMA main.mmap_size=268435456');
            $supportedSize = $renderConnection->fetchOne('PRAGMA main.mmap_size');
            $renderConnection->executeStatement('PRAGMA main.mmap_size=0');
            $disabledSize = $renderConnection->fetchOne('PRAGMA main.mmap_size');
        }

        try {
            ob_start();

            try {
                $generator->generateSlugs(['homepage'], $scratch.'/state.json', $scratch.'/redirections.json', 'localhost.dev', 'test-epoch', planned: true);
            } finally {
                ob_end_clean();
            }

            self::assertSame([], $staticGenerator->getErrors());
            self::assertFileExists($scratch.'/index.html');
            self::assertFileExists($scratch.'/state.json');
            if ($sqlite) {
                $expectedSize = $enabled && 'Linux' === \PHP_OS_FAMILY ? $supportedSize : $disabledSize;
                self::assertSame($expectedSize, $renderConnection->fetchOne('PRAGMA main.mmap_size'));
                self::assertSame($mainSize, $mainConnection->fetchOne('PRAGMA main.mmap_size'));
            }
        } finally {
            new Filesystem()->remove($scratch);
            if (\is_int($previousSize)) {
                $renderConnection->executeStatement('PRAGMA main.mmap_size='.$previousSize);
            }
        }
    }

    public function testSqliteMmapLeavesInMemoryDatabasesUnmapped(): void
    {
        self::bootKernel();
        $generator = self::getContainer()->get(PagesGenerator::class);
        new ReflectionProperty(AbstractGenerator::class, 'params')->setValue(
            $generator,
            new ParameterBag(['pw.static_generator.sqlite_mmap' => true]),
        );
        $connection = $this->createMock(Connection::class);
        $connection->method('getParams')->willReturn(['path' => ':memory:']);
        $connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $connection->expects(self::never())->method('executeStatement');
        $manager = self::createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);

        new ReflectionMethod(PagesGenerator::class, 'enableSqliteRenderMapping')->invoke($generator, $manager);
    }

    private function syntheticPage(string $slug, string $mainContent): Page
    {
        $page = new Page(false);
        $page->host = 'localhost.dev';
        $page->slug = $slug;
        $page->locale = '';
        $page->h1 = $slug;
        $page->createdAt = new DateTime('2 days ago');
        $page->publishedAt = new DateTime('2 days ago');
        $page->mainContent = $mainContent;

        return $page;
    }
}
