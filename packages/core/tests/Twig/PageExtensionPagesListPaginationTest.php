<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Twig;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Page;
use Pushword\Core\Router\PushwordRouteGenerator;
use Pushword\Core\Site\RequestContext;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Twig\PageExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * pages_list() paginating with maxPages must reach every pager page: "max" is the number
 * of cards per pager page, so the query has to fetch max * maxPages pages, not max.
 */
#[Group('integration')]
final class PageExtensionPagesListPaginationTest extends KernelTestCase
{
    private const string HOST = 'localhost.dev';

    private const string LISTING = 'pages-list-pager';

    private const string ALPHA_SLUG = 'pages-list-pager-alpha';

    private const string BRAVO_SLUG = 'pages-list-pager-bravo';

    private const string CHARLIE_SLUG = 'pages-list-pager-charlie';

    private const array ALL_SLUGS = [self::ALPHA_SLUG, self::BRAVO_SLUG, self::CHARLIE_SLUG];

    private const string SEARCH = 'slug:'.self::ALPHA_SLUG
        .' OR slug:'.self::BRAVO_SLUG
        .' OR slug:'.self::CHARLIE_SLUG;

    private KernelInterface $httpKernel;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->httpKernel = self::bootKernel();
        self::getContainer()->get(SiteRegistry::class)->switchSite(self::HOST);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        // Distinct publication dates: the default publishedAt order is then total, so each
        // pager page holds one known fixture instead of an arbitrary one.
        foreach (self::ALL_SLUGS as $index => $slug) {
            $this->createPage($slug, new DateTime('-'.($index + 1).' day'));
        }

        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        foreach ([...self::ALL_SLUGS, self::LISTING, self::LISTING.'/2026'] as $slug) {
            foreach ($this->entityManager->getRepository(Page::class)->findBy(['slug' => $slug]) as $page) {
                $this->entityManager->remove($page);
            }
        }

        $this->entityManager->flush();

