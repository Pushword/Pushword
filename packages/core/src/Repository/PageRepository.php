<?php

declare(strict_types=1);

namespace Pushword\Core\Repository;

use DateTime;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Selectable;
use Doctrine\ORM\Events;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectRepository;
use InvalidArgumentException;
use LogicException;
use Pushword\Admin\Controller\PageCheatSheetCrudController;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\MediaUsage;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\ValueObject\PageRedirection;
use Pushword\Core\PropertySchema\PagePropertySchemaRegistry;
use Pushword\Core\Query\ArrayCriteriaReader;
use Pushword\Core\Query\Condition;
use Pushword\Core\Query\Field\Strategy\JsonPropertyStrategy;
use Pushword\Core\Query\Group;
use Pushword\Core\Query\PageFieldRegistry;
use Pushword\Core\Query\QueryCompiler;
use RuntimeException;

/**
 * @extends ServiceEntityRepository<Page>
 *
 * @implements Selectable<int, Page>
 * @implements ObjectRepository<Page>
 *
 * @method Page[] findAll()
 *
 * @phpstan-type CorpusState array{pages: int, lastEditAt: int|null}
 * @phpstan-type StaticPageMetadata array{id: int, slug: string, updatedAt: DateTimeInterface, holdPublicationAt: ?DateTimeInterface, redirectFrom: array<string, int>, redirectContent: string}
 */
#[AsDoctrineListener(event: Events::onClear)]
class PageRepository extends ServiceEntityRepository implements ObjectRepository, Selectable
{
    use TagsRepositoryTrait;

    /** Filenames per candidate query. Two bound parameters each, well under SQLite's ceiling. */
    private const int REFERENCING_NAME_CHUNK = 100;

    /** Candidate pages read at once, so their content is never all in memory together. */
    private const int REFERENCING_PAGE_BATCH = 200;

    /** @var array<string, array<string, Page>> host => [slug => Page] */
    private array $slugCache = [];

    /** @var array<string, true> */
    private array $warmedHosts = [];

    /**
     * Slugs that have been definitively resolved (found or not) per host, so
     * getPageBySlug() can short-circuit to the slug cache (or null) without a
     * query. Populated by single lookups and by warmupSlugCacheFor().
     *
     * @var array<string, array<string, true>>
     */
    private array $resolvedSlugs = [];

    /**
     * Slug-existence set per host. Used by the page() Twig function to decide
     * whether an internal redirect target is a known page (in which case the
     * router generates a URL) or an external URL (returned as-is).
     *
     * @var array<string, array<string, true>>
     */
    private array $slugSets = [];

    /**
     * Redirect map per host. Only rows whose main_content starts with
     * "Location:" are kept — on a typical site this is a handful of entries
     * regardless of total page count.
     *
     * @var array<string, array<string, array{url: string, code: int}>>
     */
    private array $redirectMaps = [];

    /**
     * Reverse redirect map per host, built from each page's `redirectFrom` column:
     * old path => destination slug + code. Old paths that collide with a real (or
     * phantom) page slug are skipped — that page wins (see coexistence rule).
     *
     * @var array<string, array<string, array{slug: string, code: int}>>
     */
    private array $redirectFromMaps = [];

    /** @var array<string, true> */
    private array $warmedLightHosts = [];

    /** @var array<int, true> Held pages without a published file, scoped to one static render batch. */
    private array $missingStaticPages = [];

    /** A static build or a page scan reads one immutable corpus from start to end. */
    private bool $lightCachePinned = false;

    /** @var array<string, bool> host => whether any variant page exists */
    private array $hasVariantCache = [];

    /** @var array<string, array{pages: int, lastEditAt: int|null}> host => state, while the corpus is pinned */
    private array $pinnedCorpusStates = [];

    /** @var array<string, array<string, int>> host => slug => times findPublishedPage() was asked for it, while pinned */
    private array $pinnedPageRequests = [];

    /** @var array<string, array<string, Page|null>> host => slug => page, until the next clear */
    private array $pinnedPages = [];

    public function __construct(
        ManagerRegistry $registry,
        private readonly PagePropertySchemaRegistry $schemaRegistry,
        // #[Autowire('%pw.public_media_dir%')]
        // private readonly string $publicMediaDir,
    ) {
        parent::__construct($registry, Page::class);
    }

    /**
     * @api Explicit host-wide preloading for batch operations in site extensions.
     */
    public function warmupSlugCache(string $host): void
    {
        if (isset($this->warmedHosts[$host])) {
            return;
        }

        $pages = $this->findByHost($host);

        $this->slugCache[$host] = [];
        foreach ($pages as $page) {
            $this->slugCache[$host][$page->slug] = $page;
        }

        $this->warmedHosts[$host] = true;
    }

    /**
     * Get a page by slug with per-slug caching. Does NOT auto-warm the full-entity
     * cache: callers that need to preload an entire host should call warmupSlugCache()
     * explicitly (static generation, page scanning). The hot render path goes through
     * resolvePageUriTarget() instead, which uses a scalar light cache.
     */
    public function getPageBySlug(string $slug, string $host): ?Page
    {
        if (isset($this->warmedHosts[$host]) || isset($this->resolvedSlugs[$host][$slug])) {
            return $this->slugCache[$host][$slug] ?? null;
        }

        $page = $this->findOneBy(['slug' => $slug, 'host' => $host]);

        if (null !== $page) {
            $this->slugCache[$host][$slug] = $page;
        }

        $this->resolvedSlugs[$host][$slug] = true;

        return $page;
    }

    /**
     * Batch-resolve a set of slugs for a host in a single query, populating the
     * per-slug cache. The render pipeline (LinkCollector) calls this with the
     * internal-link slugs found in a page body so the downstream Html*Link
     * filters resolve them from cache instead of each firing one getPageBySlug()
     * per link. Both hits and misses are marked resolved, so a slug warmed here
     * never triggers a follow-up query.
     *
     * @param string[] $slugs
     */
    public function warmupSlugCacheFor(array $slugs, string $host): void
    {
        if (isset($this->warmedHosts[$host])) {
            return;
        }

        $pending = [];
        foreach ($slugs as $slug) {
            if ('' !== $slug && ! isset($this->resolvedSlugs[$host][$slug])) {
                $pending[$slug] = true;
            }
        }

        if ([] === $pending) {
            return;
        }

        $pendingSlugs = array_keys($pending);

        foreach ($this->findBy(['slug' => $pendingSlugs, 'host' => $host]) as $page) {
            $this->slugCache[$host][$page->slug] = $page;
        }

        foreach ($pendingSlugs as $slug) {
            $this->resolvedSlugs[$host][$slug] = true;
        }
    }

