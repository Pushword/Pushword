<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Controller;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Cache\PageCacheSuppressor;
use Pushword\Core\Controller\FeedController;
use Pushword\Core\Controller\PageController;
use Pushword\Core\Controller\PageResolver;
use Pushword\Core\Controller\RobotsTxtController;
use Pushword\Core\Controller\SitemapController;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Core\Site\RequestContext;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Fragment\FragmentHandler;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;
use Twig\Error\Error as TwigError;

#[Group('integration')]
final class PageControllerTest extends KernelTestCase
{
    public function testShowHomepage(): void
    {
        $slug = 'homepage';
        $response = $this->getPageController()->show(Request::create($slug), $slug);
        $content = (string) $response->getContent();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $content);

        // Dynamic renders keep the admin-toolbar live block; only the static
        // export drops it (isStatic guard in page_default.html.twig).
        self::assertStringContainsString('admin/fragment/page-buttons', $content);
    }

    public function testDefaultPageWrapsItsContentInOneMainLandmark(): void
    {
        $response = $this->getPageController()->show(Request::create('homepage'), 'homepage');
        $crawler = new Crawler((string) $response->getContent());

        self::assertCount(1, $crawler->filter('main'));
        self::assertCount(1, $crawler->filter('main h1'));
        self::assertCount(0, $crawler->filter('main nav, main footer'));
    }

    /** Three requests on every page view, on sites that hold no diagram at all. */
    public function testMermaidIsLeftToTheScriptThatLooksForADiagram(): void
    {
        $response = $this->getPageController()->show(Request::create('homepage'), 'homepage');
        $crawler = new Crawler((string) $response->getContent());

        self::assertCount(0, $crawler->filter('link[href*="mermaid"], script[src*="mermaid"]'));
        self::assertStringContainsString("import('/bundles/pushwordcore/mermaid/front.js?v=", $crawler->filter('script[type="module"]')->text(normalizeWhitespace: false));
    }

    public function testThemeContentBringingItsOwnMainIsNotWrappedAgain(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);
        $context = self::getContainer()->get(RequestContext::class);
        $page = $this->createFeedPage('own-main', 'Own main');
        $context->currentPage = $page;

        $html = $twig->createTemplate(
            "{% extends '@Pushword/page/page_default.html.twig' %}{% block content %}<main id=\"theme\">Theme</main>{% endblock %}",
        )->render(['page' => $page, ...$context->currentSite->getParamsForRendering(), 'isStatic' => true]);

        $main = new Crawler($html)->filter('main');
        self::assertCount(1, $main);
        self::assertSame('theme', $main->attr('id'));
    }

    public function testPageAndBaseHtmlFollowTextDirection(): void
    {
        $twig = self::getContainer()->get(Environment::class);
        $context = self::getContainer()->get(RequestContext::class);
        $page = $this->createFeedPage('direction', 'Direction');
        $page->locale = 'ar-AE';
        $html = $twig->load('@Pushword/page/page_default.html.twig')->renderBlock('html_opener', ['page' => $page]);
        self::assertStringContainsString('lang="ar-AE"', $html);
        self::assertStringContainsString('dir="rtl"', $html);
        $page->setCustomProperty('htmlOpenerAttr', ['dir' => 'ltr']);
        $html = $twig->load('@Pushword/page/page_default.html.twig')->renderBlock('html_opener', ['page' => $page]);
        self::assertStringContainsString('dir="ltr"', $html);
        self::assertStringNotContainsString('rtl', $html);

        $base = $twig->load('@Pushword/base.html.twig');
        $context->currentPage = null;
        $context->currentSite->setCustomProperty('locale', 'ar');
        self::assertStringContainsString('lang="ar" dir="rtl"', $base->renderBlock('html_opener'));
        $context->currentSite->setCustomProperty('locale', 'en');
        self::assertSame('<html lang="en">', trim($base->renderBlock('html_opener')));
    }

    public function testShowAnotherPage(): void
    {
        $slug = 'kitchen-sink';
        $response = $this->getPageController()->show(Request::create($slug), $slug);
        // file_put_contents('debug.html', $response->getContent());
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $slug = 'kitchen-sink';
        $this->expectException(NotFoundHttpException::class);
        $response = $this->getPageController()->show(Request::create('/en/'.$slug), '/en/'.$slug);
        self::assertSame(404, $response->getStatusCode());
    }

    public function testDraftIsVisibleOnlyToEditors(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $page = $this->createFeedPage('private-draft', 'Private draft');
        $page->publishedAt = null;

        $em->persist($page);
        $em->flush();

        $tokenStorage = self::getContainer()->get(TokenStorageInterface::class);

        try {
            $resolver = self::getContainer()->get(PageResolver::class);
            $anonymousPage = $resolver->findPageOr404(Request::create('/private-draft'), 'private-draft');
            self::assertNull($anonymousPage);

            $editor = new User()->setRoles(['ROLE_EDITOR']);
            $editor->email = 'draft-editor@example.tld';
            $tokenStorage->setToken(new UsernamePasswordToken($editor, 'main', $editor->getRoles()));

            $resolvedPage = $resolver->findPageOr404(Request::create('/private-draft'), 'private-draft');
            self::assertInstanceOf(Page::class, $resolvedPage);
            self::assertSame($page->id, $resolvedPage->id);
        } finally {
            $tokenStorage->setToken(null);
            $em->remove($page);
            $em->flush();
        }
    }

    public function testCustomHostRouteWithUnknownHostReturns404(): void
    {
        // /wp-aothait.php matches the custom-host route ({host}=wp-aothait.php, slug='')
        // but resolves to no configured site → cheap 404 instead of the default homepage.
        $request = Request::create('/wp-aothait.php');
        $request->attributes->set('host', 'wp-aothait.php');

        $this->expectException(NotFoundHttpException::class);
        $this->getPageController()->show($request, '');
    }

    public function testCustomHostRouteWithKnownHostIsServed(): void
    {
        // A configured host in the {host} segment must still resolve and serve.
        $request = Request::create('/localhost.dev');
        $request->attributes->set('host', 'localhost.dev');

        $response = $this->getPageController()->show($request, '');
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testShowRedirectsFromRedirectFrom(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $destination = new Page();
        $destination->h1 = 'Redirect Destination';
        $destination->slug = 'redirect-from-destination';
        $destination->locale = 'en';
        $destination->host = 'localhost.dev';
        $destination->createdAt = new DateTime();
        $destination->updatedAt = new DateTime();
        $destination->mainContent = 'Destination content';
        $destination->redirectFrom = ['old-incoming' => 301, 'editable-permanent' => 308];

        $em->persist($destination);
        $em->flush();

        try {
            $response = $this->getPageController()->show(Request::create('/old-incoming'), 'old-incoming');
            self::assertSame(Response::HTTP_MOVED_PERMANENTLY, $response->getStatusCode());
            self::assertStringContainsString('redirect-from-destination', (string) $response->headers->get('location'));
            self::assertFalse($response->headers->hasCacheControlDirective('private'));

            $response = $this->getPageController()->show(Request::create('/editable-permanent'), 'editable-permanent');
            self::assertSame(Response::HTTP_PERMANENTLY_REDIRECT, $response->getStatusCode());
            self::assertStringContainsString('redirect-from-destination', (string) $response->headers->get('location'));
            self::assertSame('no-cache, private', $response->headers->get('Cache-Control'));
        } finally {
            $em->remove($destination);
            $em->flush();
        }
    }

    public function testShowFeed(): void
    {
        $slug = 'homepage';
        $response = $this->getFeedController()->show(Request::create('/'.$slug.'.xml'), $slug);
        self::assertSame(Response::HTTP_MOVED_PERMANENTLY, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testShowMainFeed(): void
    {
        $response = $this->getFeedController()->showMain(Request::create('/feed.xml'));
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('application/rss+xml; charset=UTF-8', $response->headers->get('Content-Type'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function advertisedFeedLocales(): iterable
    {
        yield 'primary locale' => ['homepage', 'feed.xml'];
        yield 'configured secondary locale' => ['fr/homepage', 'fr/feed.xml'];
        yield 'locale absent from the site feed list' => ['fr-ca/homepage', 'feed.xml'];
    }

    #[DataProvider('advertisedFeedLocales')]
    public function testPageAdvertisesItsLocaleFeed(string $slug, string $feedUri): void
    {
        $response = $this->getPageController()->show(Request::create('/'.$slug), $slug);
        $page = new Crawler((string) $response->getContent());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('https://localhost.dev/'.$feedUri, $page->filter('link[rel="alternate"][type="application/rss+xml"]')->attr('href'));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function mainFeedLocales(): iterable
    {
        yield 'unprefixed request' => ['', 'fr', 'feed.xml', 'fr/homepage'];
        yield 'primary locale requested by the static generator' => ['fr/', 'fr', 'feed.xml', 'fr/homepage'];
        yield 'Symfony default as secondary locale' => ['en/', 'en', 'en/feed.xml', 'kitchen-sink'];
        yield 'regional locale' => ['fr-CA/', 'fr-CA', 'fr-CA/feed.xml', 'fr-ca/homepage'];
    }

    #[DataProvider('mainFeedLocales')]
    public function testMainFeedUsesSiteAndRouteLocales(string $prefix, string $locale, string $feedUri, string $itemSlug): void
    {
        $site = self::getContainer()->get(RequestContext::class)->currentSite;
        $previousLocale = $site->locale;
        $site->setCustomProperty('locale', 'fr');
        $request = Request::create('/'.$prefix.'feed.xml');
        if ('' !== $prefix) {
            $request->attributes->set('_locale', $prefix);
            $request->setLocale($prefix);
        }

        try {
            $content = (string) $this->getFeedController()->showMain($request)->getContent();

            self::assertStringContainsString('href="https://localhost.dev/'.$feedUri.'"', $content);
            self::assertStringContainsString('<guid>https://localhost.dev/'.$itemSlug.'</guid>', $content);
            self::assertSame($locale, $request->getLocale());
        } finally {
            $site->setCustomProperty('locale', $previousLocale);
        }
    }

    public function testMainFeedWithoutAHomepageIsNotFound(): void
    {
        self::getContainer()->get(RequestContext::class)->switchSite('pushword.piedweb.com');

        $this->expectException(NotFoundHttpException::class);
        $this->getFeedController()->showMain(Request::create('/feed.xml'));
    }

    public function testMainFeedUsesTheLocalizedHomepageAndListsItsFiveNewestArticles(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->beginTransaction();

        try {
            self::getContainer()->get(PageCacheSuppressor::class)->suppress(function () use ($em): void {
                foreach (['de', 'de/one', 'de/two', 'de/three', 'de/four', 'de/five'] as $index => $slug) {
                    $page = $this->createFeedPage($slug, $slug);
                    $page->locale = 'de';
                    $page->publishedAt = new DateTime((6 - $index).' days ago');
                    $em->persist($page);
                }

                $em->flush();
            });

            $request = Request::create('/de/feed.xml');
            $request->attributes->set('_locale', 'de/');
            $content = (string) $this->getFeedController()->showMain($request)->getContent();
        } finally {
            $em->rollback();
        }

        $feed = new Crawler($content);
        self::assertSame('https://localhost.dev/de', $feed->filterXPath('//channel/link')->text());
        self::assertSame(
            ['five', 'four', 'three', 'two', 'one'],
            $feed->filterXPath('//channel/item/guid')->each(static fn (Crawler $guid): string => basename($guid->text())),
        );
    }

    /**
     * A per-page feed passes no `pages`, so the template falls back to the raw
     * childrenPages — the noindex filter in the template is the only one there,
     * unlike the main feed which is already filtered by getIndexablePagesQuery().
     */
    public function testPerPageFeedDropsNoindexChildrenWhateverTheDirectiveList(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $parent = $this->createFeedPage('feed-parent', 'Feed Parent');
        $em->persist($parent);

        $listed = $this->createFeedPage('feed-listed-child', 'Listed Child');
        $listed->parentPage = $parent;

        $em->persist($listed);

        $hidden = $this->createFeedPage('feed-noindex-child', 'Hidden Child');
        $hidden->parentPage = $parent;
        $hidden->metaRobots = 'noindex, noarchive';

        $em->persist($hidden);

        $em->flush();
        // childrenPages is EXTRA_LAZY and inverse: assigning parentPage never touched the
        // collection the identity map still holds, and it would read as empty.
        $em->clear();

        try {
            $response = $this->getFeedController()->show(Request::create('/feed-parent.xml'), 'feed-parent');
            $content = (string) $response->getContent();

            self::assertSame('application/rss+xml; charset=UTF-8', $response->headers->get('Content-Type'));
            self::assertStringContainsString('Listed Child', $content);
            self::assertStringNotContainsString('Hidden Child', $content);
        } finally {
            $repository = $em->getRepository(Page::class);
            foreach (['feed-noindex-child', 'feed-listed-child', 'feed-parent'] as $slug) {
                $page = $repository->findOneBy(['slug' => $slug]);
                if ($page instanceof Page) {
                    $em->remove($page);
                }
            }

            $em->flush();
        }
    }

    private function createFeedPage(string $slug, string $h1): Page
    {
        $page = new Page();
        $page->h1 = $h1;
        $page->slug = $slug;
        $page->locale = 'en';
        $page->host = 'localhost.dev';
        $page->createdAt = new DateTime();
        $page->updatedAt = new DateTime();
        $page->mainContent = 'content';

        return $page;
    }

    public function testShowSitemap(): void
    {
        $response = $this->getSitemapController()->show(Request::create('/sitemap.xml'), 'xml');
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testSitemapForALocaleWithoutPagesIsNotFound(): void
    {
        $request = Request::create('/de/sitemap.xml');
        $request->attributes->set('_locale', 'de/');

        $this->expectException(NotFoundHttpException::class);
        $this->getSitemapController()->show($request, 'xml');
    }

    public function testSitemapUsesTheCurrentSiteLocaleWhenTheRouteHasNoLocale(): void
    {
        $request = Request::create('/sitemap.xml');
        self::assertSame('en', $request->getLocale());

        $content = $this->renderSitemapForSiteLocale($request, 'fr');

        self::assertStringContainsString('<loc>https://localhost.dev/fr/homepage</loc>', $content);
        self::assertStringNotContainsString('<loc>https://localhost.dev/</loc>', $content);
    }

    public function testSitemapUsesTheLocaleSpecifiedByTheRoute(): void
    {
        $request = Request::create('/en/sitemap.xml');
        $request->attributes->set('_locale', 'en/');

        $content = $this->renderSitemapForSiteLocale($request, 'fr');

        self::assertStringContainsString('<loc>https://localhost.dev/</loc>', $content);
        self::assertStringNotContainsString('<loc>https://localhost.dev/fr/homepage</loc>', $content);
    }

    /**
     * Test that sitemap hreflang URLs use the correct host for same-host multi-locale translations.
     * Fixtures: homepage (en, localhost.dev) ↔ fr/homepage (fr, localhost.dev) ↔ fr-ca/homepage (fr-CA, localhost.dev).
     */
    public function testSitemapHreflangSameHost(): void
    {
        $response = $this->getSitemapController()->show(Request::create('/sitemap.xml'), 'xml');
        $content = (string) $response->getContent();

        // The EN homepage should have hreflang links to FR and FR-CA, all on localhost.dev
        self::assertStringContainsString('hreflang="en"', $content);
        self::assertStringContainsString('hreflang="fr"', $content);

        // All hreflang URLs for same-host translations must use the same base URL
        self::assertStringContainsString('hreflang="fr" href="https://localhost.dev/fr/homepage"', $content);
        // The self-referencing hreflang for EN homepage
        self::assertStringContainsString('hreflang="en" href="https://localhost.dev/"', $content);

        // Must NOT have wrong cross-host URLs (the bug we fixed)
        self::assertStringNotContainsString('hreflang="fr" href="https://admin-block-editor.test', $content);
    }

    /**
     * Test that sitemap hreflang URLs use the correct host for cross-host translations.
     */
    public function testSitemapHreflangCrossHost(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        // Create a page on localhost.dev with a translation on admin-block-editor.test
        $enPage = new Page();
        $enPage->h1 = 'Cross-host EN';
        $enPage->slug = 'cross-host-test';
        $enPage->locale = 'en';
        $enPage->host = 'localhost.dev';
        $enPage->createdAt = new DateTime();
        $enPage->updatedAt = new DateTime();
        $enPage->mainContent = 'English page';

        $dePage = new Page();
        $dePage->h1 = 'Cross-host DE';
        $dePage->slug = 'cross-host-test-de';
        $dePage->locale = 'de';
        $dePage->host = 'admin-block-editor.test';
        $dePage->createdAt = new DateTime();
        $dePage->updatedAt = new DateTime();
        $dePage->mainContent = 'German page';

        $enPage->addTranslation($dePage);

        $em->persist($enPage);
        $em->persist($dePage);
        $em->flush();

        try {
            $response = $this->getSitemapController()->show(Request::create('/sitemap.xml'), 'xml');
            $content = (string) $response->getContent();

            // The EN page's hreflang for DE must point to admin-block-editor.test, not localhost.dev
            self::assertStringContainsString(
                'hreflang="de" href="https://admin-block-editor.test/cross-host-test-de"',
                $content,
            );
            // Self-referencing hreflang must point to localhost.dev
            self::assertStringContainsString(
                'hreflang="en" href="https://localhost.dev/cross-host-test"',
                $content,
            );
        } finally {
            // Re-fetch entities since they may have been detached
            $enPage = $em->getRepository(Page::class)->findOneBy(['slug' => 'cross-host-test']);
            $dePage = $em->getRepository(Page::class)->findOneBy(['slug' => 'cross-host-test-de']);
            if (null !== $enPage && null !== $dePage) {
                $enPage->removeTranslation($dePage);
                $em->remove($dePage);
                $em->remove($enPage);
                $em->flush();
            }
        }
    }

    /**
     * The sitemap preloads translations in a joined query that returns one row per
     * translation: a page with several must still be one <url> carrying every hreflang.
     * Fixtures: homepage (en) ↔ fr/homepage (fr) ↔ fr-ca/homepage (fr-CA).
     */
    public function testSitemapListsAPageWithSeveralTranslationsOnceWithAllItsHreflangLinks(): void
    {
        $content = (string) $this->getSitemapController()->show(Request::create('/sitemap.xml'), 'xml')->getContent();

        self::assertSame(1, substr_count($content, '<loc>https://localhost.dev/</loc>'), $content);
        self::assertSame(1, preg_match('#<loc>https://localhost\.dev/</loc>(.*?)</url>#s', $content, $homepageUrl));
        self::assertStringContainsString('hreflang="fr" href="https://localhost.dev/fr/homepage"', $homepageUrl[1]);
        self::assertStringContainsString('hreflang="fr-CA" href="https://localhost.dev/fr-ca/homepage"', $homepageUrl[1]);
    }

    /**
     * An hreflang pointing to a page robots cannot index is ignored, and breaks the
     * reciprocity of its cluster. The visible switcher is for visitors: only a
     * translation that is not online leaves it.
     */
    public function testOnlyIndexableTranslationsAreListedAsHreflang(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->beginTransaction();

        try {
            self::getContainer()->get(PageCacheSuppressor::class)->suppress(function () use ($em): void {
                $source = $this->createFeedPage('hreflang-source', 'Source');
                $translations = [];
                foreach (['fr', 'de', 'es', 'pt', 'it', 'nl'] as $locale) {
                    $translations[$locale] = $this->createFeedPage('hreflang-'.$locale, 'Translation '.$locale);
                    $translations[$locale]->locale = $locale;
                }

                $translations['de']->metaRobots = 'noindex, follow';
                $translations['es']->publishedAt = null;
                $translations['pt']->publishedAt = new DateTime('+1 day');
                $translations['it']->mainContent = 'Location: https://example.tld/it';
                $translations['nl']->variantOf = $translations['fr'];

                foreach ($translations as $translation) {
                    $source->addTranslation($translation);
                    $em->persist($translation);
                }

                $em->persist($source);
                $em->flush();
            });

            $html = (string) $this->getPageController()->show(Request::create('/hreflang-source'), 'hreflang-source')->getContent();
            $sitemap = (string) $this->getSitemapController()->show(Request::create('/sitemap.xml'), 'xml')->getContent();
        } finally {
            $em->rollback();
        }

        $crawler = new Crawler($html);
        self::assertSame(['en', 'fr'], $crawler->filter('link[hreflang]')->extract(['hreflang']));
        self::assertSame(['fr', 'de', 'it', 'nl'], $crawler->filter('footer a[hreflang]')->extract(['hreflang']));

        self::assertSame(1, preg_match('#<loc>https://localhost\.dev/hreflang-source</loc>(.*?)</url>#s', $sitemap, $url), $sitemap);
        self::assertSame(2, substr_count($url[1], 'hreflang='), $url[1]);
        self::assertStringContainsString('hreflang="en" href="https://localhost.dev/hreflang-source"', $url[1]);
        self::assertStringContainsString('hreflang="fr" href="https://localhost.dev/hreflang-fr"', $url[1]);
    }

    /** The switcher is read on the host of the page: a translation served elsewhere needs its own. */
    public function testTheLanguageLinksLeadToTheHostOfEachTranslation(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->beginTransaction();

        try {
            self::getContainer()->get(PageCacheSuppressor::class)->suppress(function () use ($em): void {
                $source = $this->createFeedPage('switcher-source', 'Source');
                $sameHost = $this->createFeedPage('switcher-fr', 'Same host');
                $sameHost->locale = 'fr';
                $otherHost = $this->createFeedPage('switcher-de', 'Other host');
                $otherHost->locale = 'de';
                $otherHost->host = 'admin-block-editor.test';

                foreach ([$sameHost, $otherHost] as $translation) {
                    $source->addTranslation($translation);
                    $em->persist($translation);
                }

                $em->persist($source);
                $em->flush();
            });

            $html = (string) $this->getPageController()->show(Request::create('/switcher-source'), 'switcher-source')->getContent();
        } finally {
            $em->rollback();
        }

        self::assertSame(
            ['/switcher-fr', 'https://admin-block-editor.test/switcher-de'],
            new Crawler($html)->filter('footer a[hreflang]')->extract(['href']),
        );
    }

    /** Not even the self-reference is left in the sitemap: it would be a cluster of one. */
    public function testSitemapHasNoHreflangWhenNoTranslationIsIndexable(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->beginTransaction();

        try {
            self::getContainer()->get(PageCacheSuppressor::class)->suppress(function () use ($em): void {
                $source = $this->createFeedPage('hreflang-alone', 'Source');

                $translation = $this->createFeedPage('hreflang-alone-de', 'Translation');
                $translation->locale = 'de';
                $translation->metaRobots = 'noindex';
                $source->addTranslation($translation);

                $em->persist($source);
                $em->persist($translation);
                $em->flush();
            });

            $sitemap = (string) $this->getSitemapController()->show(Request::create('/sitemap.xml'), 'xml')->getContent();
        } finally {
            $em->rollback();
        }

        self::assertSame(1, preg_match('#<loc>https://localhost\.dev/hreflang-alone</loc>(.*?)</url>#s', $sitemap, $url), $sitemap);
        self::assertStringNotContainsString('hreflang=', $url[1]);
    }

    /**
     * sitemap.txt goes through the same query and translations preload: newest first,
     * one line per page however many translations it has. Pages are inserted out of
     * date order so an id-ordered result cannot pass.
     */
    public function testSitemapTxtListsEachPageOnceNewestFirst(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->beginTransaction();

        try {
            self::getContainer()->get(PageCacheSuppressor::class)->suppress(function () use ($em): void {
                $mid = $this->createFeedPage('sitemap-order-mid', 'Mid');
                $mid->publishedAt = new DateTime('2 days ago');

                $em->persist($mid);

                foreach (['fr', 'de'] as $locale) {
                    $translation = $this->createFeedPage('sitemap-order-mid-'.$locale, 'Mid '.$locale);
                    $translation->locale = $locale;
                    $mid->addTranslation($translation);
                    $em->persist($translation);
                }

                $old = $this->createFeedPage('sitemap-order-old', 'Old');
                $old->publishedAt = new DateTime('3 days ago');

                $em->persist($old);

                $new = $this->createFeedPage('sitemap-order-new', 'New');
                $new->publishedAt = new DateTime('1 day ago');

                $em->persist($new);

                $em->flush();
            });

            $content = (string) $this->getSitemapController()->show(Request::create('/sitemap.txt'), 'txt')->getContent();
        } finally {
            $em->rollback();
        }

        $lines = array_map(trim(...), explode("\n", $content));

        self::assertSame(
            ['https://localhost.dev/sitemap-order-new', 'https://localhost.dev/sitemap-order-mid', 'https://localhost.dev/sitemap-order-old'],
            array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, '/sitemap-order-'))),
            $content,
        );
        // The fixture homepage has two translations.
        self::assertSame(1, array_count_values($lines)['https://localhost.dev/'] ?? 0, $content);
    }

    public function testShowRobotsTxt(): void
    {
        $robotsTxtController = self::getContainer()->get(RobotsTxtController::class);

        $response = $robotsTxtController->show(); // Request::create('/robots.txt')
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testDateShortcodeResolvedInMetaAndAlt(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $media = $em->getRepository(Media::class)->findOneBy([]);

        $page = new Page();
        $page->h1 = 'Escapade en date(Y)';
        $page->slug = 'date-shortcode-test';
        $page->title = 'Voyage en date(Y)';
        $page->setSearchExcerpt('Une escapade inoubliable en date(Y).');
        $page->locale = 'en';
        $page->createdAt = new DateTime();
        $page->updatedAt = new DateTime();
        $page->mainContent = 'Content here';
        if (null !== $media) {
            $page->setMainImage($media);
        }

        $em->persist($page);
        $em->flush();

        $response = $this->getPageController()->show(
            Request::create('/date-shortcode-test'),
            'date-shortcode-test',
        );

        $content = (string) $response->getContent();

        self::assertStringNotContainsString('date(Y)', $content);
        self::assertStringContainsString(date('Y'), $content);

        $em->remove($page);
        $em->flush();
    }

    public function testYearsSinceShortcodesResolveInPublicPage(): void
    {
        $page = new Page();
        $page->slug = 'years-since-shortcode-test';
        $page->host = 'localhost.dev';
        $page->locale = 'en';
        $page->createdAt = new DateTime();
        $page->updatedAt = new DateTime();
        $page->h1 = 'Experience: yearsSince(2014) years';
        $page->setSearchExcerpt('Association: yearsSince(2014-01-01) years');
        $page->mainContent = 'yearsSince(2014) / yearsSince(2014-01-01) years';

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($page);
        $em->flush();

        try {
            $response = $this->getPageController()->show(Request::create('/'.$page->slug), $page->slug);
            $content = (string) $response->getContent();
            $years = (int) date('Y') - 2014;

            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
            self::assertStringNotContainsString('yearsSince(', $content);
            self::assertStringContainsString('Experience: '.$years.' years', $content);
            self::assertStringContainsString('content="Association: '.$years.' years"', $content);
            self::assertStringContainsString($years.' / '.$years.' years', $content);
        } finally {
            $this->removePage($page);
        }
    }

    public function testDurationSinceShortcodesResolveInPublicPage(): void
    {
        $page = new Page();
        $page->slug = 'duration-since-shortcode-test';
        $page->host = 'localhost.dev';
        $page->locale = 'en';
        $page->createdAt = new DateTime();
        $page->updatedAt = new DateTime();
        $page->h1 = 'Experience: durationSince(2014)';
        $page->setSearchExcerpt('Association: durationSince(2014-01-01)');
        $page->mainContent = 'durationSince(2014) / durationSince(2014-01-01)';

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($page);
        $em->flush();

        try {
            $response = $this->getPageController()->show(Request::create('/'.$page->slug), $page->slug);
            $content = (string) $response->getContent();
            $years = (int) date('Y') - 2014;

            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
            self::assertStringNotContainsString('durationSince(', $content);
            self::assertStringContainsString('Experience: '.$years.' years', $content);
            self::assertStringContainsString('content="Association: '.$years.' years"', $content);
            self::assertStringContainsString($years.' years / '.$years.' years', $content);
        } finally {
            $this->removePage($page);
        }
    }

    public function testCustomCanonicalOverridesCanonical(): void
    {
        $content = $this->renderPage('custom-canonical-test', customCanonical: 'https://example.tld/master-page');

        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.tld/master-page">',
            $content,
        );
        self::assertStringNotContainsString(
            'rel="canonical" href="https://localhost.dev/custom-canonical-test"',
            $content,
        );
    }

    /**
     * A self-canonical asks to be the indexed version of a page that just asked to
     * stay out of the index, and an hreflang cluster only holds indexable members —
     * so a noindex page emits neither. Page-scan read the self-canonical as a link,
     * which made every published noindex page report itself as linking to a noindex
     * page.
     */
    public function testNoindexPageEmitsNoCanonicalNorHreflang(): void
    {
        $content = $this->renderPage('noindex-head-test', metaRobots: 'noindex, follow');

        self::assertStringContainsString('<meta name="robots" content="noindex, follow">', $content);
        self::assertStringNotContainsString('rel="canonical"', $content);
        self::assertStringNotContainsString('hreflang=', $content);
    }

    /**
     * Only the *self*-canonical contradicts `noindex`. A canonical pointing elsewhere
     * was set on purpose, so the branch order has to keep it — dropping it would send
     * the page's duplicates to nothing.
     */
    public function testNoindexPageKeepsAnExplicitCustomCanonical(): void
    {
        $content = $this->renderPage(
            'noindex-custom-canonical-test',
            metaRobots: 'noindex',
            customCanonical: 'https://example.tld/master-page',
        );

        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.tld/master-page">',
            $content,
        );
        self::assertStringNotContainsString('hreflang=', $content);
    }

    /**
     * The counterpart of the check above: dropping the canonical must key on the
     * robots directive, not on rendering a page created the same way.
     */
    public function testIndexablePageEmitsItsSelfCanonical(): void
    {
        $content = $this->renderPage('indexable-head-test');

        self::assertStringContainsString(
            '<link rel="canonical" href="https://localhost.dev/indexable-head-test">',
            $content,
        );
        self::assertStringContainsString('hreflang="en" href="https://localhost.dev/indexable-head-test"', $content);
    }

    /**
     * Visited at its own URL, the error page answers with the status it carries for
     * a missing one, and stays out of the index with an empty robots field.
     */
    public function testTheErrorPageAnswersNotFoundAtItsOwnUrl(): void
    {
        $page = $this->persistPage('404');

        try {
            $response = $this->getPageController()->show(Request::create('/404'), '404');
            $content = (string) $response->getContent();

            self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
            self::assertStringContainsString('Head of 404', $content);
            self::assertStringContainsString('<meta name="robots" content="noindex">', $content);
            self::assertStringNotContainsString('rel="canonical"', $content);
            self::assertStringNotContainsString('hreflang=', $content);
        } finally {
            $this->removePage($page);
        }
    }

    /**
     * error.html.twig embeds the error page through render(controller(showPage)),
     * and Symfony's fragment handler throws on a non-2xx sub-response: the status a
     * direct visit gets must stay out of that path.
     */
    public function testAMissingUrlStillRendersTheErrorPage(): void
    {
        $page = $this->persistPage('404');
        $requestStack = self::getContainer()->get(RequestStack::class);
        $requestStack->push(Request::create('/missing-page'));

        try {
            $content = self::getContainer()->get(Environment::class)->render('@Twig/Exception/error.html.twig');

            self::assertStringContainsString('Head of 404', $content);
            self::assertStringContainsString('<meta name="robots" content="noindex">', $content);
        } finally {
            $requestStack->pop();
            $this->removePage($page);
        }
    }

    /**
     * Outside debug, Symfony hides a failing fragment and dispatches its exception:
     * the error controller then renders this same template again, without end.
     */
    public function testAnErrorPageThatFailsIsNotRenderedAgain(): void
    {
        $page = $this->persistPage('404');
        $page->template = '/missing-template.html.twig';

        $container = self::getContainer();
        $requestStack = $container->get(RequestStack::class);
        $requestStack->push(Request::create('/missing-page'));
        $container->set('fragment.handler', new FragmentHandler($requestStack, [$container->get('fragment.renderer.inline')], false));

        $dispatched = 0;
        $container->get(EventDispatcherInterface::class)->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$dispatched): void {
            ++$dispatched;
            $event->setResponse(new Response());
        }, 4096);

        try {
            $container->get(Environment::class)->render('@Twig/Exception/error.html.twig');
            self::fail('The failure must reach the caller.');
        } catch (TwigError $twigError) {
            self::assertStringContainsString('missing-template', $twigError->getMessage());
            self::assertSame(0, $dispatched);
        } finally {
            $requestStack->pop();
            $this->removePage($page);
        }
    }

    public function testCustomErrorPageDoesNotInheritAnInvalidPageNumber(): void
    {
        $page = $this->persistPage('404');
        $context = self::getContainer()->get(RequestContext::class);
        $context->setPager('listing', 7);
        $context->registerPagination(6);

        try {
            // Invoke the fragment directly so a second 404 fails here instead of recursing.
            $response = $this->getPageController()->showPage($page);
            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
            self::assertStringContainsString('Head of 404', (string) $response->getContent());
            self::assertStringNotContainsString('Page 7', (string) $response->getContent());
            self::assertSame('404', $context->currentSlug);
            self::assertSame(1, $context->currentPager);
            self::assertNull($context->lastPager);
        } finally {
            $this->removePage($page);
        }
    }

    /**
     * What the head holds is dictated by the page's own properties, so each case
     * renders the page it is about, then drops it.
     */
    private function renderPage(string $slug, string $metaRobots = '', ?string $customCanonical = null): string
    {
        $page = $this->persistPage($slug, $metaRobots, $customCanonical);

        try {
            return (string) $this->getPageController()->show(Request::create('/'.$slug), $slug)->getContent();
        } finally {
            $this->removePage($page);
        }
    }

    private function persistPage(string $slug, string $metaRobots = '', ?string $customCanonical = null): Page
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $page = new Page();
        $page->h1 = 'Head of '.$slug;
        $page->slug = $slug;
        $page->locale = 'en';
        $page->host = 'localhost.dev';
        $page->createdAt = new DateTime();
        $page->updatedAt = new DateTime();
        $page->mainContent = 'Content here';
        $page->metaRobots = $metaRobots;
        $page->customCanonical = $customCanonical;

        $em->persist($page);
        $em->flush();

        return $page;
    }

    private function removePage(Page $page): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->remove($page);
        $em->flush();
    }

    /**
     * The opt-in must reach every document: a cross-document view transition
     * needs the rule on the outgoing *and* the incoming page, so one template
     * dropping it breaks navigations in both directions.
     */
    public function testViewTransitionOptInIsRenderedOnEveryPage(): void
    {
        foreach (['homepage', 'kitchen-sink'] as $slug) {
            $content = (string) $this->getPageController()->show(Request::create($slug), $slug)->getContent();
            self::assertStringContainsString('@view-transition{navigation:auto}', $content, $slug);
        }
    }

    /**
     * A prefetch is a real GET: an application route left out of the exclusions could
     * log an editor out or record a newsletter click on a mere hover.
     */
    public function testSpeculationRulesPrefetchPagesButNoApplicationRoute(): void
    {
        $response = $this->getPageController()->show(Request::create('homepage'), 'homepage');
        $json = new Crawler((string) $response->getContent())->filter('script[type="speculationrules"]')->text(normalizeWhitespace: false);

        /** @var array<string, list<array{where: array{and: list<mixed>}, eagerness: string}>> $rules */
        $rules = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(['prefetch'], array_keys($rules), 'Prerendering would run analytics before the click.');
        self::assertSame('moderate', $rules['prefetch'][0]['eagerness']);
        self::assertSame([
            ['href_matches' => '/*'],
            ['not' => ['href_matches' => [
                '/admin', '/admin/*', '/api/*', '/conversation/*', '/login', '/login/*',
                '/logout', '/media/*', '/newsletter/*', '/*\\?(.+)',
            ]]],
            ['not' => ['selector_matches' => '[download],[rel~=nofollow],[data-no-prefetch],[data-no-prefetch] *']],
        ], $rules['prefetch'][0]['where']['and']);
    }

    /**
     * A view-transition-name used twice aborts the whole page's transition, so
     * the elements core names must stay unique.
     */
    public function testNamedTransitionElementsAreUnique(): void
    {
        $content = (string) $this->getPageController()->show(Request::create('kitchen-sink'), 'kitchen-sink')->getContent();

        self::assertSame(1, substr_count($content, 'id="navbar"'));
        self::assertSame(1, substr_count($content, 'data-variant-zone'));
    }

    public function testMobileNavigationButtonControlsTheLinksBeforeTheContent(): void
    {
        $content = (string) $this->getPageController()->show(Request::create('homepage'), 'homepage')->getContent();
        $page = new Crawler($content);

        self::assertCount(1, $page->filter('button#navbar-toggler[type="button"][aria-label][aria-controls="navbar-links"][hidden]'));
        self::assertCount(1, $page->filter('#navbar-toggler ~ nav#navbar-links'));
        self::assertCount(1, $page->filter('#navbar ~ main [data-variant-zone]'));
    }

    public function testMainImagePriorityDependsOnItsVisibility(): void
    {
        $imageSelector = '[data-variant-zone] > p > picture > img';
        $visible = new Crawler((string) $this->getPageController()->show(Request::create('kitchen-sink'), 'kitchen-sink')->getContent());
        $hidden = new Crawler((string) $this->getPageController()->show(Request::create('homepage'), 'homepage')->getContent());

        self::assertCount(1, $visible->filter($imageSelector.'[fetchpriority="high"]:not([loading="lazy"])'));
        self::assertCount(1, $hidden->filter('[data-variant-zone] > p.hidden > picture > img[loading="lazy"]:not([fetchpriority])'));
        self::assertCount(0, $hidden->filter('[fetchpriority="high"]'));
    }

    public function getPageController(): PageController
    {
        return self::getContainer()->get(PageController::class);
    }

    public function getFeedController(): FeedController
    {
        return self::getContainer()->get(FeedController::class);
    }

    public function getSitemapController(): SitemapController
    {
        return self::getContainer()->get(SitemapController::class);
    }

    private function renderSitemapForSiteLocale(Request $request, string $locale): string
    {
        $site = self::getContainer()->get(RequestContext::class)->currentSite;
        $previousLocale = $site->locale;
        $site->setCustomProperty('locale', $locale);

        try {
            return (string) $this->getSitemapController()->show($request, 'xml')->getContent();
        } finally {
            $site->setCustomProperty('locale', $previousLocale);
        }
    }
}
