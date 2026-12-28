<?php

declare(strict_types=1);

namespace Pushword\Core\Twig;

use DateTime;
use Doctrine\Common\Collections\Collection;
use InvalidArgumentException;
use LogicException;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use Pagerfanta\PagerfantaInterface;
use Pagerfanta\Position\PagePosition;
use Pagerfanta\Position\Position;
use Pagerfanta\RouteGenerator\PositionRouteGeneratorDecorator;
use Pagerfanta\RouteGenerator\PositionRouteGeneratorFactoryInterface;
use Pagerfanta\Twig\View\TwigView;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Event\PagesListSearchEvent;
use Pushword\Core\Query\ArrayCriteriaReader;
use Pushword\Core\Query\Condition;
use Pushword\Core\Query\Conjunction;
use Pushword\Core\Query\Field\Strategy\JsonPropertyStrategy;
use Pushword\Core\Query\Group;
use Pushword\Core\Query\Search\PageSearchVocabulary;
use Pushword\Core\Query\Search\SearchParser;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Router\PushwordRouteGenerator;
use Pushword\Core\Service\LinkCollectorService;
use Pushword\Core\Site\RequestContext;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;
use Twig\Environment as Twig;

final class PageExtension
{
    public function __construct(
        private readonly PageRepository $pageRepo,
        private readonly SiteRegistry $apps,
        public Twig $twig,
        private readonly PositionRouteGeneratorFactoryInterface $routeGeneratorFactory,
        private readonly LinkCollectorService $linkCollector,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly Security $security,
        private readonly RequestContext $requestContext,
        private readonly PushwordRouteGenerator $routes,
    ) {
    }

    #[AsTwigFunction('pageContainsBlock')]
    public function pageContainsBlock(Page $page, string $blockId): bool
    {
        $mainContent = $page->mainContent;

        if (str_contains($mainContent, '{#'.$blockId.'')) {
            return true;
        }

        if (str_contains($mainContent, 'id="'.$blockId.'"')) {
            return true;
        }

        return str_contains($mainContent, 'id='.$blockId.'');
    }

    #[AsTwigFunction('breadcrumb_list_position')]
    public function getBreadcrumbListPosition(Page $page): int
    {
        if (($parentPage = $page->parentPage) instanceof Page) {
            return $this->getBreadcrumbListPosition($parentPage) + 1;
        }

        return 1;
    }

    /**
     * @param string|string[]|null $host
     *
     * @return string[]
     */
    #[AsTwigFunction('page_uri_list')]
    public function getPageUriList(string|array|null $host = null): array
    {
        $host ??= $this->apps->getCurrentPage()?->host;
        $host ??= $this->apps->getMainHost();

        return $this->pageRepo->getPageUriList($host);
    }

    /**
     * Both entry points take either a search string or the raw array form; this
     * is where the two become the same tree.
     *
     * @param array<mixed>|string $where
     */
    private function criteria(array|string $where, ?Page $currentPage): Group|Condition|null
    {
        if (\is_array($where)) {
            return new ArrayCriteriaReader()->read($where);
        }

        return new SearchParser(new PageSearchVocabulary($currentPage))->parse($where);
    }

    /**
     * @param string|string[]|null               $host
     * @param array<(string|int), string>|string $order
     * @param array<mixed>|string                $where
     * @param int|array<(string|int), int>       $max
     *
     * @return Page[]
     */
    #[AsTwigFunction('pages')]
    public function getPublishedPages(string|array|null $host = null, array|string $where = [], array|string $order = 'weight,publishedAt', array|int $max = 0, bool $withRedirection = false): array
    {
        $currentPage = $this->apps->getCurrentPage();

        if (\is_string($where)) {
            $event = new PagesListSearchEvent($where, $currentPage);
            $this->eventDispatcher->dispatch($event, PagesListSearchEvent::NAME);
            $where = $event->getSearch();
        }

        $criteria = $this->criteria($where, $currentPage);
        $excludeCurrent = new Condition('id', '<>', $currentPage->id ?? 0);
        $criteria = null === $criteria ? $excludeCurrent : new Group(Conjunction::All, [$criteria, $excludeCurrent]);

        // As in pages_list(): 'search' keeps the order the pages are named in. The cut
        // waits for that order, so the limit cannot be left to the query either.
        [$order, $orderBySearch] = $this->splitSearchOrder($order);
        $orderedTerms = $orderBySearch ? $this->termsInOrder($criteria) : [];

        $order = str_replace('priority', 'weight', $order); // bc
        $order = '' === $order ? 'publishedAt,weight' : $order;
        $order = \is_string($order) ? ['key' => str_replace(['↑', '↓'], ['ASC', 'DESC'], $order)]
            : ['key' => $order[0], 'direction' => $order[1]];

        $limit = $this->getLimit($max);
        $pages = $this->pageRepo->getPublishedPages($host ?? $this->apps->getMainHost(), $criteria, $order, [] === $orderedTerms ? $limit : 0, $withRedirection);

        if ([] === $orderedTerms) {
            return $pages;
        }

        $pages = $this->sortBySearch($pages, $orderedTerms);

        return $limit > 0 ? \array_slice($pages, 0, $limit) : $pages;
    }