    /**
     * Populate the lightweight URI cache for a host with a single scalar query.
     * Keeps the slug set and the direct and reverse redirect maps in memory.
     */
    public function warmupSlugCacheLight(string $host): void
    {
        if (isset($this->warmedLightHosts[$host])) {
            return;
        }

        $meta = $this->getClassMetadata();
        $table = $meta->getTableName();
        $slugCol = $meta->getColumnName('slug');
        $hostCol = $meta->getColumnName('host');
        $contentCol = $meta->getColumnName('mainContent');
        $redirectFromCol = $meta->getColumnName('redirectFrom');

        $sql = sprintf('SELECT %s AS slug, %s AS redirect_from,', $slugCol, $redirectFromCol)
            .sprintf(" CASE WHEN %s LIKE 'Location:%%' THEN %s ELSE NULL END AS redirect_content", $contentCol, $contentCol)
            .sprintf(' FROM %s WHERE %s = ?', $table, $hostCol);

        /** @var iterable<array{slug: string, redirect_from: ?string, redirect_content: ?string}> $rows */
        $rows = $this->getEntityManager()->getConnection()->iterateAssociative($sql, [$host]);

        $slugSet = [];
        $redirects = [];
        $redirectFrom = [];
        foreach ($rows as $row) {
            $slug = $row['slug'];
            $slugSet[$slug] = true;

            $redirectContent = $row['redirect_content'];
            $redirection = null === $redirectContent ? null : PageRedirection::fromContent($redirectContent);
            if ($redirection instanceof PageRedirection) {
                $redirects[$slug] = ['url' => $redirection->url, 'code' => $redirection->code];
            }

            $redirectFromJson = $row['redirect_from'];
            if (null === $redirectFromJson || '' === $redirectFromJson) {
                continue;
            }

            /** @var array<string, mixed> $map */
            $map = json_decode($redirectFromJson, true) ?: [];
            foreach ($map as $from => $code) {
                $redirectFrom[$from] ??= ['slug' => $slug, 'code' => is_numeric($code) ? (int) $code : 301];
            }
        }

        $this->slugSets[$host] = $slugSet;
        $this->redirectMaps[$host] = $redirects;
        // A live or phantom page wins over an alias, wherever it appeared in the result.
        $this->redirectFromMaps[$host] = array_diff_key($redirectFrom, $slugSet);
        $this->warmedLightHosts[$host] = true;
    }

    /**
     * Whether a slug exists for the given host (by scalar light cache).
     * Used by the page() Twig function to decide whether an internal redirect
     * target can be handed to the router. First call per host triggers the
     * warmup; subsequent calls are plain array reads. Returns false for the
     * empty-host sentinel (caller resolves via SiteRegistry::getMainHost()).
     */
    public function hasSlug(string $slug, string $host): bool
    {
        if ('' === $host) {
            return false;
        }

        if (! isset($this->warmedLightHosts[$host])) {
            $this->warmupSlugCacheLight($host);
        }

        return isset($this->slugSets[$host][$slug]) || isset($this->redirectFromMaps[$host][$slug]);
    }

    /** Whether a page of the host is stored under this very slug, redirect aliases excluded. */
    public function isPageSlug(string $slug, string $host): bool
    {
        return $this->hasSlug($slug, $host) && isset($this->slugSets[$host][$slug]);
    }

    /**
     * Among the pages a body links to, those not online right now.
     *
     * One scalar query per body: every page rendered asks for all its links, and loading
     * each target, content included, only to read a date was 5 % of a build.
     *
     * @param array<string, string[]> $slugsByHost
     *
     * @return array<string, array<string, true>> host => slug => true
     */
    public function findUnpublishedAmong(array $slugsByHost): array
    {
        if ([] === $slugsByHost) {
            return [];
        }

        /** @var list<array{host: string, slug: string}> $rows */
        $rows = $this->selectAmong($slugsByHost)
            ->andWhere('p.publishedAt IS NULL OR p.publishedAt > :now')
            ->setParameter('now', new DateTime(), 'datetime')
            ->getQuery()
            ->getArrayResult();

        $unpublished = [];
        foreach ($rows as $row) {
            $unpublished[$row['host']][$row['slug']] = true;
        }

        return $unpublished;
    }

    /**
     * Among the pages a body links to, the variants, each with the master it consolidates into.
     *
     * @param array<string, string[]> $slugsByHost
     *
     * @return array<string, array<string, array{slug: string, host: string}>> host => variant slug => master
     */
    public function findVariantMastersAmong(array $slugsByHost): array
    {
        if ([] === $slugsByHost) {
            return [];
        }

        /** @var list<array{host: string, slug: string, masterHost: string, masterSlug: string}> $rows */
        $rows = $this->selectAmong($slugsByHost)
            ->innerJoin('p.variantOf', 'master')
            ->addSelect('master.host AS masterHost', 'master.slug AS masterSlug')
            ->getQuery()
            ->getArrayResult();

        $masters = [];
        foreach ($rows as $row) {
            $masters[$row['host']][$row['slug']] = ['slug' => $row['masterSlug'], 'host' => $row['masterHost']];
        }

        return $masters;
    }

    /**
     * Matches any of these slugs on any of these hosts: a superset, which the caller
     * indexes by host and slug, in exchange for one query whatever the number of hosts.
     *
     * @param non-empty-array<string, string[]> $slugsByHost
     */
    private function selectAmong(array $slugsByHost): QueryBuilder
    {
        return $this->createQueryBuilder('p')
            ->select('p.host AS host', 'p.slug AS slug')
            ->where('p.host IN (:hosts)')
            ->andWhere('p.slug IN (:slugs)')
            ->setParameter('hosts', array_map(strval(...), array_keys($slugsByHost)))
            ->setParameter('slugs', array_values(array_unique(array_merge(...array_values($slugsByHost)))));
    }