        parent::tearDown();
    }

    private function createPage(string $slug, DateTime $publishedAt): Page
    {
        $page = new Page();
        $page->host = self::HOST;
        $page->locale = 'en';
        $page->slug = $slug;
        $page->h1 = 'Pager fixture '.$slug;
        $page->mainContent = 'Pager fixture content.';
        $page->publishedAt = $publishedAt;

        $this->entityManager->persist($page);

        return $page;
    }

    public function testRoutedPagination(): void
    {
        $listing = $this->createPage(self::LISTING, new DateTime('-1 week'));
        $listing->mainContent = '{{ pages_list("'.self::SEARCH.'", 1, maxPages: 3) }}';
        $this->entityManager->flush();
        self::getContainer()->get('services_resetter')->reset();

        foreach (self::ALL_SLUGS as $index => $slug) {
            $number = $index + 1;
            $path = '/'.self::LISTING.($number > 1 ? '/'.$number : '');
            $request = Request::create('https://'.self::HOST.$path);
            $response = $this->httpKernel->handle($request);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(self::LISTING, $request->attributes->get('slug'));
            self::assertSame($number, $request->attributes->getInt('pager', 1));
            $html = (string) $response->getContent();
            $crawler = new Crawler($html);
            self::assertSame([$slug], $this->slugsIn($html));
            self::assertSame(['https://'.self::HOST.$path], $crawler->filter('link[rel="canonical"]')->extract(['href']));
            self::assertSame(['https://'.self::HOST.$path], $crawler->filter('meta[property="og:url"]')->extract(['content']));
            self::assertSame($number < 3 ? 1 : 0, substr_count($html, '<!-- pager:'));
            $json = $crawler->filter('script[type="application/ld+json"]')->first()->text();
            /** @var array{itemListElement: list<array<string, mixed>>} $data */
            $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            $trail = $data['itemListElement'];
            self::assertCount($number > 1 ? 2 : 1, $trail);
            self::assertSame('https://'.self::HOST.'/'.self::LISTING, $trail[0]['item']);
            if ($number > 1) {
                self::assertStringContainsString('Page '.$number, $crawler->filter('title')->text());
                self::assertSame('/'.self::LISTING, $crawler->filter('nav[aria-label="breadcrumb"] a')->last()->attr('href'));
                self::assertSame('Page '.$number, $crawler->filter('nav[aria-label="breadcrumb"] [aria-current="page"]')->text());
                self::assertCount(0, $crawler->filter('link[hreflang]'));
                self::assertSame([
                    '@type' => 'ListItem', 'name' => 'Page '.$number,
                    'item' => 'https://'.self::HOST.$path, 'position' => 2,
                ], $trail[1] ?? null);
            }

            foreach (['prev' => $number - 1, 'next' => $number + 1] as $rel => $target) {
                $expected = '/'.self::LISTING.($target > 1 ? '/'.$target : '');
                $head = $crawler->filter('head link[rel="'.$rel.'"]');
                $links = $crawler->filter('nav a[rel="'.$rel.'"]');
                if ($target < 1 || $target > 3) {
                    self::assertCount(0, $head);
                    self::assertCount(0, $links);

                    continue;
                }

                self::assertSame([$expected], $links->extract(['href']));
                self::assertSame(['https://'.self::HOST.$expected], $head->extract(['href']));
            }
        }
    }

    public function testInvalidNumbersDoNotMaskRealSlugs(): void
    {
        $listing = $this->createPage(self::LISTING, new DateTime('-1 week'));
        $listing->mainContent = '{{ pages_list("'.self::SEARCH.'", 1, maxPages: 2) }}';
        $this->createPage(self::LISTING.'/2026', new DateTime('-1 week'));
        $this->entityManager->flush();
        self::getContainer()->get('services_resetter')->reset();
        foreach (['0' => 404, '1' => 404, '02' => 404, '3' => 404, '2026' => 200, '999999999999999999999' => 404] as $suffix => $status) {
            $url = 'https://'.self::HOST.'/'.self::LISTING.'/'.$suffix;
            self::assertSame($status, $this->httpKernel->handle(Request::create($url))->getStatusCode(), $url);
        }

        foreach (['missing-list/2', self::LISTING.'/2x'] as $slug) {
            $request = Request::create('https://'.self::HOST.'/'.$slug);
            self::assertSame(404, $this->httpKernel->handle($request)->getStatusCode());
            self::assertSame($slug, $request->attributes->get('slug'));
            self::assertFalse($request->attributes->has('pager'));
        }
    }

    public function testArrayPaginationWithoutControls(): void
    {
        $listing = $this->createPage(self::LISTING, new DateTime('-1 week'));
        $listing->mainContent = '{{ paginate(["First card", "Second card", "Third card"], 1, 2).currentPageResults|first }}';
        $this->entityManager->flush();
        self::getContainer()->get('services_resetter')->reset();
        $url = 'https://'.self::HOST.'/'.self::LISTING;
        $first = (string) $this->httpKernel->handle(Request::create($url))->getContent();
        self::assertStringContainsString('<!-- pager:2 -->', $first);
        self::assertSame([$url.'/2'], new Crawler($first)->filter('head link[rel="next"]')->extract(['href']));
        $last = (string) $this->httpKernel->handle(Request::create($url.'/2'))->getContent();
        self::assertStringContainsString('Second card', $last);
        self::assertStringNotContainsString('<!-- pager:', $last);
        self::assertSame(404, $this->httpKernel->handle(Request::create($url.'/3'))->getStatusCode());

        $this->onPager(1);
        self::assertSame(1, $this->ext()->paginate([], 10)->getNbPages());
        self::assertSame(1, self::getContainer()->get(RequestContext::class)->lastPager);
    }

    public function testCustomPagerAndMultipleLists(): void
    {
        $listing = $this->createPage(self::LISTING, new DateTime('-1 week'));
        $listing->mainContent = '{% set list = paginate(["A", "B", "C"], 1) %}{{ pager(list) }}'
            .'{{ pages_list("'.self::SEARCH.'", 1, maxPages: 2) }}';
        $this->entityManager->flush();
        self::getContainer()->get('services_resetter')->reset();
        $response = $this->httpKernel->handle(Request::create('https://'.self::HOST.'/'.self::LISTING.'/3'));
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getContent();
        self::assertSame([], $this->slugsIn($html));
        self::assertSame(['/'.self::LISTING.'/2'], new Crawler($html)->filter('nav a[rel="prev"]')->extract(['href']));
    }

    public function testHomepageAndPreviewUrls(): void
    {
        $urls = self::getContainer()->get(PushwordRouteGenerator::class);
        foreach ([0 => '/', 1 => '/', 2 => '/2'] as $number => $suffix) {
            self::assertSame($suffix, $urls->generate('homepage', pager: $number));
            self::assertSame('/'.self::HOST.rtrim($suffix, '/'), $urls->generate('homepage', pager: $number, host: self::HOST, forceUseCustomPath: true));
        }
    }

    public function testExplicitPagerRouteIsPreserved(): void
    {
        $page = $this->createPage(self::LISTING, new DateTime('-1 week'));
        $this->entityManager->flush();
        self::getContainer()->get(SiteRegistry::class)->setCurrentPage($page);
        $pager = $this->ext()->paginate(['a', 'b'], 1);
        $html = $this->ext()->renderPager($pager, [
            'routeName' => 'pushword_page',
            'routeParams' => ['slug' => 'other-list'],
        ]);
        self::assertStringContainsString('<!-- pager:2 -->', $html);
        self::assertStringStartsWith('/other-list?', (string) new Crawler($html)->filter('a[rel="next"]')->attr('href'));
    }

    private function ext(): PageExtension
    {
        return self::getContainer()->get(PageExtension::class);
    }

    /** Puts the renderer on pager page $pager, as the {pager} route parameter does in a request. */
    private function onPager(int $pager): void
    {
        self::getContainer()->get(RequestContext::class)
            ->setRequestContext(self::HOST, 'pushword_page', '', $pager);
    }

    /**
     * @return string[] the fixture slugs rendered in $html
     */
    private function slugsIn(string $html): array
    {
        return array_values(array_filter(
            self::ALL_SLUGS,
            static fn (string $slug): bool => str_contains($html, $slug),
        ));
    }

    /**
     * The regression: only "max" pages were fetched, so pager pages beyond the first had
     * nothing left to slice and rendered empty.
     */
    public function testEachPagerPageRendersItsOwnCard(): void
    {
        $rendered = [];
        foreach ([1, 2, 3] as $pager) {
            $this->onPager($pager);
            $rendered[$pager] = $this->slugsIn($this->ext()->renderPagesList(self::SEARCH, 1, maxPages: 3));
            self::assertCount(1, $rendered[$pager], 'Pager page '.$pager.' rendered no card.');
        }

        self::assertSame(
            self::ALL_SLUGS,
            array_merge(...array_values($rendered)),
            'Each pager page must render the next fixture, in publishedAt order.',
        );
    }

    /** Same expectation through the legacy array form: max: [perPage, maxPages]. */
    public function testLegacyArrayMaxReachesEveryPagerPage(): void
    {
        $this->onPager(2);

        self::assertSame([self::BRAVO_SLUG], $this->slugsIn($this->ext()->renderPagesList(self::SEARCH, [1, 3])));
    }

    /** maxPages caps the corpus: a 4th page must not be reachable when maxPages is 3. */
    public function testMaxPagesStillCapsTheNumberOfFetchedPages(): void
    {
        $this->onPager(1);

        // 3 fixtures, 2 per pager page, maxPages 1 => only the first 2 are ever listable.
        self::assertSame(
            [self::ALPHA_SLUG, self::BRAVO_SLUG],
            $this->slugsIn($this->ext()->renderPagesList(self::SEARCH, 2, maxPages: 1)),
        );
    }
}