    /**
     * @param string|string[]|null $host
     */
    #[AsTwigFunction('p')]
    #[AsTwigFunction('loadPageEntity')]
    public function getPublishedPage(string $slug, string|array|null $host = null): ?Page
    {
        return $this->pageRepo->findPublishedPage($slug, $host ?? $this->apps->getMainHost());
    }

    /**
     * @return array<string, string|null>
     */
    private function getPagerRouteParams(): array
    {
        $params = [];
        if ($this->apps->getCurrentPage() instanceof Page) {
            $params['slug'] = $this->apps->getCurrentPage()->slug;
            $params['host'] = $this->apps->getCurrentPage()->host;
        }

        if (null !== ($slug = $this->apps->getCurrentSlug())) {
            $params['slug'] = rtrim($slug, '/');
        }

        return $params;
    }

    private function getPagerRouteName(): string
    {
        $route = $this->apps->getCurrentRoute() ?? 'pushword_page';
        $route .= '' === ($this->apps->getCurrentSlug() ?? '') ? '_homepage' : '';

        return $route.'_pager';
    }

    /**
     * @param string|string[] $host
     *
     * @return string[]
     */
    private function getHost(array|string $host, ?Page $currentPage = null): array
    {
        if ('' !== $host) {
            return is_string($host) ? [$host] : $host;
        }

        if ($currentPage instanceof Page) {
            return [$currentPage->host];
        }

        return [$this->apps->get()->getMainHost(), ''];
    }

    /**
     * @param array<array{
     *      id: ?string,
     *      page: Page,
     *      image: Media|string,
     *      imageAlt: ?string,
     *      title: ?string,
     *      link: ?string,
     *      obfuscateLink: ?bool,
     *      date: DateTime|string|null,
     *      title_tag: ?string,
     *      showInfoButton: ?bool,
     *      infoLinkLabel: ?string,
     *      buttonLink: ?string,
     *      buttonLinkLabel: ?string,
     *      description: ?string,
     * }> $items items to render
     */
    #[AsTwigFunction('card_list', needsEnvironment: false, isSafe: ['html'])]
    public function renderCardList(
        array $items,
        string $wrapperClass = '',
        string $id = '',
    ): string {
        return $this->twig->render(
            $this->apps->get()->getView('/component/cardList.html.twig'),
            [
                'items' => $items,
                'wrapperClass' => $wrapperClass,
                'id' => $id,
                'isCardList' => true,
            ]
        );
    }