    /**
     * Return the redirect target for a slug, or null if the slug is unknown
     * or not a redirect. Triggers warmup on first call per host.
     *
     * @return ?array{url: string, code: int}
     */
    public function getRedirectFor(string $slug, string $host): ?array
    {
        if ('' === $host) {
            return null;
        }

        if (! isset($this->warmedLightHosts[$host])) {
            $this->warmupSlugCacheLight($host);
        }

        if (isset($this->redirectMaps[$host][$slug])) {
            return $this->redirectMaps[$host][$slug];
        }

        $redirectFrom = $this->redirectFromMaps[$host][$slug] ?? null;

        return null !== $redirectFrom
            ? ['url' => '/'.$redirectFrom['slug'], 'code' => $redirectFrom['code']]
            : null;
    }

    /**
     * Resolve an old path registered in some page's redirectFrom to that page's
     * current slug, or null when the path is not a known redirectFrom entry.
     * Lets the render pipeline rewrite an internal link pointing at a renamed
     * page's former slug to its current slug, so the link targets the page
     * directly instead of relying on a 301 hop (mirrors how a renamed media is
     * resolved by its fileNameHistory). Old paths that collide with a live page
     * slug are absent from the map (that page wins — see warmupSlugCacheLight),
     * so this never shadows a real page.
     */
    public function resolveRedirectFromSlug(string $slug, string $host): ?string
    {
        if ('' === $host) {
            return null;
        }

        if (! isset($this->warmedLightHosts[$host])) {
            $this->warmupSlugCacheLight($host);
        }

        return $this->redirectFromMaps[$host][$slug]['slug'] ?? null;
    }

    /**
     * Check if a host's full Page entities are loaded in cache.
     */
    public function isHostWarmed(string $host): bool
    {
        return isset($this->warmedHosts[$host]);
    }

    /**
     * Check if a host's lightweight URI cache is populated.
     */
    public function isHostLightWarmed(string $host): bool
    {
        return isset($this->warmedLightHosts[$host]);
    }

    /**
     * Preserve the scalar slug/redirect maps across clears in the dedicated static
     * render kernel. Calling this for a new build drops any map from the previous one.
     */
    public function pinLightCache(): void
    {
        $this->clearLightCache();
        $this->hasVariantCache = [];
        $this->pinnedCorpusStates = [];
        $this->pinnedPageRequests = [];
        $this->pinnedPages = [];
        $this->lightCachePinned = true;
    }

    /**
     * End the batch started by {@see pinLightCache()}. A command whose process outlives
     * its batch must call it, or later reads would describe the corpus as it was then.
     */
    public function releaseLightCache(): void
    {
        $this->pinLightCache();
        $this->lightCachePinned = false;
    }

    /**
     * Clear all internal slug caches.
     * Called automatically when EntityManager::clear() is invoked.
     */
    public function onClear(): void
    {
        $this->slugCache = [];
        $this->warmedHosts = [];
        $this->resolvedSlugs = [];
        $this->pinnedPages = [];

        if (! $this->lightCachePinned) {
            $this->hasVariantCache = [];
            $this->clearLightCache();
        }
    }

    private function clearLightCache(): void
    {
        $this->slugSets = [];
        $this->redirectMaps = [];
        $this->redirectFromMaps = [];
        $this->warmedLightHosts = [];
    }

    public function create(string $host): Page
    {
        $page = new Page();
        $page->host = $host;

        return $page;
    }

    /**
     * Can be used via a twig function.
     *
     * @param string|array<string>         $host
     * @param array<(string|int), string>  $orderBy
     * @param array<mixed>|Group|Condition $where
     * @param int|array<(string|int), int> $limit
     *
     * @return Page[]
     */
    public function getPublishedPages(
        string|array $host = '',
        array|Group|Condition $where = [],
        array $orderBy = [],
        int|array $limit = 0,
        bool $withRedirection = true
    ): mixed {
        $queryBuilder = $this->getPublishedPageQueryBuilder($host, $where, $orderBy);

        if (! $withRedirection) {
            $this->andNotRedirection($queryBuilder);
        }

        $this->limit($queryBuilder, $limit);

        $query = $queryBuilder->getQuery();

        return $query->getResult(); // @phpstan-ignore-line
    }

    /**
     * The published page of a host at this slug, redirections excluded.
     *
     * A static build asks for the same few pages (menu, footer) on every page it
     * renders and clears the EntityManager in between: while the corpus is pinned,
     * the slugs asked for repeatedly are reloaded together instead of one by one.
     * A scan holds the whole host in memory: it queries nothing.
     *
     * @param string|string[] $host
     */
    public function findPublishedPage(string $slug, string|array $host): ?Page
    {
        if (\is_string($host) && isset($this->warmedHosts[$host]) && [] === $this->missingStaticPages) {
            $page = PageCheatSheetCrudController::CHEATSHEET_SLUG === $slug ? null : $this->slugCache[$host][$slug] ?? null;

            return true === $page?->isPublished() && 0 !== stripos($page->mainContent, 'Location:') ? $page : null;
        }

        if (! $this->lightCachePinned || ! \is_string($host) || '' === $host || 1 !== preg_match('#^[a-z0-9_/.-]+$#D', $slug)) {
            return $this->getPublishedPages($host, ['slug', '=', $slug], limit: 1, withRedirection: false)[0] ?? null;
        }

        $requests = $this->pinnedPageRequests[$host][$slug] = ($this->pinnedPageRequests[$host][$slug] ?? 0) + 1;
        $loaded = $this->pinnedPages[$host] ?? [];
        if (\array_key_exists($slug, $loaded)) {
            return $loaded[$slug];
        }

        $wanted = [$slug => null];
        if ($requests > 1) {
            $recurring = array_filter($this->pinnedPageRequests[$host], static fn (int $count): bool => $count > 1);
            $wanted += array_fill_keys(array_map(strval(...), array_keys(array_diff_key($recurring, $loaded))), null);
        }

        foreach ($this->getPublishedPages($host, ['slug', 'IN', array_map(strval(...), array_keys($wanted))], withRedirection: false) as $page) {
            $wanted[$page->slug] = $page;
        }

        $this->pinnedPages[$host] = $loaded + $wanted;

        return $wanted[$slug];
    }

