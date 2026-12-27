<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Controller;

use DateTime;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\PersistentCollection;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Admin\Controller\PageCheatSheetCrudController;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Tests\Perf\QueryCountingTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('integration')]
final class PageRepositoryTest extends KernelTestCase
{
    use QueryCountingTrait;

    protected function tearDown(): void
    {
        $this->stopCountingQueries();
        parent::tearDown();
    }

    public function testPageRepo(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $pageRepo = $em->getRepository(Page::class);

        $pages = $pageRepo->getIndexablePagesQuery('', 'en', 2)->getQuery()->getResult();

        self::assertIsIterable($pages);
        self::assertCount(2, $pages); // depend on AppFixtures

        $pages = $pageRepo->getPublishedPages(
            '',
            [['key' => 'slug', 'operator' => '=', 'value' => 'homepage']],
            ['key' => 'publishedAt', 'direction' => 'DESC'],
            1
        );

        self::assertSame('homepage', $pages[0]->slug);
    }

    /**
     * The SQL twin of {@see Page::hasNoindex()}, and what the sitemap and the main
     * feed actually filter on. Left to drift, it would list in the sitemap a page
     * search engines have already dropped.
     *
     * The uppercase row cannot fail on SQLite or a *_ci MySQL collation, where LIKE
     * is case-insensitive anyway — it pins the contract for a case-sensitive backend.
     * The others fail on any backend.
     */
    #[DataProvider('nonIndexableMetaRobotsProvider')]
    public function testIndexableQueryExcludes(string $metaRobots): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $page = new Page();
        $page->h1 = 'Not indexable';
        $page->slug = 'not-indexable-by-meta-robots';
        $page->locale = 'en';
        $page->host = 'localhost.dev';
        $page->createdAt = new DateTime();
        $page->updatedAt = new DateTime();
        $page->mainContent = 'content';
        $page->metaRobots = $metaRobots;

        $em->persist($page);
        $em->flush();