    /**
     * @param string|array<mixed>                $search
     * @param string|array<(string|int), string> $order
     * @param int|array<(string|int)>            $max         if max is int => max result,
     *                                                        if max is array => paginate where 0
     *                                                        => item per page and 1 (fac) maxPage
     *                                                        array is a legacy alias for maxPages
     * @param Page|null                          $currentPage DO NOT USE OUTSIDE PUSHWORD PACKAGES
     * @param string|string[]                    $host        DO NOT USE OUTSIDE PUSHWORD PACKAGES
     */
    #[AsTwigFunction('pages_list', needsEnvironment: false, isSafe: ['html'])]
    public function renderPagesList(
        array|string $search = '',
        int|array|string $max = 0,
        array|string $order = 'publishedAt,weight',
        string $view = '',
        int|string $maxPages = 0,
        string $wrapperClass = '',
        string $id = '',

        // next properties are not documented, do not use outside pushword packages
        array|string $host = '',
        ?Page $currentPage = null,
        bool $excludeAlreadyLinked = false,
        bool $indexableOnly = true,
        bool $published = true,
    ): string {
        $currentPage ??= $this->apps->getCurrentPage();

        // normalize args
        $maxPages = (int) $maxPages;
        if (is_array($max)) {
            if (0 !== $maxPages) {
                throw new LogicException('maxPages is not supported when max is an array');
            }

            $maxPages = (int) ($max[1] ?? 0);
            $max = (int) ($max[0] ?? 0);
        }

        $max = (int) $max;
        // $max < 1 means "no limit": the repository's limit() treats 0 as unlimited, so
        // omitting max — e.g. pages_list('slug:a OR slug:b') — renders every matching page
        // instead of throwing (which surfaced as a 500 on the rendered content block).
        // Pagination still needs a positive per-page count, so guard only that combination.
        if ($max < 1) {
            if ($maxPages > 1) {
                throw new LogicException('pages_list: "max" (items per page) must be >= 1 when paginating with maxPages.');
            }

            $max = 0;
        }

        // end normalize args

        $view = match (true) {
            'card' === $view => '/component/pages_list_card.html.twig',
            'horizontalScroll' === $view => '/component/pages_list_horizontal.html.twig',
            \in_array($view, ['', 'list'], true) => '/component/pages_list.html.twig',
            // A bare name is a display variant a site provides by convention as
            // /component/pages_list_<name>.html.twig; a path passes through as-is.
            ! str_contains($view, '/') && ! str_contains($view, '.') => '/component/pages_list_'.$view.'.html.twig',
            default => $view,
        };

        if (\is_string($search)) {
            $event = new PagesListSearchEvent($search, $currentPage);
            $this->eventDispatcher->dispatch($event, PagesListSearchEvent::NAME);
            $search = $event->getSearch();
        }

        $search = $this->criteria($search, $currentPage) ?? [];

        // `order: 'search'` keeps the pages in the order their slugs or properties are
        // written — a curated row of cards, which no column can express. Whatever follows
        // it (`search, weight ↓`) orders the rest, so pages the search does not name
        // follow in a stable order rather than in whatever the database returns.
        [$order, $orderBySearch] = $this->splitSearchOrder($order);
        $orderedTerms = $orderBySearch ? $this->termsInOrder($search) : [];

        $order = str_replace('priority', 'weight', $order); // bc
        $order = '' === $order ? 'publishedAt,weight' : $order;
        $order = \is_string($order) ? ['key' => str_replace(['↑', '↓'], ['ASC', 'DESC'], $order)]
            : ['key' => $order[0], 'direction' => $order[1]];

        $host = $this->getHost($host, $currentPage);

        // When paginating, "max" counts the cards of one pager page: the query has to cover
        // every page the pager may show, or pages 2+ have nothing left to slice.
        $limit = $maxPages > 1 ? $max * $maxPages : $max;

        // Ordering by the search happens on the result, so the cut has to wait for it:
        // limiting in SQL would drop pages the curated order puts first.
        $queryLimit = [] === $orderedTerms ? $limit : 0;

        $queryBuilder = $published
            ? $this->pageRepo->getPublishedPageQueryBuilder($host, $search, $order, $queryLimit)
            : $this->pageRepo->getUnpublishedPageQueryBuilder($host, $search, $order, $queryLimit);

        // Always, whatever the search says. A `slug:` used to switch this off, on the
        // assumption that naming a page means wanting that page — but the sniff was a
        // substring test on the whole expression, so it also switched the locale off
        // for every other term ORed with it, and fired on any prefix ending in `slug:`.
        $locale = $currentPage->locale ?? '';
        if ('' === $locale) {
            $locale = $this->apps->getLocale();
        }

        $this->pageRepo->andLocale($queryBuilder, $locale);

        $this->pageRepo->andNotRedirection($queryBuilder);

        if ($indexableOnly) {
            $this->pageRepo->andIndexable($queryBuilder);
        }

        if ($currentPage instanceof Page) {
            $queryBuilder->andWhere('p.id <> '.($currentPage->id ?? 0));
        }

        if ($excludeAlreadyLinked) {
            // Excluding in the query, not on the result, so that "max" still counts the pages
            // that survived the exclusion instead of being spent on pages we then drop.
            $this->pageRepo->andNotSlug($queryBuilder, array_keys($this->linkCollector->getRegisteredSlugs()));
        }

        /** @var Page[] */
        $pages = $queryBuilder->getQuery()->getResult();

        if ([] !== $orderedTerms) {
            $pages = $this->sortBySearch($pages, $orderedTerms);
            if ($limit > 0) {
                $pages = \array_slice($pages, 0, $limit);
            }
        }

        if ($maxPages > 1) {
            $pagerfanta = $this->paginate($pages, $max, $maxPages);
            if ($this->apps->getCurrentPager() > $pagerfanta->getNbPages()) {
                return '';
            }

            $pages = [...$pagerfanta->getCurrentPageResults()];
        }

        if ($excludeAlreadyLinked) {
            // A rendered card is a link too: the LinkCollector filter only registers what the
            // raw prose links, never what a previous list displayed. Paginated lists register
            // their current page results only — the other pager pages are not rendered.
            $this->linkCollector->registerAll($pages);
        }

        $template = $this->apps->get()->getView($view);

        // $rendered = preg_replace('/\n+/', '\n', $rendered);
        // $rendered = trim($rendered);

        return $this->twig->render($template, [
            'pager_route' => $this->getPagerRouteName(),
            'pager_route_params' => $this->getPagerRouteParams(),
            'pages' => $pages,
            'pager' => $pagerfanta ?? null,
            'id' => $id,
            'wrapperClass' => $wrapperClass,
        ]);
    }