    /**
     * A cheap fingerprint of what {@see getPublishedPages()} would return for a host,
     * for callers that cache a whole-corpus derivative (the link graph) and need to
     * know whether it still describes the site.
     *
     * Count *and* last edit, because neither alone is enough: an edit moves the
     * timestamp without moving the count, while a deletion — or a page whose
     * scheduled publishedAt has since passed — moves the count without touching any
     * timestamp. Cheap enough to call on every read: two aggregates, no hydration.
     *
     * Compare states for equality, never for order. A timestamp is only a proxy for
     * "the corpus changed", and one that runs backwards (a restored page, a flat
     * sync writing its own updatedAt) still means exactly that.
     *
     * @return array{pages: int, lastEditAt: int|null} lastEditAt is null on an empty corpus
     */
    public function getPublishedCorpusState(string $host): array
    {
        if (isset($this->pinnedCorpusStates[$host])) {
            return $this->pinnedCorpusStates[$host];
        }

        // The scalar aggregate never reads the parent or image fetched by lists.
        $queryBuilder = $this->buildPublishedPageQuery('p')->resetDQLPart('join');
        $this->andHost($queryBuilder, $host);

        /** @var array{pages: int|string, lastEditAt: string|null} $state */
        $state = $queryBuilder
            ->select('COUNT(p.id) AS pages', 'MAX(p.updatedAt) AS lastEditAt')
            ->getQuery()
            ->getSingleResult();

        $corpusState = [
            'pages' => (int) $state['pages'],
            'lastEditAt' => null === $state['lastEditAt'] ? null : (int) new DateTime($state['lastEditAt'])->format('U'),
        ];

        if ($this->lightCachePinned) {
            $this->pinnedCorpusStates[$host] = $corpusState;
        }

        return $corpusState;
    }

    /**
     * Can be used via a twig function.
     *
     * @param string|array<string>         $host
     * @param array<(string|int), string>  $orderBy
     * @param array<mixed>|Group|Condition $where
     * @param int|array<(string|int), int> $limit
     */
    public function getPublishedPageQueryBuilder(string|array $host = '', array|Group|Condition $where = [], array $orderBy = [], int|array $limit = 0): QueryBuilder
    {
        return $this->applyListCriteria($this->buildPublishedPageQuery('p'), $host, $where, $orderBy, $limit);
    }

    /**
     * Same as getPublishedPageQueryBuilder() over the complementary set: the pages
     * not online right now. Backs the draft_list() twig function.
     *
     * @param string|array<string>         $host
     * @param array<(string|int), string>  $orderBy
     * @param array<mixed>|Group|Condition $where
     * @param int|array<(string|int), int> $limit
     */
    public function getUnpublishedPageQueryBuilder(string|array $host = '', array|Group|Condition $where = [], array $orderBy = [], int|array $limit = 0): QueryBuilder
    {
        return $this->applyListCriteria($this->buildUnpublishedPageQuery('p'), $host, $where, $orderBy, $limit);
    }

    /**
     * @param string|array<string>         $host
     * @param array<mixed>|Group|Condition $where
     * @param array<(string|int), string>  $orderBy
     * @param int|array<(string|int), int> $limit
     */
    private function applyListCriteria(QueryBuilder $queryBuilder, string|array $host, array|Group|Condition $where, array $orderBy, int|array $limit): QueryBuilder
    {
        $this->andHost($queryBuilder, $host);

        $criteria = \is_array($where) ? new ArrayCriteriaReader()->read($where) : $where;

        if (null !== $criteria) {
            new QueryCompiler(new PageFieldRegistry($this->getEntityManager(), $this->schemaRegistry))->apply($queryBuilder, $criteria);
        }

        $this->orderBy($queryBuilder, $orderBy);
        $this->limit($queryBuilder, $limit);

        return $queryBuilder;
    }

    /**
     * Joins and exclusions shared by the published and unpublished queries, so the
     * two stay strict complements of each other: only the publishedAt condition
     * differs between them.
     */
    private function buildPageQuery(string $alias = 'p'): QueryBuilder
    {
        return $this->createQueryBuilder($alias)
            ->leftJoin($alias.'.parentPage', 'parent')->addSelect('parent')
            ->leftJoin($alias.'.mainImage', 'mainImage')->addSelect('mainImage')
            ->andWhere($alias.'.slug <> :cheatsheet')
            ->setParameter('cheatsheet', PageCheatSheetCrudController::CHEATSHEET_SLUG);
    }

    /** @param list<int> $ids */
    public function setMissingStaticPages(array $ids): void
    {
        $this->missingStaticPages = array_fill_keys($ids, true);
    }

    /**
     * Relations loaded by Doctrine bypass buildPublishedPageQuery().
     *
     * @param Collection<int, Page> $pages
     *
     * @return Collection<int, Page>
     */
    public function exportedPages(Collection $pages): Collection
    {
        if ([] === $this->missingStaticPages) {
            return $pages;
        }

        return $pages->filter(function (Page $page): bool {
            $id = $page->id;

            return null === $id || ! isset($this->missingStaticPages[$id]);
        });
    }

    /**
     * {@see self::getIndexablePagesQuery()} for a relation Doctrine already loaded:
     * the pages an hreflang cluster may name.
     *
     * @param Collection<int, Page> $pages
     *
     * @return Collection<int, Page>
     */
    public function indexablePages(Collection $pages): Collection
    {
        return $this->exportedPages($pages)
            ->filter(static fn (Page $page): bool => $page->isIndexable() && ! $page->isVariant());
    }

    private function buildPublishedPageQuery(string $alias = 'p'): QueryBuilder
    {
        $query = $this->buildPageQuery($alias);
        if ([] !== $this->missingStaticPages) {
            $query->andWhere($alias.'.id NOT IN (:missingStaticPages)')
                ->setParameter('missingStaticPages', array_keys($this->missingStaticPages));
        }

        return $query
            ->andWhere($alias.'.publishedAt IS NOT NULL')
            ->andWhere($alias.'.publishedAt <=  :now')
            ->setParameter('now', new DateTime(), 'datetime');
    }

