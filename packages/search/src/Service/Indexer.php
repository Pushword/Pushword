<?php

declare(strict_types=1);

namespace Pushword\Search\Service;

use Closure;
use Psr\Log\LoggerInterface;
use Pushword\Core\Cache\RenderEpoch;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Router\PushwordRouteGenerator;
use Pushword\Core\Site\RequestContext;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Search\Event\SearchDocumentEvent;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Feeds pages into the per-host Loupe index.
 *
 * Indexes published pages only (snippets and media are out of scope for v1).
 */
final readonly class Indexer
{
    public function __construct(
        private IndexManager $indexManager,
        private TextExtractor $textExtractor,
        private PageRepository $pageRepository,
        private PushwordRouteGenerator $routeGenerator,
        private SiteRegistry $siteRegistry,
        private RequestContext $requestContext,
        private EventDispatcherInterface $eventDispatcher,
        private RenderEpoch $renderEpoch,
        private ExtractedTextCache $textCache,
        private LocaleSwitcher $localeSwitcher,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Synchronize the whole index for a host.
     *
     * @return int the number of indexed pages
     */
    public function reindexHost(string $host): int
    {
        $host = $this->siteRegistry->get($host)->getMainHost();

        $documents = $this->buildDocumentsForHost($host);
        $this->indexManager->replaceAll($host, $documents);

        return \count($documents);
    }

    /**
     * The documents indexed for a host — also the source of the static
     * `search.json` fallback.
     *
     * @param bool $reuseUnchanged take the text of a page nothing has touched since a
     *                             build rendered it from the cache instead of rendering it again
     *
     * @return list<array<string, mixed>>
     */
    public function buildDocumentsForHost(string $host, bool $reuseUnchanged = false): array
    {
        // Sampled before any render, like the static build: a bump landing meanwhile
        // must leave these texts looking stale.
        $renderEpoch = $this->renderEpoch->get($host);
        $extract = fn (Page $page): string => $this->textCache->get($host, $page, $renderEpoch, $this->textExtractor->extract(...), $reuseUnchanged);

        /** @var list<Page> $pages */
        $pages = $this->pageRepository
            ->getIndexablePagesQuery($host, '')
            ->getQuery()
            ->getResult();

        $documents = [];
        foreach ($pages as $page) {
            // A single page whose body can't render must not abort the whole
            // host rebuild — skip it (logged) and index the rest.
            try {
                $documents[] = $this->buildDocument($page, $extract);
            } catch (Throwable $throwable) {
                $this->logger?->warning('Search: skipped indexing page {id} during host reindex — {error}', [
                    'id' => $page->id,
                    'error' => $throwable->getMessage(),
                ]);
            }
        }

        return $documents;
    }

    /**
     * Stores the text of a page the static build has just rendered, while its body is
     * still in memory, for {@see buildDocumentsForHost()} to find.
     */
    public function rememberText(Page $page, string $renderEpoch): void
    {
        if ($page->isIndexable()) {
            $host = $this->siteRegistry->get($page->host)->getMainHost();
            $this->textCache->remember($host, $page, $renderEpoch, $this->textExtractor->extract($page));
        }
    }

    /**
     * Upsert (or remove) a single page in its host index — incremental path.
     */
    public function indexPage(Page $page): void
    {
        if (! $page->isIndexable()) {
            if (null !== $page->id) {
                $this->indexManager->getLoupe($page->host)->deleteDocument($page->id);
            }

            return;
        }

        // Building the document renders the page body; a page whose content
        // can't render (e.g. not-yet-converted block-editor JSON) is skipped.
        try {
            $document = $this->buildDocument($page);
        } catch (Throwable $throwable) {
            $this->logger?->warning('Search: skipped reindexing page {id} — {error}', [
                'id' => $page->id,
                'error' => $throwable->getMessage(),
            ]);

            return;
        }

        $this->indexManager->addDocument($page->host, $document);
    }

    public function removePage(int $pageId, string $host): void
    {
        if (! $this->indexManager->exists($host)) {
            return;
        }

        $this->indexManager->getLoupe($host)->deleteDocument($pageId);
    }

    /**
     * @param (Closure(Page): string)|null $extract
     *
     * @return array<string, mixed>
     */
    private function buildDocument(Page $page, ?Closure $extract = null): array
    {
        // Render the page as its visitors read it: its site, itself as the current page,
        // its language. The caller may be an admin or a command in another one.
        $previousHost = $this->requestContext->getMainHost();
        $previousPage = $this->requestContext->currentPage;
        $previousLocale = $this->localeSwitcher->getLocale();
        $this->requestContext->switchSite($page);
        $this->localeSwitcher->setLocale('' !== $page->locale ? $page->locale : $this->requestContext->currentSite->locale);

        try {
            $document = [
                'id' => $page->id,
                'host' => $page->host,
                'locale' => $page->locale,
                'slug' => $page->getRealSlug(),
                'url' => $this->routeGenerator->generate($page, true),
                'title' => '' !== $page->title ? $page->title : $page->h1,
                'h1' => $page->h1,
                'tags' => $page->getTagList(),
                'content' => $extract instanceof Closure ? $extract($page) : $this->textExtractor->extract($page),
            ];

            return $this->eventDispatcher->dispatch(new SearchDocumentEvent($document, $page))->getDocument();
        } finally {
            $this->requestContext->switchSite($previousHost);
            $this->requestContext->currentPage = $previousPage;
            $this->localeSwitcher->setLocale($previousLocale);
        }
    }
}