    /**
     * Splits a leading `search` off an order expression: `search, weight ↓` means the
     * named pages first, in the order written, then that column for everything else. Alone,
     * it leaves an empty expression, which falls back to the default order below.
     *
     * @param array<(string|int), string>|string $order
     *
     * @return array{array<(string|int), string>|string, bool} the order left to the query,
     *                                                         and whether the search drives it
     */
    private function splitSearchOrder(array|string $order): array
    {
        if (! \is_string($order) || 1 !== preg_match('/^search\b\s*,?\s*(.*)$/', trim($order), $matches)) {
            return [$order, false];
        }

        return [$matches[1], true];
    }

    /**
     * The exact `slug:` and `prop:key:value` terms of a search, in the order it
     * names them, as field and value.
     *
     * `slug:` compiles to a LIKE (`slug:%partial%` is documented), so a pattern
     * matching more than one page is skipped: it has no single position to hold.
     * A property value may be shared, and its pages then share its position.
     *
     * @param array<mixed>|Condition|Group $criteria
     *
     * @return list<array{string, string}>
     */
    private function termsInOrder(array|Condition|Group $criteria): array
    {
        if ($criteria instanceof Group) {
            $terms = [];
            foreach ($criteria->children as $child) {
                $terms = [...$terms, ...$this->termsInOrder($child)];
            }

            return $terms;
        }

        if (! $criteria instanceof Condition || ! \is_string($criteria->value)) {
            return [];
        }

        $named = match (true) {
            'slug' === $criteria->field => ! str_contains($criteria->value, '%'),
            str_starts_with($criteria->field, JsonPropertyStrategy::PREFIX) => '=' === $criteria->operator,
            default => false,
        };

        return $named ? [[$criteria->field, $criteria->value]] : [];
    }

    /**
     * @param Page[]                      $pages
     * @param list<array{string, string}> $terms
     *
     * @return Page[]
     */
    private function sortBySearch(array $pages, array $terms): array
    {
        $rank = static function (Page $page) use ($terms): int {
            foreach ($terms as $position => [$field, $value]) {
                $actual = 'slug' === $field
                    ? $page->slug
                    : $page->getCustomProperty(substr($field, \strlen(JsonPropertyStrategy::PREFIX)));

                if (\is_scalar($actual) && (string) $actual === $value) {
                    return $position;
                }
            }

            // A page the search does not name — matched by another term of the same
            // expression — ranks last and, sorting being stable since PHP 8, keeps the
            // order the query returned it in.
            return \PHP_INT_MAX;
        };

        usort($pages, static fn (Page $a, Page $b): int => $rank($a) <=> $rank($b));

        return $pages;
    }