    /**
     * Pages not online right now: never scheduled (publishedAt IS NULL) or scheduled
     * for later. Strict complement of buildPublishedPageQuery().
     */
    private function buildUnpublishedPageQuery(string $alias = 'p'): QueryBuilder
    {
        $queryBuilder = $this->buildPageQuery($alias);

        return $queryBuilder
            ->andWhere($queryBuilder->expr()->orX(
                $queryBuilder->expr()->isNull($alias.'.publishedAt'),
                $queryBuilder->expr()->gt($alias.'.publishedAt', ':now'),
            ))
            ->setParameter('now', new DateTime(), 'datetime');
    }

    /** @return Page[] */
    public function findNewlyPublishedSince(DateTimeInterface $since): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.publishedAt IS NOT NULL')
            ->andWhere('p.publishedAt > :since')
            ->andWhere('p.publishedAt <= :now')
            ->setParameter('since', $since, 'datetime')
            ->setParameter('now', new DateTime(), 'datetime')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param string|string[] $host
     */
    public function getPage(string $slug, string|array $host): ?Page
    {
        $queryBuilder = $this->createQueryBuilder('p')
            ->andWhere('p.slug =  :slug')->setParameter('slug', $slug);

        $queryBuilder = $this->andHost($queryBuilder, $host);

        return $queryBuilder->getQuery()->getResult()[0] ?? null;  // @phpstan-ignore-line
    }

    /**
     * `slug => updatedAt` for the pages a flat export writes a `.md` for.
     *
     * Scalar rows on purpose: the caller is deciding whether it has to export at
     * all, and hydrating every Page — each with its mainContent — to answer that
     * is the cost it is trying to avoid.
     *
     * Redirections are excluded by content prefix, the way the admin index excludes
     * them. That is a wider net than PageRedirection::fromContent(), which also
     * validates the URL, so a page whose `Location:` is not a real redirection is
     * missing from this list; a caller comparing it against the mirror then reads
     * "stale" and exports. Erring that way costs an export, never a stale mirror.
     *
     * @return array<string, int>
     */
    public function findSlugUpdatedAtForExport(string $host): array
    {
        $queryBuilder = $this->createQueryBuilder('p')
            ->select('p.slug AS slug, p.updatedAt AS updatedAt')
            ->andWhere('p.mainContent NOT LIKE :redirectionPrefix')
            ->setParameter('redirectionPrefix', 'Location:%');
        $this->andHost($queryBuilder, $host);

        /** @var list<array{slug: string, updatedAt: DateTimeInterface|null}> $rows */
        $rows = $queryBuilder->getQuery()->getArrayResult();

        $toReturn = [];
        foreach ($rows as $row) {
            // No updatedAt means nothing can prove the file current, so report the
            // epoch and let the comparison fail.
            $toReturn[$row['slug']] = $row['updatedAt']?->getTimestamp() ?? 0;
        }

        return $toReturn;
    }

    /**
     * The newest updatedAt among the host's redirection pages, 0 when it has none.
     *
     * Same prefix test as {@see self::findSlugUpdatedAtForExport()} and the same
     * bias: a page whose `Location:` is not a real redirection raises this bar
     * rather than lowering it, so a caller errs toward exporting.
     */
    public function findLatestRedirectionUpdate(string $host): int
    {
        $queryBuilder = $this->createQueryBuilder('p')
            ->select('MAX(p.updatedAt)')
            ->andWhere('p.mainContent LIKE :redirectionPrefix')
            ->setParameter('redirectionPrefix', 'Location:%');
        $this->andHost($queryBuilder, $host);

        $latest = $queryBuilder->getQuery()->getSingleScalarResult();

        if (! \is_string($latest)) {
            return 0;
        }

        // A datetime this PHP cannot read must not come back as 0 — that is the
        // "no redirection here" answer, which would read as nothing to export.
        // Pushword runs on three databases; the unreadable one errs toward exporting.
        return strtotime($latest) ?: \PHP_INT_MAX;
    }

    /**
     * @param string|string[] $host
     *
     * @return Page[]
     */
    public function findByHost(string|array $host): array
    {
        $queryBuilder = $this->createQueryBuilder('p')
            ->leftJoin('p.parentPage', 'parent')->addSelect('parent')
            ->leftJoin('p.mainImage', 'mainImage')->addSelect('mainImage')
            ->orderBy('p.id', 'ASC');
        $this->andHost($queryBuilder, $host);

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * Parent ids that own at least one page on the host, including unpublished
     * children. Static generation uses this single scalar query instead of asking
     * each EXTRA_LAZY children collection for its own COUNT.
     *
     * @return int[]
     */
    public function findParentPageIdsWithChildren(string $host): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('p')
            ->select('DISTINCT IDENTITY(p.parentPage)')
            ->andWhere('p.host = :host')
            ->andWhere('p.parentPage IS NOT NULL')
            ->setParameter('host', $host)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * Published slugs without entity hydration. Static generation needs the full
     * witness list for worker distribution and deleted-file pruning, not a second
     * in-memory Page corpus.
     *
     * @return string[]
     */
    public function findPublishedSlugs(string $host): array
    {
        /** @var list<string> $slugs */
        $slugs = $this->buildPublishedPageQuery('p')
            ->select('p.slug')
            ->andWhere('p.host = :slugHost')
            ->setParameter('slugHost', $host)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return $slugs;
    }

    /**
     * What a batch needs to split its work before loading any page.
     *
     * @return array<int, string> page id => host, in id order
     */
    public function findPublishedHostsById(string $host = ''): array
    {
        $queryBuilder = $this->andHost($this->buildPublishedPageQuery('p')->resetDQLPart('join'), $host);

        /** @var list<array{id: int, host: string}> $pages */
        $pages = $queryBuilder->select('p.id AS id', 'p.host AS host')->orderBy('p.id', 'ASC')->getQuery()->getArrayResult();

        return array_column($pages, 'host', 'id');
    }

    /**
     * The static planner only needs publication metadata and redirect declarations.
     *
     * @return list<StaticPageMetadata>
     */
    public function findPublishedStaticMetadata(string $host): array
    {
        /** @var list<StaticPageMetadata> $pages */
        $pages = $this->buildPublishedPageQuery('p')
            ->resetDQLPart('join')
            ->select('p.id AS id', 'p.slug AS slug', 'p.updatedAt AS updatedAt', 'p.holdPublicationAt AS holdPublicationAt', 'p.redirectFrom AS redirectFrom')
            ->addSelect("CASE WHEN p.mainContent LIKE 'Location:%' THEN p.mainContent ELSE '' END AS redirectContent")
            ->andWhere('p.host = :host')
            ->setParameter('host', $host)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return $pages;
    }

    /**
     * Hydrate pages by id with parentPage and mainImage eager-joined, returned in
     * the order of the supplied ids (SQL IN does not preserve order; unknown ids are
     * dropped). Consumers that resolve page ids through a custom query — search
     * relevance, related pages, a hand-written id-IN — should rehydrate through this
     * instead of a bare id fetch, which re-introduces a per-row mainImage N+1 once the
     * result set is card- or list-rendered. Mirrors the joins buildPublishedPageQuery() does.
     *
     * @param list<int> $ids
     *
     * @return Page[]
     */
    public function findWithMainImageByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var Page[] $pages */
        $pages = $this->createQueryBuilder('p')
            ->leftJoin('p.parentPage', 'parent')->addSelect('parent')
            ->leftJoin('p.mainImage', 'mainImage')->addSelect('mainImage')
            ->andWhere('p.id IN (:ids)')->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $byId = [];
        foreach ($pages as $page) {
            if (null !== $page->id) {
                $byId[$page->id] = $page;
            }
        }

        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
    }