        try {
            /** @var Page[] $indexable */
            $indexable = $em->getRepository(Page::class)
                ->getIndexablePagesQuery('localhost.dev', 'en')
                ->getQuery()->getResult();

            $slugs = array_map(static fn (Page $indexablePage): string => $indexablePage->slug, $indexable);

            self::assertNotContains('not-indexable-by-meta-robots', $slugs);
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    /**
     * @return Iterator<string, array{string}>
     */
    public static function nonIndexableMetaRobotsProvider(): Iterator
    {
        yield 'bare noindex' => ['noindex'];
        yield 'noindex among other directives' => ['noindex, noarchive'];
        yield 'uppercase' => ['NOINDEX, NOARCHIVE'];
        yield 'none, the noindex+nofollow shorthand' => ['none'];
        yield 'uppercase none' => ['None'];
    }

    /**
     * The mirror of the above: a directive that merely looks like one of the two
     * must not cost a page its place in the sitemap.
     */
    public function testIndexableQueryKeepsLookalikeDirectives(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $page = new Page();
        $page->h1 = 'Still indexable';
        $page->slug = 'indexable-lookalike-directives';
        $page->locale = 'en';
        $page->host = 'localhost.dev';
        $page->createdAt = new DateTime();
        $page->updatedAt = new DateTime();
        $page->mainContent = 'content';
        $page->metaRobots = 'noimageindex, nosnippet, notranslate';

        $em->persist($page);
        $em->flush();

        try {
            /** @var Page[] $indexable */
            $indexable = $em->getRepository(Page::class)
                ->getIndexablePagesQuery('localhost.dev', 'en')
                ->getQuery()->getResult();

            $slugs = array_map(static fn (Page $indexablePage): string => $indexablePage->slug, $indexable);

            self::assertContains('indexable-lookalike-directives', $slugs);
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    /**
     * The SQL twin of {@see Page::isErrorPage()}: left out of the sitemap, the feeds
     * and the search index whatever its robots field says — while a `404` elsewhere
     * in the tree, or under another locale's prefix, stays in.
     */
    public function testIndexableQueryExcludesTheErrorPage(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $pages = [];
        foreach ([['404', 'en'], ['fr/404', 'fr'], ['fr-ca/404', 'fr-CA'], ['seo/404', 'en'], ['de/404', 'en']] as [$slug, $locale]) {
            $page = new Page();
            $page->h1 = 'Error page candidate';
            $page->slug = $slug;
            $page->locale = $locale;
            $page->host = 'localhost.dev';
            $page->createdAt = new DateTime();
            $page->updatedAt = new DateTime();
            $page->mainContent = 'content';
            $em->persist($page);
            $pages[] = $page;
        }

        $em->flush();

        try {
            /** @var Page[] $indexable */
            $indexable = $em->getRepository(Page::class)
                ->getIndexablePagesQuery('localhost.dev', '')
                ->getQuery()->getResult();

            $slugs = array_map(static fn (Page $indexablePage): string => $indexablePage->slug, $indexable);

            self::assertNotContains('404', $slugs);
            self::assertNotContains('fr/404', $slugs);
            self::assertNotContains('fr-ca/404', $slugs);
            self::assertContains('seo/404', $slugs);
            self::assertContains('de/404', $slugs);
        } finally {
            foreach ($pages as $page) {
                $em->remove($page);
            }

            $em->flush();
        }
    }

    public function testNumericSlugDoesNotFallbackToId(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        // Get an existing page to know a valid ID
        $existingPage = $pageRepo->findOneBy(['slug' => 'homepage']);
        self::assertNotNull($existingPage);
        $existingId = (string) $existingPage->id;

        // Requesting a numeric string that matches an existing page's ID but not any slug
        // should return null, not the page with that ID
        $result = $pageRepo->getPage($existingId, $existingPage->host);
        self::assertNull($result, 'getPage() with numeric slug should not fallback to matching by ID');
    }

    public function testHasSlugWarmsLightCache(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        $homepage = $pageRepo->findOneBy(['slug' => 'homepage']);
        self::assertNotNull($homepage);
        $host = $homepage->host;

        $em->clear();
        self::assertFalse($pageRepo->isHostLightWarmed($host));
        self::assertFalse($pageRepo->isHostWarmed($host), 'full-entity cache must stay cold');

        self::assertTrue($pageRepo->hasSlug('homepage', $host));
        self::assertNull($pageRepo->getRedirectFor('homepage', $host));
        self::assertTrue($pageRepo->isHostLightWarmed($host));
        self::assertFalse($pageRepo->isHostWarmed($host), 'light path must not touch full-entity cache');

        // Unknown slug on a warmed host returns false without extra queries.
        self::assertFalse($pageRepo->hasSlug('this-slug-does-not-exist', $host));

        // EM clear resets the light cache; next call re-warms.
        $em->clear();
        self::assertFalse($pageRepo->isHostLightWarmed($host));
        self::assertTrue($pageRepo->hasSlug('homepage', $host));
        self::assertTrue($pageRepo->isHostLightWarmed($host));

        // Empty host sentinel: returns false without warming.
        $em->clear();
        self::assertFalse($pageRepo->hasSlug('homepage', ''));
        self::assertNull($pageRepo->getRedirectFor('homepage', ''));
        self::assertFalse($pageRepo->isHostLightWarmed(''));
    }

    public function testGetRedirectForReturnsRedirectTarget(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        $redirectPage = $pageRepo->findOneBy(['slug' => 'pushword']);
        self::assertNotNull($redirectPage, 'redirection fixture (slug=pushword) missing');

        $em->clear();
        $redirect = $pageRepo->getRedirectFor('pushword', $redirectPage->host);

        self::assertNotNull($redirect);
        self::assertSame('https://pushword.piedweb.com', $redirect['url']);
        self::assertSame(301, $redirect['code']);
    }

    public function testGetRedirectForResolvesRedirectFromAndRespectsShadowing(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        $homepage = $pageRepo->findOneBy(['slug' => 'homepage']);
        self::assertNotNull($homepage);
        $host = $homepage->host;

        $destination = new Page();
        $destination->h1 = 'RFM Repo Dest';
        $destination->slug = 'rfm-repo-dest';
        $destination->host = $host;
        $destination->locale = 'en';
        $destination->createdAt = new DateTime();
        $destination->updatedAt = new DateTime();
        $destination->mainContent = 'content';
        // 'homepage' collides with a real page → must be shadowed by it.
        $destination->redirectFrom = ['rfm-repo-old' => 308, 'homepage' => 301];

        $em->persist($destination);
        $em->flush();
        $em->clear();

        try {
            $redirect = $pageRepo->getRedirectFor('rfm-repo-old', $host);
            self::assertNotNull($redirect);
            self::assertSame('/rfm-repo-dest', $redirect['url']);
            self::assertSame(308, $redirect['code']);
            self::assertTrue($pageRepo->hasSlug('rfm-repo-old', $host));

            // resolveRedirectFromSlug maps the old path to the destination slug
            // (used to rewrite internal links at render).
            self::assertSame('rfm-repo-dest', $pageRepo->resolveRedirectFromSlug('rfm-repo-old', $host));
            // A live page slug is not a redirectFrom entry.
            self::assertNull($pageRepo->resolveRedirectFromSlug('rfm-repo-dest', $host));

            // The real homepage page wins: its redirectFrom claim is ignored.
            self::assertNull($pageRepo->getRedirectFor('homepage', $host));
            self::assertNull($pageRepo->resolveRedirectFromSlug('homepage', $host));
        } finally {
            $em->clear();
            $toRemove = $pageRepo->findOneBy(['slug' => 'rfm-repo-dest', 'host' => $host]);
            if (null !== $toRemove) {
                $em->remove($toRemove);
                $em->flush();
            }
        }
    }

    public function testGetPageBySlugDoesNotAutoWarmFullCache(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        $homepage = $pageRepo->findOneBy(['slug' => 'homepage']);
        self::assertNotNull($homepage);
        $host = $homepage->host;

        $em->clear();
        self::assertFalse($pageRepo->isHostWarmed($host));

        $page = $pageRepo->getPageBySlug('homepage', $host);
        self::assertNotNull($page);
        self::assertFalse($pageRepo->isHostWarmed($host), 'getPageBySlug must not auto-warm the full-entity cache');

        // Second call on the same slug is served from per-slug cache.
        self::assertSame($page, $pageRepo->getPageBySlug('homepage', $host));
    }

    public function testWarmupSlugCacheForResolvesHitsAndMisses(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        $homepage = $pageRepo->findOneBy(['slug' => 'homepage']);
        self::assertNotNull($homepage);
        $host = $homepage->host;

        $em->clear();

        // Empty input is a no-op (no query, no error).
        $pageRepo->warmupSlugCacheFor([], $host);

        $pageRepo->warmupSlugCacheFor(['homepage', 'no-such-page'], $host);

        // Batch warmup must not flip the full-host warmed flag — it only seeds
        // the per-slug cache for the requested slugs.
        self::assertFalse($pageRepo->isHostWarmed($host), 'batch warmup must not mark the whole host warmed');

        // A found slug resolves to the real page from the warm cache.
        $page = $pageRepo->getPageBySlug('homepage', $host);
        self::assertNotNull($page);
        self::assertSame('homepage', $page->slug);

        // A missing slug resolves to null and stays null (negative cache).
        self::assertNull($pageRepo->getPageBySlug('no-such-page', $host));
        self::assertNull($pageRepo->getPageBySlug('no-such-page', $host));
    }

    public function testFindWithMainImageByIdsPreservesOrderAndDropsUnknownIds(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        $pages = $pageRepo->findByHost('');
        self::assertGreaterThanOrEqual(2, \count($pages), 'fixtures must provide at least two pages');

        $first = $pages[0];
        $second = $pages[1];
        self::assertNotNull($first->id);
        self::assertNotNull($second->id);

        // Reversed input order + an id that does not exist.
        $result = $pageRepo->findWithMainImageByIds([$second->id, 999999, $first->id]);

        self::assertCount(2, $result, 'unknown ids are dropped');
        self::assertSame($second->id, $result[0]->id, 'order follows the supplied ids, not SQL IN');
        self::assertSame($first->id, $result[1]->id);

        // Empty input short-circuits without a query.
        self::assertSame([], $pageRepo->findWithMainImageByIds([]));
    }

    public function testFindWithMainImageByIdsEagerLoadsMainImage(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        // The homepage fixture carries a mainImage (AppFixtures).
        $homepage = $pageRepo->findOneBy(['slug' => 'homepage']);
        self::assertNotNull($homepage);
        self::assertNotNull($homepage->mainImage, 'homepage fixture must carry a mainImage');
        $homepageId = $homepage->id;
        self::assertNotNull($homepageId);

        $em->clear();

        $result = $pageRepo->findWithMainImageByIds([$homepageId]);
        self::assertCount(1, $result);

        $mainImage = $result[0]->mainImage;
        self::assertNotNull($mainImage);
        // Eager-joined: the media is fully hydrated, not an uninitialized proxy, so
        // reading it issues no follow-up SELECT (the N+1 the helper exists to prevent).
        self::assertFalse(
            $em->getUnitOfWork()->isUninitializedObject($mainImage),
            'mainImage must be eager-loaded, not a lazy proxy',
        );
    }

    public function testFindNewlyPublishedSince(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        // Pages published before 1 hour ago should not appear
        $pages = $pageRepo->findNewlyPublishedSince(new DateTime('+1 hour'));
        self::assertCount(0, $pages);

        // All currently published pages should appear if since is far in the past
        $allPublished = $pageRepo->findNewlyPublishedSince(new DateTime('2000-01-01'));
        self::assertGreaterThan(0, \count($allPublished));
    }

    public function testWhereFilterProducesDeterministicDql(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        $where = [['key' => 'slug', 'operator' => 'LIKE', 'value' => 'home%'], 'OR', ['key' => 'title', 'operator' => '=', 'value' => 'x']];

        // The parameter names are part of the DQL string: if they are not
        // deterministic, no generated query can ever hit Doctrine's query cache
        // across processes, and the cache pool grows on every run.
        self::assertSame(
            $pageRepo->getPublishedPageQueryBuilder('', $where)->getDQL(),
            $pageRepo->getPublishedPageQueryBuilder('', $where)->getDQL(),
        );
    }

    /**
     * Several conditions — including a param-less IS NOT NULL between two valued
     * ones — must each bind their own value: a parameter-name collision would
     * silently overwrite the first value with the second.
     */
    public function testWhereFilterBindsEachConditionSeparately(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        $pages = $pageRepo->getPublishedPages('', [
            ['key' => 'slug', 'operator' => 'LIKE', 'value' => 'home%'],
            ['key' => 'parentPage', 'operator' => 'IS', 'value' => null],
            ['key' => 'slug', 'operator' => '!=', 'value' => 'homepage-draft'],
        ]);

        self::assertNotSame([], $pages);
        foreach ($pages as $page) {
            self::assertStringStartsWith('home', $page->slug);
            self::assertNotSame('homepage-draft', $page->slug);
        }
    }

    public function testPreloadTranslationsInitializesEveryCollectionAtOnce(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);
        $em->clear();

        $pages = $pageRepo->getPublishedPages('');
        // Two fixture hosts own a 'homepage' slug, and only localhost.dev's carries
        // translations. Same-worker flat restores renumber rows, so without the host
        // guard whichever homepage got the lower id wins the find.
        $homepage = array_find($pages, static fn (Page $page): bool => 'homepage' === $page->slug && 'localhost.dev' === $page->host);

        // The homepage has gone missing intermittently under the full parallel
        // suite; on failure, dump what the connection actually sees so the flake
        // self-documents: raw row counts vs the published-filtered view, and which
        // database file this worker is really connected to.
        if (! $homepage instanceof Page) {
            $connection = $em->getConnection();
            $path = $connection->getParams()['path'] ?? null;
            $dbPath = \is_string($path) ? $path : '?';
            self::fail('Homepage missing from published set. '.json_encode([
                'dbPath' => $dbPath,
                'dbSize' => file_exists($dbPath) ? filesize($dbPath) : null,
                'rawPageCount' => $connection->fetchOne('SELECT COUNT(*) FROM page'),
                'rawHomepage' => $connection->fetchAssociative(
                    "SELECT id, host, slug, published_at FROM page WHERE slug = 'homepage' AND host = 'localhost.dev'"
                ),
                'publishedCount' => \count($pages),
                'hosts' => array_count_values(array_map(static fn (Page $page): string => $page->host, $pages)),
            ]));
        }

        $fresh = $homepage->translations;
        self::assertInstanceOf(PersistentCollection::class, $fresh);
        self::assertFalse($fresh->isInitialized(), 'A fresh load must not have initialized the collection yet.');

        $pageRepo->preloadTranslations([]); // no pages, no query, no error

        $pageRepo->preloadTranslations($pages);
        $pageRepo->preloadTranslations($pages); // idempotent on initialized collections

        foreach ($pages as $page) {
            $collection = $page->translations;
            self::assertInstanceOf(PersistentCollection::class, $collection);
            self::assertTrue($collection->isInitialized(), 'Not preloaded: '.$page->slug);
        }

        // The preloaded rows are the real data (AppFixtures links homepage → fr)…
        $locales = array_map(static fn (Page $page): string => $page->locale, $homepage->translations->toArray());
        self::assertContains('fr', $locales);

        // …and stay initialized across the EM clear the build loop does every few pages.
        $em->clear();
        $afterClear = $homepage->translations;
        self::assertInstanceOf(PersistentCollection::class, $afterClear);
        self::assertTrue($afterClear->isInitialized());
    }

    /**
     * The hreflang links and the scan's link graph follow this order: left to the
     * database, it changes with the query plan, and with it the bytes of a page.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTranslationsKeepOneOrderHoweverTheyAreLoaded(bool $preloaded): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);
        $connection = $em->getConnection();
        $isSqlite = $connection->getDatabasePlatform() instanceof SQLitePlatform;
        if ($isSqlite) {
            // SQLite reads by id anyway: this reverses whatever no ORDER BY asks for.
            $connection->executeStatement('PRAGMA reverse_unordered_selects = ON');
        }

        try {
            $homepage = $pageRepo->findOneBy(['slug' => 'homepage', 'host' => 'localhost.dev']);
            self::assertInstanceOf(Page::class, $homepage);
            if ($preloaded) {
                $pageRepo->preloadTranslations([$homepage]);
            }

            $ids = array_values(array_map(static fn (Page $page): ?int => $page->id, $homepage->translations->toArray()));
        } finally {
            if ($isSqlite) {
                $connection->executeStatement('PRAGMA reverse_unordered_selects = OFF');
            }
        }

        $sorted = $ids;
        sort($sorted);
        self::assertGreaterThan(1, \count($ids));
        self::assertSame($sorted, $ids);
    }

    /**
     * The preload reads the page side as its id only. On an uninitialized proxy
     * Doctrine would mark it initialized and hydrate it with that id alone, so a
     * later read of the reference would see an empty h1 and mainContent.
     */
    public function testPreloadTranslationsLeavesAnUninitializedReferenceIntact(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        $homepage = $pageRepo->findOneBy(['slug' => 'homepage', 'host' => 'localhost.dev']);
        self::assertInstanceOf(Page::class, $homepage);
        self::assertNotSame('', $homepage->h1);
        self::assertNotSame('', $homepage->mainContent);
        $id = (int) $homepage->id;
        $h1 = $homepage->h1;
        $mainContent = $homepage->mainContent;
        $em->clear();

        $reference = $em->getReference(Page::class, $id);
        self::assertInstanceOf(Page::class, $reference);
        self::assertTrue($em->isUninitializedObject($reference));

        $pageRepo->preloadTranslations([$reference]);

        self::assertTrue($em->isUninitializedObject($reference), 'A reference must be skipped, not initialized from its id.');
        self::assertSame($h1, $reference->h1);
        self::assertSame($mainContent, $reference->mainContent);
        self::assertSame('homepage', $reference->slug);
    }

    /**
     * A detached page's id would make Doctrine register a new, id-only instance in
     * the identity map, which the next find() would then hand out.
     */
    public function testPreloadTranslationsSkipsADetachedPage(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        $detached = $pageRepo->findOneBy(['slug' => 'homepage', 'host' => 'localhost.dev']);
        self::assertInstanceOf(Page::class, $detached);
        $id = (int) $detached->id;
        $em->clear();

        $pageRepo->preloadTranslations([$detached]);

        self::assertFalse($em->getUnitOfWork()->tryGetById($id, Page::class), 'A detached page must not be loaded back into the identity map.');

        $fresh = $em->find(Page::class, $id);
        self::assertInstanceOf(Page::class, $fresh);
        self::assertNotSame($detached, $fresh);
        self::assertSame($detached->h1, $fresh->h1);
        self::assertSame($detached->mainContent, $fresh->mainContent);
    }

    /**
     * The id-only select relies on Doctrine keeping an already-hydrated page as
     * is: neither its fields nor its change-tracking snapshot may be rewritten.
     */
    public function testPreloadTranslationsKeepsAHydratedPageAsIs(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);
        $em->clear();

        $homepage = $pageRepo->findOneBy(['slug' => 'homepage', 'host' => 'localhost.dev']);
        $untouched = $pageRepo->findOneBy(['slug' => 'kitchen-sink', 'host' => 'localhost.dev']);
        self::assertInstanceOf(Page::class, $homepage);
        self::assertInstanceOf(Page::class, $untouched);
        $originalH1 = $homepage->h1;
        $mainContent = $homepage->mainContent;
        self::assertNotSame('', $mainContent);

        $homepage->h1 = 'Unflushed h1';
        $pageRepo->preloadTranslations([$homepage, $untouched]);

        self::assertSame('Unflushed h1', $homepage->h1);
        self::assertSame($mainContent, $homepage->mainContent);

        $uow = $em->getUnitOfWork();
        $uow->computeChangeSets();
        self::assertSame(['h1' => [$originalH1, 'Unflushed h1']], $uow->getEntityChangeSet($homepage));
        self::assertFalse($uow->isScheduledForUpdate($untouched));
    }

    /**
     * The rebuild walks the corpus by keyset, not offset. A batch smaller than the
     * corpus is where that either walks the whole thing or silently truncates it.
     */
    public function testFindContentBatchAfterWalksTheWholeCorpusOneBatchAtATime(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        $expected = array_map(static fn (Page $page): ?int => $page->id, $pageRepo->findAll());
        sort($expected);
        self::assertGreaterThan(2, \count($expected), 'fixtures must provide more pages than one batch');

        $seen = [];
        $afterId = 0;
        while ([] !== ($batch = $pageRepo->findContentBatchAfter($afterId, 2))) {
            self::assertLessThanOrEqual(2, \count($batch));

            foreach ($batch as $row) {
                $seen[] = $row['id'];
                $afterId = $row['id'];
            }
        }

        self::assertSame($expected, $seen, 'every page is visited exactly once, in id order');
    }

    public function testFindContentBatchAfterReturnsTheRawMaterialAUsageScanReads(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepo = $em->getRepository(Page::class);

        // The homepage fixture carries a mainImage (AppFixtures).
        $homepage = $pageRepo->findOneBy(['slug' => 'homepage']);
        self::assertNotNull($homepage);
        self::assertNotNull($homepage->mainImage);

        $batch = $pageRepo->findContentBatchAfter((int) $homepage->id - 1, 1);

        self::assertSame($homepage->id, $batch[0]['id']);
        self::assertSame($homepage->mainImage->id, $batch[0]['mainImageId'], 'the relation comes back as a plain id');
        self::assertSame($homepage->mainContent, $batch[0]['mainContent']);
        self::assertSame($homepage->customProperties, $batch[0]['customProperties'], 'the JSON column arrives decoded');
    }

    /**
     * The candidate query behind the media-usage backfill. It may return more than it
     * should — extraction re-decides each row — so the only thing it may never do is
     * miss a page naming the file.
     */
    public function testFindContentRowsReferencingMissesNoPageNamingTheFile(): void
    {
        $pageRepo = $this->pageRepository();

        $expected = [];
        foreach ($pageRepo->findAll() as $page) {
            if (str_contains($page->mainContent, '1.jpg')) {
                $expected[] = $page->id;
            }
        }

        sort($expected);
        self::assertNotSame([], $expected, 'fixtures must provide a page naming 1.jpg');

        $found = array_map(
            static fn (array $row): int => $row['id'],
            iterator_to_array($pageRepo->findContentRowsReferencing(['1.jpg']), false),
        );
        sort($found);

        self::assertSame($expected, array_values(array_intersect($found, $expected)));
    }

    /** Naming three of the files asked about is still one page to re-extract. */
    public function testFindContentRowsReferencingYieldsAPageOnceHoweverManyNamesItHolds(): void
    {
        $pageRepo = $this->pageRepository();

        $rows = iterator_to_array($pageRepo->findContentRowsReferencing(['1.jpg', '2.jpg', '3.jpg']), false);
        $ids = array_map(static fn (array $row): int => $row['id'], $rows);

        self::assertNotSame([], $ids, 'the kitchen-sink fixture names all three');
        self::assertSame(array_values(array_unique($ids)), $ids);
    }

    /**
     * A bulk upload asks about more files than fit in one query, and the chunk that
     * carries the answer is not the first one.
     */
    public function testFindContentRowsReferencingLooksPastTheFirstChunkOfNames(): void
    {
        $pageRepo = $this->pageRepository();

        $fileNames = [];
        for ($i = 0; $i < 150; ++$i) {
            $fileNames[] = 'no-such-media-'.$i.'.jpg';
        }

        $fileNames[] = '1.jpg';

        $expected = array_map(
            static fn (array $row): int => $row['id'],
            iterator_to_array($pageRepo->findContentRowsReferencing(['1.jpg']), false),
        );

        $found = array_map(
            static fn (array $row): int => $row['id'],
            iterator_to_array($pageRepo->findContentRowsReferencing($fileNames), false),
        );

        self::assertSame($expected, $found);
    }

    public function testFindContentRowsReferencingAnUnknownNameFindsNothing(): void
    {
        self::assertSame([], iterator_to_array(
            $this->pageRepository()->findContentRowsReferencing(['nothing-names-this-file.jpg']),
            false,
        ));
    }

    public function testFindParentPageIdsWithChildrenReturnsDistinctParentsForHost(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepository = $entityManager->getRepository(Page::class);
        $host = 'parent-page-ids.test';

        $newPage = static function (string $slug, ?Page $parentPage = null) use ($host): Page {
            $page = new Page();
            $page->host = $host;
            $page->locale = 'en';
            $page->slug = $slug;
            $page->h1 = $slug;
            $page->mainContent = 'Parent id query test.';
            $page->parentPage = $parentPage;

            return $page;
        };

        $parents = [$newPage('parent-a'), $newPage('parent-b')];
        $children = [
            $newPage('child-a-1', $parents[0]),
            $newPage('child-a-2', $parents[0]),
            $newPage('child-b', $parents[1]),
        ];

        foreach ([...$parents, ...$children] as $page) {
            $entityManager->persist($page);
        }

        $entityManager->flush();

        try {
            $expected = array_fill_keys([$parents[0]->id, $parents[1]->id], true);
            $actual = array_fill_keys($pageRepository->findParentPageIdsWithChildren($host), true);

            self::assertSame($expected, $actual);
            self::assertSame([], $pageRepository->findParentPageIdsWithChildren('unknown-host.test'));
        } finally {
            foreach ($children as $child) {
                $entityManager->remove($child);
            }

            $entityManager->flush();

            foreach ($parents as $parent) {
                $entityManager->remove($parent);
            }

            $entityManager->flush();
        }
    }

    public function testFindPublishedSlugsReturnsOnlyPublishedPagesForHostInIdOrder(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepository = $entityManager->getRepository(Page::class);
        $host = 'published-slugs.test';
        $pages = [];

        foreach ([
            ['scalar-published-a', new DateTime('-2 hours')],
            ['scalar-draft', null],
            ['scalar-published-b', new DateTime('-1 hour')],
        ] as [$slug, $publishedAt]) {
            $page = new Page();
            $page->host = $host;
            $page->locale = 'en';
            $page->slug = $slug;
            $page->h1 = $slug;
            $page->mainContent = 'Scalar slug query test.';
            $page->publishedAt = $publishedAt;
            $entityManager->persist($page);
            $pages[] = $page;
        }

        $entityManager->flush();

        try {
            self::assertSame(
                ['scalar-published-a', 'scalar-published-b'],
                $pageRepository->findPublishedSlugs($host),
            );
        } finally {
            foreach ($pages as $page) {
                $entityManager->remove($page);
            }

            $entityManager->flush();
        }
    }

    public function testPinnedLightCacheSurvivesClearAndIsDroppedAtTheNextBuild(): void
    {
        $pageRepository = $this->pageRepository();
        $pageRepository->pinLightCache();
        $pageRepository->warmupSlugCacheLight('localhost.dev');

        $pageRepository->onClear();
        self::assertTrue($pageRepository->isHostLightWarmed('localhost.dev'));

        $pageRepository->pinLightCache();
        self::assertFalse($pageRepository->isHostLightWarmed('localhost.dev'));
    }

    public function testPublishedHostsByIdListsTheCorpusABatchWillLoad(): void
    {
        $pageRepository = $this->pageRepository();

        foreach (['localhost.dev', ''] as $host) {
            $expected = [];
            foreach ($pageRepository->getPublishedPages($host, orderBy: ['id ASC']) as $page) {
                $expected[(int) $page->id] = $page->host;
            }

            self::assertNotSame([], $expected);
            self::assertSame($expected, $pageRepository->findPublishedHostsById($host));
        }
    }

    public function testAReleasedLightCacheReadsTheCorpusAgain(): void
    {
        $pageRepository = $this->pageRepository();
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepository->pinLightCache();
        $pageRepository->warmupSlugCacheLight('localhost.dev');
        $pinned = $pageRepository->getPublishedCorpusState('localhost.dev');

        $page = $pageRepository->create('localhost.dev');
        $page->locale = 'en';
        $page->slug = 'published-after-the-pin';
        $page->h1 = 'Published after the pin';
        $page->publishedAt = new DateTime('-1 hour');

        $entityManager->persist($page);
        $entityManager->flush();

        try {
            self::assertSame($pinned, $pageRepository->getPublishedCorpusState('localhost.dev'));

            $pageRepository->releaseLightCache();
            self::assertFalse($pageRepository->isHostLightWarmed('localhost.dev'));
            self::assertSame($pinned['pages'] + 1, $pageRepository->getPublishedCorpusState('localhost.dev')['pages']);

            $this->startCountingQueries($entityManager->getConnection());
            self::assertSame(1, $this->countQueries(static fn (): array => $pageRepository->getPublishedCorpusState('localhost.dev')), 'nothing stays pinned');
        } finally {
            $entityManager->remove($page);
            $entityManager->flush();
        }
    }

    public function testAPinnedBuildFindsNeitherDraftsNorRedirections(): void
    {
        $pageRepository = $this->pageRepository();
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pages = [];
        foreach (['pinned-draft' => [null, 'Draft'], 'pinned-redirection' => [new DateTime('-1 hour'), 'Location: /homepage 301']] as $slug => [$publishedAt, $content]) {
            $pages[] = $page = new Page();
            $page->host = 'localhost.dev';
            $page->locale = 'en';
            $page->slug = $slug;
            $page->h1 = $slug;
            $page->mainContent = $content;
            $page->publishedAt = $publishedAt;
            $entityManager->persist($page);
        }

        $entityManager->flush();

        try {
            $pageRepository->pinLightCache();
            self::assertNull($pageRepository->findPublishedPage('pinned-draft', 'localhost.dev'));
            self::assertNull($pageRepository->findPublishedPage('pinned-redirection', 'localhost.dev'));
        } finally {
            foreach ($pages as $page) {
                $entityManager->remove($page);
            }

            $entityManager->flush();
        }
    }

    public function testAPinnedBuildReloadsItsRecurringPagesTogether(): void
    {
        $pageRepository = $this->pageRepository();
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pageRepository->pinLightCache();
        // Asked for by a second page of the build, both become recurring.
        foreach ([1, 2] as $renderedPage) {
            $entityManager->clear();
            self::assertSame('homepage', $pageRepository->findPublishedPage('homepage', 'localhost.dev')?->slug);
            self::assertSame('kitchen-sink', $pageRepository->findPublishedPage('kitchen-sink', 'localhost.dev')?->slug);
            self::assertNull($pageRepository->findPublishedPage('404-404', 'localhost.dev'));
        }

        $entityManager->clear();
        $this->startCountingQueries($entityManager->getConnection());
        self::assertSame(1, $this->countQueries(static function () use ($pageRepository): void {
            $page = $pageRepository->findPublishedPage('homepage', 'localhost.dev');
            self::assertSame($page, $pageRepository->findPublishedPage('homepage', 'localhost.dev'));
            self::assertSame('kitchen-sink', $pageRepository->findPublishedPage('kitchen-sink', 'localhost.dev')?->slug);
            self::assertNull($pageRepository->findPublishedPage('404-404', 'localhost.dev'));
        }));

        $state = $pageRepository->getPublishedCorpusState('localhost.dev');
        self::assertSame(0, $this->countQueries(static fn () => self::assertSame($state, $pageRepository->getPublishedCorpusState('localhost.dev'))));
        $pageRepository->pinLightCache();
        self::assertSame(1, $this->countQueries(static fn (): array => $pageRepository->getPublishedCorpusState('localhost.dev')), 'a new build reads the corpus again');
    }

    /** A scan has the whole host in memory: the menu of each page it renders must cost nothing. */
    public function testAWarmedHostGivesTheSamePublishedPagesWithoutQuerying(): void
    {
        $pageRepository = $this->pageRepository();
        $pages = $this->persistPages([
            'warmed-online' => new DateTime('-1 day'),
            'warmed-draft' => null,
            'warmed-scheduled' => new DateTime('+1 day'),
            'warmed-redirection' => new DateTime('-1 day'),
            'warmed-missing' => new DateTime('-1 day'),
            PageCheatSheetCrudController::CHEATSHEET_SLUG => new DateTime('-1 day'),
        ]);
        $pages['warmed-redirection']->mainContent = 'Location: /homepage 301';
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $entityManager->flush();
        $lookup = static fn (): array => array_map(
            static fn (string $slug): ?string => $pageRepository->findPublishedPage($slug, 'localhost.dev')?->slug,
            [...array_keys($pages), 'warmed-unknown'],
        );

        try {
            $queried = $lookup();
            self::assertSame(['warmed-online', null, null, null, 'warmed-missing', null, null], $queried);

            $pageRepository->warmupSlugCache('localhost.dev');
            $this->startCountingQueries($entityManager->getConnection());
            self::assertSame(0, $this->countQueries(static fn () => self::assertSame($queried, $lookup())));

            // Left out of a static build, this one must not be linked, warmed or not.
            $pageRepository->setMissingStaticPages([(int) $pages['warmed-missing']->id]);
            self::assertSame(['warmed-online', null, null, null, null, null, null], $lookup());
        } finally {
            $pageRepository->setMissingStaticPages([]);
            $this->removePages($pages);
        }
    }

    public function testTheUnpublishedTargetsOfABodyTakeOneQuery(): void
    {
        $pageRepository = $this->pageRepository();
        $pages = $this->persistPages([
            'linked-online' => new DateTime('-1 day'),
            'linked-draft' => null,
            'linked-scheduled' => new DateTime('+1 day'),
            'linked-elsewhere' => null,
        ]);
        $pages['linked-elsewhere']->host = 'pushword.piedweb.com';
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $entityManager->flush();
        $links = [
            'localhost.dev' => ['linked-online', 'linked-draft', 'linked-scheduled', 'linked-unknown'],
            'pushword.piedweb.com' => ['linked-draft', 'linked-elsewhere'],
        ];
        $this->startCountingQueries($entityManager->getConnection());

        try {
            self::assertSame(1, $this->countQueries(static fn () => self::assertEquals(
                [
                    'localhost.dev' => ['linked-draft' => true, 'linked-scheduled' => true],
                    'pushword.piedweb.com' => ['linked-elsewhere' => true],
                ],
                $pageRepository->findUnpublishedAmong($links),
            )));
            self::assertSame(0, $this->countQueries(static fn () => self::assertSame([], $pageRepository->findUnpublishedAmong([]))));
        } finally {
            $this->removePages($pages);
        }
    }

    public function testTheVariantsOfABodyComeWithTheirMaster(): void
    {
        $pageRepository = $this->pageRepository();
        $pages = $this->persistPages([
            'linked-master' => new DateTime('-1 day'),
            'linked-variant' => new DateTime('-1 day'),
            'linked-elsewhere' => new DateTime('-1 day'),
        ]);
        $pages['linked-variant']->variantOf = $pages['linked-master'];
        $pages['linked-elsewhere']->host = 'pushword.piedweb.com';
        $pages['linked-elsewhere']->variantOf = $pages['linked-master'];
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $entityManager->flush();
        $this->startCountingQueries($entityManager->getConnection());

        try {
            $master = ['slug' => 'linked-master', 'host' => 'localhost.dev'];
            self::assertSame(1, $this->countQueries(static fn () => self::assertEquals(
                ['localhost.dev' => ['linked-variant' => $master], 'pushword.piedweb.com' => ['linked-elsewhere' => $master]],
                $pageRepository->findVariantMastersAmong([
                    'localhost.dev' => ['linked-master', 'linked-variant', 'linked-unknown'],
                    'pushword.piedweb.com' => ['linked-elsewhere', 'linked-variant'],
                ]),
            )));
            self::assertSame(0, $this->countQueries(static fn () => self::assertSame([], $pageRepository->findVariantMastersAmong([]))));
        } finally {
            $this->removePages($pages);
        }
    }

    public function testAnAliasIsNotAPageSlug(): void
    {
        $pageRepository = $this->pageRepository();
        $pages = $this->persistPages(['renamed-page' => new DateTime('-1 day')]);
        $pages['renamed-page']->redirectFrom = ['former-page' => 301];
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $entityManager->flush();
        $entityManager->clear();

        try {
            self::assertTrue($pageRepository->isPageSlug('renamed-page', 'localhost.dev'));
            self::assertTrue($pageRepository->hasSlug('former-page', 'localhost.dev'));
            self::assertFalse($pageRepository->isPageSlug('former-page', 'localhost.dev'));
            self::assertFalse($pageRepository->isPageSlug('renamed-page', ''));
        } finally {
            $this->removePages($pages);
        }
    }

    /**
     * @param array<string, ?DateTime> $publishedAt by slug
     *
     * @return array<string, Page>
     */
    private function persistPages(array $publishedAt): array
    {
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $pages = [];
        foreach ($publishedAt as $slug => $date) {
            $page = new Page();
            $page->slug = $slug;
            $page->h1 = $slug;
            $page->host = 'localhost.dev';
            $page->locale = 'en';
            $page->mainContent = 'Content of '.$slug;
            $page->publishedAt = $date;
            $entityManager->persist($page);
            $pages[$slug] = $page;
        }

        $entityManager->flush();

        return $pages;
    }

    /** @param array<string, Page> $pages */
    private function removePages(array $pages): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        // A variant goes before the master it was created after.
        foreach (array_reverse($pages) as $page) {
            $managed = $entityManager->find(Page::class, $page->id);
            self::assertNotNull($managed);
            $entityManager->remove($managed);
        }

        $entityManager->flush();
    }