    /**
     * Editorial counterpart of pages_list(): same arguments, same rendering, but over
     * the pages that are NOT online right now — never scheduled (publishedAt IS NULL)
     * and scheduled for later. Meant for back-office/debug pages listing what a host
     * still has in the pipe, which no other twig function can reach.
     *
     * Renders nothing unless a ROLE_EDITOR is logged in. Safe against the render cache:
     * the markdown cache keys fragments on their post-Twig text (see Markdown filter),
     * so an editor render and a visitor render never share a cache entry.
     *
     * Unlike pages_list(), noindex pages are kept: a draft list that silently drops them
     * would hide exactly the pages an editor is looking for.
     *
     * @param string|array<mixed>                $search
     * @param int|array<(string|int)>            $max
     * @param string|array<(string|int), string> $order
     * @param Page|null                          $currentPage DO NOT USE OUTSIDE PUSHWORD PACKAGES
     * @param string|string[]                    $host        DO NOT USE OUTSIDE PUSHWORD PACKAGES
     */
    #[AsTwigFunction('draft_list', needsEnvironment: false, isSafe: ['html'])]
    public function renderDraftList(
        array|string $search = '',
        int|array|string $max = 0,
        array|string $order = 'publishedAt,weight',
        string $view = '',
        int|string $maxPages = 0,
        string $wrapperClass = '',
        string $id = '',

        // next properties are not documented, do not use outside pushword packages
        array|string $host = '',
        ?Page $currentPage = null,
    ): string {
        if (! $this->security->getToken() instanceof TokenInterface || ! $this->security->isGranted('ROLE_EDITOR')) {
            return '';
        }

        return $this->renderPagesList(
            search: $search,
            max: $max,
            order: $order,
            view: $view,
            maxPages: $maxPages,
            wrapperClass: $wrapperClass,
            id: $id,
            host: $host,
            currentPage: $currentPage,
            indexableOnly: false,
            published: false,
        );
    }

    /**
     * @param array<string, mixed>       $options
     * @param PagerfantaInterface<mixed> $pagerfanta
     *
     * @throws InvalidArgumentException if the $viewName argument is an invalid type
     */
    #[AsTwigFunction('pager', needsEnvironment: false, isSafe: ['html'])]
    public function renderPager(
        PagerfantaInterface $pagerfanta,
        array $options = [],
        string $template = '/component/pager.html.twig'
    ): string {
        $pagerFantaTwigView = new TwigView($this->twig, $this->apps->get()->getView($template));

        $page = $this->apps->getCurrentPage();
        $routes = $page instanceof Page && ([] === $options || ($options['routeName'] ?? null) === $this->getPagerRouteName())
            ? new PositionRouteGeneratorDecorator(function (Position $position) use ($page): string {
                assert($position instanceof PagePosition);

                return $this->routes->generate($page, pager: $position->page);
            })
            : $this->routeGeneratorFactory->createPositionRouteGenerator($options);

        return $pagerFantaTwigView
            ->render($pagerfanta, $routes, $options)
            .($pagerfanta->hasNextPage() ? '<!-- pager:'.$pagerfanta->getNextPage().' -->' : '');
    }

    /**
     * @param int|array<(string|int), int> $max
     */
    private function getLimit(array|int $max): int
    {
        return \is_int($max) ? $max : (isset($max[1]) ? $max[1] * $max[0] : 0);
    }

    /**
     * @template T
     *
     * @param array<array-key, T> $items
     *
     * @return PagerfantaInterface<T>
     */
    #[AsTwigFunction('paginate')]
    public function paginate(array $items, int $perPage, ?int $maxPages = null): PagerfantaInterface
    {
        $pager = new Pagerfanta(new ArrayAdapter($items))->setMaxPerPage($perPage);
        if (null !== $maxPages) {
            $pager->setMaxNbPages($maxPages);
        }

        $lastPage = $pager->getNbPages();
        $this->requestContext->registerPagination($lastPage);

        // Inline Twig turns rendering exceptions into editor notices. The controller
        // checks the requested number after all lists have supplied their bounds.
        return $pager->setCurrentPage(min($this->apps->getCurrentPager(), $lastPage));
    }

    /**
     * @param Collection<int, Page> $pages
     *
     * @return Collection<int, Page>
     */
    #[AsTwigFilter('exported_pages')]
    public function exportedPages(Collection $pages): Collection
    {
        return $this->pageRepo->exportedPages($pages);
    }

    /**
     * @param Collection<int, Page> $pages
     *
     * @return Collection<int, Page>
     */
    #[AsTwigFilter('indexable_pages')]
    public function indexablePages(Collection $pages): Collection
    {
        return $this->pageRepo->indexablePages($pages);
    }

    #[AsTwigFunction('isInstanceOfPage')]
    public function isInstanceOfPage(mixed $value): bool
    {
        if (! \is_object($value)) {
            return false;
        }

        return $value instanceof Page;
    }
}