    /**
     * Initialize the `translations` collection of every given (managed) page in
     * a single query. Rendering touches the collection on every page (hreflang,
     * language switcher), which otherwise lazy-loads it one query per page —
     * measurable at static-build scale. Hydration attaches the joined rows to
     * the already-managed instances, so the collections stay initialized even
     * after a later EntityManager::clear().
     *
     * The page side is read as its id only (PARTIAL): a full select would send
     * every page row, mainContent included, once per translation. That is only
     * safe for a page Doctrine has already hydrated in its identity map, which
     * it keeps as is. Detached pages and uninitialized proxies are skipped,
     * because Doctrine would otherwise build or initialize them from the id alone.
     *
     * @param Page[] $pages
     */
    public function preloadTranslations(array $pages): void
    {
        $entityManager = $this->getEntityManager();
        $ids = [];
        foreach ($pages as $page) {
            if (null !== $page->id && $entityManager->contains($page) && ! $entityManager->isUninitializedObject($page)) {
                $ids[] = $page->id;
            }
        }

        if ([] === $ids) {
            return;
        }

        $this->createQueryBuilder('p')
            ->select('PARTIAL p.{id}', 't')
            ->leftJoin('p.translations', 't')
            ->andWhere('p.id IN (:ids)')->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param string|string[] $host
     *                              Return page for sitemap and main Feed (PageController)
     *                              $queryBuilder->getQuery()->getResult();
     */
    public function getIndexablePagesQuery(
        string|array $host,
        string $locale,
        ?int $limit = null
    ): QueryBuilder {
        $queryBuilder = $this->buildPublishedPageQuery('p');
        $queryBuilder = $this->andIndexable($queryBuilder);
        $queryBuilder = $this->andHost($queryBuilder, $host);
        $queryBuilder = $this->andLocale($queryBuilder, $locale);

        $this->andNotRedirection($queryBuilder);
        $this->andNotVariant($queryBuilder);

        if (null !== $limit) {
            $queryBuilder->setMaxResults($limit);
        }

        return $queryBuilder;
    }

    /**
     * Used in admin Media.
     * Finds pages that reference a given media file.
     *
     * Reads the usage table instead of scanning `mainContent` with a LIKE: the answer
     * is already stored, indexed, and does not mistake `myphoto.jpg` for `photo.jpg`.
     * A media whose usage was never built reads as used by nothing — `pw:media:usage:rebuild`.
     *
     * @return Page[]
     */
    public function getPagesUsingMedia(Media $media, ?string $host = null): array
    {
        $queryBuilder = $this->createQueryBuilder('p')
            ->where(\sprintf('EXISTS (SELECT u.id FROM %s u WHERE u.page = p AND u.media = :idMedia)', MediaUsage::class))
            ->setParameter('idMedia', $media->id)
            ->orderBy('p.slug', 'ASC');

        if (null !== $host) {
            $queryBuilder->andWhere('p.host = :host')->setParameter('host', $host);
        }

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * One batch of the raw material a media-usage scan reads, keyed off the last id
     * seen rather than an offset so a full rebuild stays linear.
     *
     * Scalar rows on purpose: hydrating Page entities for a whole-corpus scan is what
     * turns a rebuild into a memory problem.
     *
     * @return list<array{id: int, mainContent: string, customProperties: array<mixed>, mainImageId: int|null}>
     */
    public function findContentBatchAfter(int $afterId, int $limit): array
    {
        /** @var list<array{id: int, mainContent: string, customProperties: array<mixed>, mainImageId: int|string|null}> $rows */
        $rows = $this->contentRowsQueryBuilder($afterId)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return $this->toContentRows($rows);
    }

    /**
     * The pages that might name one of these files, in the same shape, each yielded
     * once however many of the names it holds.
     *
     * A `LIKE` per name, which is a superset on purpose — `_` is a wildcard and a
     * filename may hold one — because what a candidate really references is decided
     * by re-extracting it, not by this. Chunked over the names so a bulk upload costs
     * a scan per chunk rather than a scan per file, and read in keyset batches inside
     * a chunk so the caller never holds more than one batch of content: a chunk of
     * common filenames can match most of the corpus.
     *
     * @param list<string> $fileNames
     *
     * @return iterable<array{id: int, mainContent: string, customProperties: array<mixed>, mainImageId: int|null}>
     */
    public function findContentRowsReferencing(array $fileNames): iterable
    {
        $yielded = [];

        foreach (array_chunk($fileNames, self::REFERENCING_NAME_CHUNK) as $chunk) {
            $afterId = 0;

            while ([] !== ($rows = $this->findContentRowsReferencingBatch($chunk, $afterId))) {
                $afterId = array_last($rows)['id'];

                foreach ($rows as $row) {
                    if (isset($yielded[$row['id']])) {
                        continue;
                    }

                    $yielded[$row['id']] = true;

                    yield $row;
                }
            }
        }
    }

    /**
     * @param list<string> $fileNames
     *
     * @return list<array{id: int, mainContent: string, customProperties: array<mixed>, mainImageId: int|null}>
     */
    private function findContentRowsReferencingBatch(array $fileNames, int $afterId): array
    {
        $queryBuilder = $this->contentRowsQueryBuilder($afterId)
            ->setMaxResults(self::REFERENCING_PAGE_BATCH);

        $orX = $queryBuilder->expr()->orX();
        foreach ($fileNames as $i => $fileName) {
            // Bytes are enough: extraction then looks each name up case-sensitively.
            $orX->add('BINARY_TEXT(p.mainContent) LIKE :fileName'.$i);
            $orX->add('JSON_TEXT(p.customProperties) LIKE :fileName'.$i);
            $queryBuilder->setParameter('fileName'.$i, '%'.$fileName.'%');
        }

        /** @var list<array{id: int, mainContent: string, customProperties: array<mixed>, mainImageId: int|string|null}> $rows */
        $rows = $queryBuilder->andWhere($orX)->getQuery()->getArrayResult();

        return $this->toContentRows($rows);
    }

    /** The scalar columns a media-usage scan reads, walked by keyset so it stays linear. */
    private function contentRowsQueryBuilder(int $afterId): QueryBuilder
    {
        return $this->createQueryBuilder('p')
            ->select('p.id AS id, p.mainContent AS mainContent, p.customProperties AS customProperties, IDENTITY(p.mainImage) AS mainImageId')
            ->where('p.id > :afterId')
            ->setParameter('afterId', $afterId)
            ->orderBy('p.id', 'ASC');
    }

    /**
     * @param list<array{id: int, mainContent: string, customProperties: array<mixed>, mainImageId: int|string|null}> $rows
     *
     * @return list<array{id: int, mainContent: string, customProperties: array<mixed>, mainImageId: int|null}>
     */
    private function toContentRows(array $rows): array
    {
        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'mainContent' => $row['mainContent'],
            'customProperties' => $row['customProperties'],
            'mainImageId' => null === $row['mainImageId'] ? null : (int) $row['mainImageId'],
        ], $rows);
    }

