<?php

declare(strict_types=1);

namespace Pushword\Search\Tests;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Content\ContentPipelineFactory;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\EditorNotice\TwigErrorMarker;
use Pushword\Core\Site\RequestContext;
use Pushword\Search\Event\SearchDocumentEvent;
use Pushword\Search\Service\Indexer;
use Pushword\Search\Service\Searcher;
use RuntimeException;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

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
     * through the entity listener + Messenger handler, with no manual reindex,
     * once the request that made it is over.
     */
    public function testIncrementalListenerIndexesAndRemovesOnceTheRequestIsOver(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $searcher = $container->get(Searcher::class);

        $nonce = 'incnonce'.bin2hex(random_bytes(4));
        $page = $this->createPage($nonce);

        $em->persist($page);
        $this->saveAndTerminate($em);

        $pageId = $page->id;

        $afterSave = $searcher->search(self::HOST, $nonce);
        self::assertContains($pageId, array_column($afterSave['hits'], 'id'));

        $em->remove($page);
        $this->saveAndTerminate($em);

        $afterDelete = $searcher->search(self::HOST, $nonce);
        self::assertNotContains($pageId, array_column($afterDelete['hits'], 'id'));
    }

    /** `pw:flat:sync` and Messenger workers save pages without any request to terminate. */
    #[TestWith(['console'])]
    #[TestWith(['handled message'])]
    #[TestWith(['failed message'])]
    public function testAPageSavedOutsideOfARequestIsIndexed(string $end): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $nonce = 'outside'.bin2hex(random_bytes(4));
        $page = $this->createPage($nonce);
        $em->persist($page);
        $em->flush();

        try {
            $message = new Envelope(new stdClass());
            $container->get(EventDispatcherInterface::class)->dispatch(...match ($end) {
                'console' => [new ConsoleTerminateEvent(new Command('test'), new ArrayInput([]), new NullOutput(), 0), ConsoleEvents::TERMINATE],
                'handled message' => [new WorkerMessageHandledEvent($message, 'async')],
                default => [new WorkerMessageFailedEvent($message, 'async', new RuntimeException('failed'))],
            });

            $hits = $container->get(Searcher::class)->search(self::HOST, $nonce)['hits'];
            self::assertContains($page->id, array_column($hits, 'id'));
        } finally {
            // A handled message clears the EntityManager.
            $saved = $em->find(Page::class, $page->id);
            self::assertInstanceOf(Page::class, $saved);
            $em->remove($saved);
            $this->saveAndTerminate($em);
        }
    }

    public function testIncrementalIndexingRendersConversation(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $context = $container->get(RequestContext::class);
        $label = 'ask'.bin2hex(random_bytes(4));
        $page = $this->createPage('contact'.bin2hex(random_bytes(4)));
        $page->mainContent = "{{ conversationFormBtn('$label') }}";

        $em->persist($page);
        $this->saveAndTerminate($em);

        try {
            self::assertNull($context->currentPage);
            $hits = $container->get(Searcher::class)->search(self::HOST, $label)['hits'];
            self::assertContains($page->id, array_column($hits, 'id'));

            // The body memoized while indexing is the one any later reader gets.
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

    /** A US visitor searched English pages by the French labels of their components. */
    public function testAPageIsIndexedInItsOwnLanguage(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $localeSwitcher = $container->get(LocaleSwitcher::class);
        $enPage = $this->createPage('lang'.bin2hex(random_bytes(4)));
        $frPage = $this->createPage('lang'.bin2hex(random_bytes(4)), 'fr');
        $enPage->mainContent = "{{ 'cardButtonDefaultLabel'|trans }}";
        $frPage->mainContent = "{{ 'cardButtonDefaultLabel'|trans }}";
        $em->persist($enPage);
        $em->persist($frPage);
        $em->flush();

        try {
            $localeSwitcher->setLocale('de');
            $texts = array_column($container->get(Indexer::class)->buildDocumentsForHost(self::HOST), 'content', 'id');

            self::assertSame('Book', $texts[(int) $enPage->id] ?? null);
            self::assertSame('Réserver', $texts[(int) $frPage->id] ?? null);
            self::assertSame('de', $localeSwitcher->getLocale());
        } finally {
            $em->remove($enPage);
            $em->remove($frPage);
            $em->flush();
        }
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
        $this->saveAndTerminate($em);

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
        $this->saveAndTerminate($em);

        $pageId = $page->id;

        try {
            self::assertContains($pageId, array_column($searcher->search(self::HOST, $nonce)['hits'], 'id'));

            $page->metaRobots = 'noindex,nofollow';
            $this->saveAndTerminate($em);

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
        $this->saveAndTerminate($em);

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
        $this->saveAndTerminate($em);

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

    /** Indexing waits for the end of the request, when the response is already sent. */
    private function saveAndTerminate(EntityManagerInterface $em): void
    {
        $em->flush();

        self::assertInstanceOf(TerminableInterface::class, self::$kernel);
        self::$kernel->terminate(new Request(), new Response());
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