    /** Only a pinned build, a single host and a plain slug are memoized. */
    #[DataProvider('unmemoizedLookupProvider')]
    public function testFindPublishedPageQueriesEveryTimeWhenItCannotMemoize(bool $pinned, string $slug, bool $arrayHost, ?string $expected): void
    {
        $pageRepository = $this->pageRepository();
        if ($pinned) {
            $pageRepository->pinLightCache();
        }

        $host = $arrayHost ? ['localhost.dev'] : 'localhost.dev';
        $this->startCountingQueries(self::getContainer()->get('doctrine.orm.default_entity_manager')->getConnection());

        foreach ([1, 2] as $call) {
            self::assertGreaterThanOrEqual(1, $this->countQueries(static function () use ($pageRepository, $slug, $host, $expected): void {
                self::assertSame($expected, $pageRepository->findPublishedPage($slug, $host)?->slug);
            }), 'call '.$call);
        }
    }

    /** @return iterable<string, array{bool, string, bool, ?string}> */
    public static function unmemoizedLookupProvider(): iterable
    {
        yield 'not pinned' => [false, 'homepage', false, 'homepage'];
        yield 'array host' => [true, 'homepage', true, 'homepage'];
        yield 'slug outside the plain alphabet' => [true, 'Not A Slug', false, null];
    }

    public function testAPinnedBuildKeepsWhetherTheHostHasVariantsAcrossClears(): void
    {
        $pageRepository = $this->pageRepository();
        $pageRepository->pinLightCache();
        $hasVariant = $pageRepository->hasVariant('localhost.dev');
        $pageRepository->onClear();

        $this->startCountingQueries(self::getContainer()->get('doctrine.orm.default_entity_manager')->getConnection());
        self::assertSame(0, $this->countQueries(static fn () => self::assertSame($hasVariant, $pageRepository->hasVariant('localhost.dev'))));

        $pageRepository->pinLightCache();
        self::assertSame(1, $this->countQueries(static fn (): bool => $pageRepository->hasVariant('localhost.dev')));
    }

    private function pageRepository(): PageRepository
    {
        self::bootKernel();

        /** @var PageRepository $pageRepository */
        $pageRepository = self::getContainer()->get(PageRepository::class);

        return $pageRepository;
    }
}