    private function getRootAlias(QueryBuilder $queryBuilder): string
    {
        $aliases = $queryBuilder->getRootAliases();

        if (! isset($aliases[0])) {
            throw new RuntimeException('No alias was set before invoking getRootAlias().');
        }

        return $aliases[0];
    }

    /* ~~~~~~~~~~~~~~~ Query Builder Helper ~~~~~~~~~~~~~~~ */

    /**
     * @param array<(string|int), string> $orderBy containing key,direction
     */
    private function orderBy(QueryBuilder $queryBuilder, array $orderBy): QueryBuilder
    {
        if ([] === $orderBy) {
            return $queryBuilder;
        }

        // `weight DESC, publishedAt DESC` is written with a space after the
        // comma. Unsplit, the second key keeps it, and the direction parser
        // below reads that as an empty key ordered `publishedAt DESC` — which
        // Doctrine's lexer used to swallow as `p.publishedAt DESC` until the
        // direction was validated. Trim here rather than at every call site.
        $keys = array_map(trim(...), explode(',', $orderBy['key'] ?? $orderBy[0]));
        foreach ($keys as $i => $key) {
            $direction = strtoupper($this->extractDirection($key, $orderBy));
            if (! \in_array($direction, ['ASC', 'DESC'], true)) {
                throw new InvalidArgumentException(\sprintf('Invalid order direction `%s` for `%s`.', $direction, $key));
            }

            if (str_starts_with($key, JsonPropertyStrategy::PREFIX)) {
                $this->orderByProperty($queryBuilder, $i, $key, $direction, 0 === $i);

                continue;
            }

            $orderByFunc = 0 === $i ? 'orderBy' : 'addOrderBy';
            if (! method_exists($queryBuilder, $orderByFunc)) {
                throw new LogicException();
            }

            $queryBuilder->{$orderByFunc}($this->getRootAlias($queryBuilder).'.'.$key, $direction); // @phpstan-ignore-line
        }

        return $queryBuilder;
    }

    /**
     * `prop.<key>` ordering. DQL cannot ORDER BY a function call, so the
     * expression rides along as HIDDEN select aliases. Two of them: the
     * property is sparse by nature, and without the IS NULL flag every page
     * missing the key would sort first — NULLs go last on every platform
     * instead. A declared int/float/date orders through JSON_NUMBER (the
     * MySQL/MariaDB cast); anything else compares as text.
     */
    private function orderByProperty(QueryBuilder $queryBuilder, int $index, string $key, string $direction, bool $resetOrder): void
    {
        $property = substr($key, \strlen(JsonPropertyStrategy::PREFIX));
        if (1 !== preg_match(JsonPropertyStrategy::KEY_PATTERN, $property)) {
            throw new InvalidArgumentException(\sprintf('Invalid property name in `%s`.', $key));
        }

        $schema = $this->schemaRegistry->schema(null, $property);
        $function = true === $schema?->type->isComparable() ? 'JSON_NUMBER' : 'JSON_SCALAR';
        $expression = \sprintf("%s(%s.customProperties, '$.%s')", $function, $this->getRootAlias($queryBuilder), $property);

        $nullAlias = 'pw_prop_null_'.$index;
        $valueAlias = 'pw_prop_'.$index;
        $queryBuilder->addSelect(\sprintf('CASE WHEN %s IS NULL THEN 1 ELSE 0 END AS HIDDEN %s', $expression, $nullAlias));
        $queryBuilder->addSelect(\sprintf('%s AS HIDDEN %s', $expression, $valueAlias));

        $resetOrder
            ? $queryBuilder->orderBy($nullAlias, 'ASC')
            : $queryBuilder->addOrderBy($nullAlias, 'ASC');
        $queryBuilder->addOrderBy($valueAlias, $direction);
    }

