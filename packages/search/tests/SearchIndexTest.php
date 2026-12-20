<?php

declare(strict_types=1);

namespace Pushword\Search\Tests;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Content\ContentPipelineFactory;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\EditorNotice\TwigErrorMarker;
use Pushword\Core\Site\RequestContext;
use Pushword\Search\Event\SearchDocumentEvent;
use Pushword\Search\Service\Indexer;
use Pushword\Search\Service\Searcher;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('integration')]
final class SearchIndexTest extends KernelTestCase
{
    private const string HOST = 'localhost.dev';

    public function testIndexAndSearchRoundTrip(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $indexer = $container->get(Indexer::class);
        $searcher = $container->get(Searcher::class);

        $nonce = 'zylphor'.bin2hex(random_bytes(4));
        $page = $this->createPage($nonce);
        $em->persist($page);
        $em->flush();

        $pageId = $page->id;
        self::assertNotNull($pageId);

        try {
            $indexer->reindexHost(self::HOST);

            $results = $searcher->search(self::HOST, $nonce);
            self::assertGreaterThanOrEqual(1, $results['totalHits']);
            self::assertContains($pageId, array_column($results['hits'], 'id'));

            // Incremental removal drops the page out of the index.
            $indexer->removePage($pageId, self::HOST);
            $afterRemoval = $searcher->search(self::HOST, $nonce);
            self::assertNotContains($pageId, array_column($afterRemoval['hits'], 'id'));
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    /**
     * The incremental chain end-to-end: a page save/delete reaches the index
     * through the entity listener + Messenger handler, with no manual reindex.
     */
    public function testIncrementalListenerIndexesAndRemovesOnFlush(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $searcher = $container->get(Searcher::class);

        $nonce = 'incnonce'.bin2hex(random_bytes(4));
        $page = $this->createPage($nonce);

        $em->persist($page);
        $em->flush();

        $pageId = $page->id;

        $afterSave = $searcher->search(self::HOST, $nonce);
        self::assertContains($pageId, array_column($afterSave['hits'], 'id'));

        $em->remove($page);
        $em->flush();

        $afterDelete = $searcher->search(self::HOST, $nonce);
        self::assertNotContains($pageId, array_column($afterDelete['hits'], 'id'));
    }

    public function testIncrementalIndexingRendersConversationBeforeAdminPreview(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $context = $container->get(RequestContext::class);
        $label = 'ask'.bin2hex(random_bytes(4));
        $page = $this->createPage('contact'.bin2hex(random_bytes(4)));
        $page->mainContent = "{{ conversationFormBtn('$label') }}";

        $em->persist($page);
        $em->flush();

        try {
            self::assertNull($context->currentPage);
            $hits = $container->get(Searcher::class)->search(self::HOST, $label)['hits'];
            self::assertContains($page->id, array_column($hits, 'id'));

            // The admin preview reuses the body that synchronous indexing rendered during flush.
            $context->switchSite($page);
            $html = $container->get(ContentPipelineFactory::class)->get($page)->getMainContent();
            self::assertSame([], TwigErrorMarker::extractMessages($html));
            self::assertStringContainsString($label, $html);
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    public function testFullIndexUsesTheIndexedPageAndRestoresTheCallingSite(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $context = $container->get(RequestContext::class);
        $page = $this->createPage('scope'.bin2hex(random_bytes(4)));
        $page->mainContent = "{{ apps.mainHost }} {{ conversation('ms-message') }}";
        $em->persist($page);
        $em->flush();

        try {
            // Force a fresh render instead of reusing the body indexed during flush.
            $container->get(ContentPipelineFactory::class)->reset();
            $caller = $this->switchToPageOnOtherSite($context);

            $documents = $container->get(Indexer::class)->buildDocumentsForHost(self::HOST);
            $document = array_find($documents, static fn (array $doc): bool => $doc['id'] === $page->id);
            self::assertNotNull($document);
            self::assertSame($page->slug, $document['slug']);
            self::assertSame('https://'.self::HOST.'/'.$page->slug, $document['url']);
            self::assertSame($page->h1, $document['h1']);
            self::assertSame($page->h1, $document['title']);
            self::assertIsString($document['content']);
            self::assertStringStartsWith(self::HOST.' ', $document['content']);
            self::assertStringContainsString('ms-message_'.self::HOST.'/'.$page->slug, $document['content']);
            self::assertSame($caller, $context->currentPage);
            self::assertSame($caller->host, $context->getMainHost());
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    public function testIncrementalIndexRestoresContextWhenDocumentListenerThrows(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $context = $container->get(RequestContext::class);
        $caller = $this->switchToPageOnOtherSite($context);
        $page = $this->createPage('listener-failure');

        $observedPage = null;
        $container->get('event_dispatcher')->addListener(
            SearchDocumentEvent::class,
            static function () use ($context, &$observedPage): never {
                $observedPage = $context->currentPage;

                throw new RuntimeException('Document listener failed');
            },
        );

        $container->get(Indexer::class)->indexPage($page);

        self::assertSame($page, $observedPage);
        self::assertSame($caller, $context->currentPage);
        self::assertSame($caller->host, $context->getMainHost());
    }

    public function testNoindexPageIsNotIndexed(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $searcher = $container->get(Searcher::class);

        $nonce = 'hidnonce'.bin2hex(random_bytes(4));
        $page = $this->createPage($nonce);
        $page->metaRobots = 'noindex,nofollow';

        $em->persist($page);
        $em->flush();

        $pageId = $page->id;

        try {
            self::assertNotContains($pageId, array_column($searcher->search(self::HOST, $nonce)['hits'], 'id'));
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    /** A page already indexed and then set to noindex leaves the index on save. */
    public function testPageSetToNoindexLeavesTheIndexOnSave(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $searcher = $container->get(Searcher::class);

        $nonce = 'unidx'.bin2hex(random_bytes(4));
        $page = $this->createPage($nonce);
        $em->persist($page);
        $em->flush();

        $pageId = $page->id;

        try {
            self::assertContains($pageId, array_column($searcher->search(self::HOST, $nonce)['hits'], 'id'));

            $page->metaRobots = 'noindex,nofollow';
            $em->flush();

            self::assertNotContains($pageId, array_column($searcher->search(self::HOST, $nonce)['hits'], 'id'));
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    public function testLocaleFilterNarrowsResults(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $searcher = $container->get(Searcher::class);

        $nonce = 'locnonce'.bin2hex(random_bytes(4));
        $enPage = $this->createPage($nonce, 'en');
        $frPage = $this->createPage($nonce, 'fr');

        $em->persist($enPage);
        $em->persist($frPage);
        $em->flush();

        try {
            $frHits = array_column($searcher->search(self::HOST, $nonce, locale: 'fr')['hits'], 'id');
            self::assertContains($frPage->id, $frHits);
            self::assertNotContains($enPage->id, $frHits);
        } finally {
            $em->remove($enPage);
            $em->remove($frPage);
            $em->flush();
        }
    }

    public function testBlankQueryReturnsNoHits(): void
    {
        self::bootKernel();
        $searcher = self::getContainer()->get(Searcher::class);

        self::assertSame(0, $searcher->search(self::HOST, '   ')['totalHits']);
    }

    /**
     * Extension seam: a listener appends a custom attribute to the document and
     * it round-trips back into the search hit (retrieved via `*`).
     */
    public function testEventListenerContributesCustomAttribute(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $searcher = $container->get(Searcher::class);

        $container->get('event_dispatcher')->addListener(
            SearchDocumentEvent::class,
            static fn (SearchDocumentEvent $event) => $event->setAttribute('productCode', 'FRALP'.$event->getPage()->id),
        );

        $nonce = 'evtnonce'.bin2hex(random_bytes(4));
        $page = $this->createPage($nonce);
        $em->persist($page);
        $em->flush();

        try {
            $container->get(Indexer::class)->reindexHost(self::HOST);
            $hits = $searcher->search(self::HOST, $nonce)['hits'];
            $hit = array_find($hits, static fn (array $h): bool => $h['id'] === $page->id);

            self::assertSame('FRALP'.$page->id, $hit['productCode'] ?? null);
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    /**
     * The same custom attribute must also be indexed on the incremental path
     * (a normal admin save → Messenger → indexPage), not just on full reindex.
     */
    public function testEventListenerContributesOnIncrementalSave(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $searcher = $container->get(Searcher::class);

        $container->get('event_dispatcher')->addListener(
            SearchDocumentEvent::class,
            static fn (SearchDocumentEvent $event) => $event->setAttribute('productCode', 'INC'.$event->getPage()->id),
        );

        $nonce = 'incattr'.bin2hex(random_bytes(4));
        $page = $this->createPage($nonce);
        $em->persist($page);
        $em->flush();

        try {
            $hits = $searcher->search(self::HOST, $nonce)['hits'];
            $hit = array_find($hits, static fn (array $h): bool => $h['id'] === $page->id);

            self::assertSame('INC'.$page->id, $hit['productCode'] ?? null);
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    /**
     * Extension seam: an extra filter narrows results and facets aggregate, both
     * over a filterable attribute (`tags` here, a custom one for a real catalog).
     */
    public function testExtraFilterAndFacetsOverFilterableAttribute(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $searcher = $container->get(Searcher::class);

        $nonce = 'facnonce'.bin2hex(random_bytes(4));
        $hard = $this->createPage($nonce);
        $hard->setTags('hard');

        $easy = $this->createPage($nonce.'b');
        $easy->setTags('easy');
        $easy->mainContent = 'A unique marker '.$nonce.' used by the full-text search test.';

        $em->persist($hard);
        $em->persist($easy);
        $em->flush();

        try {
            $container->get(Indexer::class)->reindexHost(self::HOST);

            $filtered = $searcher->search(self::HOST, $nonce, filter: "tags = 'hard'", facets: ['tags']);
            $ids = array_column($filtered['hits'], 'id');

            self::assertContains($hard->id, $ids);
            self::assertNotContains($easy->id, $ids);
            self::assertArrayHasKey('tags', $filtered['facets']);
        } finally {
            $em->remove($hard);
            $em->remove($easy);
            $em->flush();
        }
    }

    /**
     * The index holds what visitors read — post-typography text, so `l’exemple`
     * with a curly apostrophe — while a visitor types `l'exemple`. Both
     * spellings must find the page.
     */
    public function testStraightApostropheQueryMatchesCurlyIndexedContent(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $searcher = $container->get(Searcher::class);

        $nonce = 'apo'.bin2hex(random_bytes(4));
        $page = $this->createPage($nonce);
        $page->mainContent = "Suivez l'aventure{$nonce} sans attendre.";

        $em->persist($page);
        $em->flush();

        try {
            $container->get(Indexer::class)->reindexHost(self::HOST);

            // Premise: the render-time Typographer curled the source
            // apostrophe before indexing.
            $hits = $searcher->search(self::HOST, 'l’aventure'.$nonce)['hits'];
            $hit = array_find($hits, static fn (array $h): bool => $h['id'] === $page->id);
            self::assertNotNull($hit, 'Curly-apostrophe query found nothing');
            self::assertIsArray($hit['_formatted']);
            self::assertIsString($hit['_formatted']['content']);
            self::assertStringContainsString('’', $hit['_formatted']['content']);

            // The user-facing property: a plain keyboard apostrophe matches.
            self::assertContains(
                $page->id,
                array_column($searcher->search(self::HOST, "l'aventure".$nonce)['hits'], 'id'),
                'Straight-apostrophe query missed the curly-indexed page'
            );

            // The word on its own finds it too: the elision is split off.
            self::assertContains(
                $page->id,
                array_column($searcher->search(self::HOST, 'aventure'.$nonce)['hits'], 'id'),
                'Bare-word query missed the elided word'
            );
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    /**
     * Hits carry the cropped highlight snippet but not the full page body — the
     * raw `content` is retrieved only to feed the snippet, then dropped.
     */
    public function testHitsExposeSnippetButNotRawContent(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $searcher = $container->get(Searcher::class);

        $nonce = 'snipnonce'.bin2hex(random_bytes(4));
        $page = $this->createPage($nonce);
        $em->persist($page);
        $em->flush();

        try {
            $container->get(Indexer::class)->reindexHost(self::HOST);
            $hits = $searcher->search(self::HOST, $nonce)['hits'];
            $hit = array_find($hits, static fn (array $h): bool => $h['id'] === $page->id);
            self::assertNotNull($hit);

            self::assertArrayNotHasKey('content', $hit);
            self::assertIsArray($hit['_formatted']);
            self::assertIsString($hit['_formatted']['content']);
            self::assertStringContainsString($nonce, $hit['_formatted']['content']);
        } finally {
            $em->remove($page);
            $em->flush();
        }
    }

    private function switchToPageOnOtherSite(RequestContext $context): Page
    {
        $caller = new Page();
        $caller->host = 'pushword.piedweb.com';
        $context->switchSite($caller);

        return $caller;
    }

    private function createPage(string $nonce, string $locale = 'en'): Page
    {
        $page = new Page();
        $page->host = self::HOST;
        $page->locale = $locale;
        $page->slug = 'search-it-'.$locale.'-'.$nonce;
        $page->h1 = 'Indexable Page';
        $page->mainContent = 'A unique marker '.$nonce.' used by the full-text search test.';
        $page->publishedAt = new DateTime('-1 day');

        return $page;
    }
}