    /**
     * @param array<(string|int), string> $orderBy
     */
    private function extractDirection(string &$key, array $orderBy): string
    {
        if (! str_contains($key, ' ')) {
            return $orderBy['direction'] ?? $orderBy[1] ?? 'DESC';
        }

        $keyDir = explode(' ', $key, 2);
        $key = $keyDir[0];

        return trim($keyDir[1]);
    }

    /**
     * QueryBuilder Helper.
     *
     * @param string|string[] $host
     */
    public function andHost(QueryBuilder $queryBuilder, string|array $host): QueryBuilder
    {
        if (\in_array($host, ['', []], true)) {
            return $queryBuilder;
        }

        if (\is_string($host)) {
            $host = [$host];
        }

        return $queryBuilder->andWhere($this->getRootAlias($queryBuilder).'.host IN (:host)')
            ->setParameter('host', $host);
    }

    public function andLocale(QueryBuilder $queryBuilder, string $locale): QueryBuilder
    {
        if ('' === $locale) {
            return $queryBuilder;
        }

        if ('0' === $locale) {
            return $queryBuilder;
        }

        $alias = $this->getRootAlias($queryBuilder);

        return $queryBuilder->andWhere($alias.'.locale LIKE :locale')
                ->setParameter('locale', $locale);
    }

    public function andIndexable(QueryBuilder $queryBuilder): QueryBuilder
    {
        $alias = $this->getRootAlias($queryBuilder);

        // The SQL twin of {@see Page::hasNoindex()} — same two needles, same reason:
        // `none` is the robots shorthand for `noindex, nofollow`. LOWER() rather than
        // a bare LIKE because SQLite and a *_ci MySQL collation match case-insensitively
        // on their own, which is the collation's doing and not a guarantee.
        $metaRobots = 'LOWER('.$alias.'.metaRobots)';

        return $queryBuilder
            ->andWhere($alias.'.metaRobots IS NULL OR ('.$metaRobots.' NOT LIKE :noindexNeedle AND '.$metaRobots.' NOT LIKE :noneNeedle)')
            ->setParameter('noindexNeedle', '%noindex%')
            ->setParameter('noneNeedle', '%none%')
            // …and {@see Page::isErrorPage()}: `404`, or `404` under the page's own locale prefix.
            ->andWhere($alias.'.slug <> :errorPageSlug AND '.$alias.'.slug <> LOWER(CONCAT('.$alias.'.locale, :errorPageSuffix))')
            ->setParameter('errorPageSlug', '404')
            ->setParameter('errorPageSuffix', '/404');
    }

    public function andNotRedirection(QueryBuilder $queryBuilder): QueryBuilder
    {
        $alias = $this->getRootAlias($queryBuilder);

        return $queryBuilder->andWhere($alias.'.mainContent NOT LIKE :noi')
            ->setParameter('noi', 'Location:%');
    }

    /**
     * Exclude slugs already linked on the page being rendered (see LinkCollectorService).
     * Filtering here rather than on the hydrated result keeps the limit meaningful: the
     * query returns `max` pages that survived the exclusion, instead of `max` pages minus
     * the excluded ones.
     *
     * @param string[] $slugs
     */
    public function andNotSlug(QueryBuilder $queryBuilder, array $slugs): QueryBuilder
    {
        if ([] === $slugs) {
            return $queryBuilder;
        }

        return $queryBuilder->andWhere($this->getRootAlias($queryBuilder).'.slug NOT IN (:excludedSlugs)')
            ->setParameter('excludedSlugs', $slugs);
    }

    /**
     * Exclude variant pages (they consolidate onto their master: kept out of
     * sitemap, feed and search index).
     */
    public function andNotVariant(QueryBuilder $queryBuilder): QueryBuilder
    {
        $alias = $this->getRootAlias($queryBuilder);

        return $queryBuilder->andWhere($alias.'.variantOf IS NULL');
    }

    /**
     * Whether the host has at least one variant page. Memoized per host (reset on
     * EM clear, unless the corpus is pinned) so the variant link filter can skip work
     * entirely on sites without variants — the common case.
     */
    public function hasVariant(string $host): bool
    {
        return $this->hasVariantCache[$host] ??= null !== $this->createQueryBuilder('p')
            ->select('p.id')
            ->where('p.variantOf IS NOT NULL')
            ->andWhere('p.host = :host')
            ->setParameter('host', $host)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Query Builder helper.
     *
     * @param int|array<(string|int), int> $limit containing start,max or just max
     */
    protected function limit(QueryBuilder $queryBuilder, array|int $limit): QueryBuilder
    {
        if (\in_array($limit, [0, []], true)) {
            return $queryBuilder;
        }

        if (\is_array($limit)) {
            return $queryBuilder->setFirstResult($limit['start'] ?? $limit[0])->setMaxResults($limit['max'] ?? $limit[1]);
        }

        return $queryBuilder->setMaxResults($limit);
    }

    /**
     * @param string|string[]|null $host
     *
     * @return string[]
     */
    public function getAllTags(array|string|null $host = null): array
    {
        $queryBuilder = $this->createQueryBuilder('p')
            ->select('p.tags')
            ->setMaxResults(30000);

        if (null !== $host) {
            $this->andHost($queryBuilder, $host);
        }

        /** @var array{tags: string[]}[] */
        $tags = $queryBuilder->getQuery()->getResult();

        return $this->flattenTags($tags);
    }

    /**
     * @param string|string[]|null $host
     *
     * @return string[]
     */
    public function getPageUriList(array|string|null $host = null): array
    {
        $queryBuilder = $this->createQueryBuilder('p')
            ->select('p.slug')
            ->setMaxResults(30000); // some kind of arbitrary parapet

        if (null !== $host) {
            $this->andHost($queryBuilder, $host);
        }

        /** @var array{slug: string}[] */
        $results = $queryBuilder->getQuery()->getResult();

        return array_map(
            static fn (array $r): string => '/'.('homepage' === $r['slug'] ? '' : $r['slug']),
            $results,
        );
    }
}
