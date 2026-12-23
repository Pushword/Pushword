<?php

declare(strict_types=1);

namespace Pushword\Core\Repository;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Common\Collections\Selectable;
use Doctrine\ORM\Events;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\Query\Expr\Orx;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectRepository;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\MediaUsage;
use Pushword\Core\Utils\SearchNormalizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @extends ServiceEntityRepository<Media>
 *
 * @implements Selectable<int, Media>
 * @implements ObjectRepository<Media>
 *
 * @phpstan-type FileNameIndex array{current: array<string, int>, history: array<int, list<string>>}
 *
 * @method Media[] findAll()
 */
#[AsDoctrineListener(event: Events::onClear)]
class MediaRepository extends ServiceEntityRepository implements ObjectRepository, Selectable, ResetInterface
{
    use TagsRepositoryTrait;

    public const string VERSION_CACHE_KEY = 'pw.media.version';

    public const string INDEX_CACHE_KEY_PREFIX = 'pw.media.filename_index.2.v';

    private const int INDEX_CACHE_TTL = 86400;

    private const int SEARCH_CACHE_TTL = 3600;

    #[Required]
    public PageRepository $pageRepository;

    /**
     * Store every current name once and only allocate history lists for renamed
     * media. The cache key includes the layout version as well as the write counter.
     *
     * @var FileNameIndex|null
     */
    private ?array $fileNameIndexLight = null;

    /** Version the in-memory index was built for, to tell a stale memo from a reusable one. */
    private ?int $indexVersion = null;

    /**
     * Flattened `filename => id`, historical names included — what resolves a
     * reference found in a page's content. Derived from the index above and dropped
     * with it.
     *
     * @var array<string, int>|null
     */
    private ?array $fileNameToId = null;

    /** @var array<string, int>|null First matching owner of each former filename. */
    private ?array $historicalFileNameToId = null;

    private bool $warmedLight = false;

    /** @var array<array-key, Media[]> */
    private array $searchResults = [];

    /**
     * The admin media index asks for the tag list three times in one request
     * (the filter's emptiness guard, the filter's choices, then getAllTags()
     * for the template) and for the page tags twice. Each one is a full scan of
     * the media table, so they are answered once per request and dropped at
     * every reset boundary.
     *
     * @var string[]|null
     */
    private ?array $mediaTags = null;

    /** @var string[]|null */
    private ?array $mediaPageTags = null;

    public function __construct(
        ManagerRegistry $registry,
        #[Autowire(service: 'cache.pushword_media')]
        private readonly ?CacheItemPoolInterface $cache = null,
        #[Autowire(param: 'kernel.debug')]
        private readonly bool $debug = false,
    ) {
        parent::__construct($registry, Media::class);
    }

    /**
     * Populate the lightweight filename→id index with a single scalar DQL query.
     * No Media entity hydration. Kept for the lifetime of the repo instance and
     * revalidated against a per-table version counter, so an EntityManager
     * clear() costs a version read instead of a rebuild. Also persisted across
     * requests via cache.pushword_media under that same counter (unless kernel.debug is
     * true or no cache pool is available, in which case the index lives for the
     * repo instance only).
     */
    public function warmupFileNameIndexLight(): void
    {
        // Even a warm repository must observe writes made by another process.
        $version = $this->readVersion();

        // Scalar rows only, so EntityManager::clear() cannot make them stale.
        // Reuse what this instance already built unless a write — here or in
        // another process — bumped the version, instead of querying all media
        // again on every clear (twice a page during pw:static).
        if (null !== $this->fileNameIndexLight && $this->indexVersion === $version) {
            $this->warmedLight = true;

            return;
        }

        $cache = $this->debug ? null : $this->cache;

        if (! $cache instanceof CacheItemPoolInterface) {
            $this->rememberIndex($this->buildFileNameIndex(), $version);

            return;
        }

        $indexItem = $cache->getItem(self::INDEX_CACHE_KEY_PREFIX.$version);
        if ($indexItem->isHit()) {
            /** @var FileNameIndex $index */
            $index = $indexItem->get();
            $this->rememberIndex($index, $version);

            return;
        }

        $index = $this->buildFileNameIndex();
        $this->rememberIndex($index, $version);

        // Never persist an empty index: a warmup against a media table that
        // is empty only transiently (mid-fixtures, mid-import — e.g. the
        // static generator rendering synchronously from a postPersist while
        // media rows are not flushed yet) would poison every later consumer
        // at this version with a hit that misses all media.
        if ([] === $index['current']) {
            return;
        }

        $indexItem->set($index);
        $indexItem->expiresAfter(self::INDEX_CACHE_TTL);

        $cache->save($indexItem);
    }

    /**
     * @param FileNameIndex $index
     */
    private function rememberIndex(array $index, int $version): void
    {
        $this->fileNameIndexLight = $index;
        $this->indexVersion = $version;
        $this->warmedLight = true;
        $this->fileNameToId = null;
        $this->historicalFileNameToId = null;
    }

    /**
     * Every name a media answers to — current and historical — mapped to its id.
     * A page still referencing a renamed file renders it, so it still uses it.
     *
     * Current names are written last: two media can share a historical name, and
     * the one that carries it today is the one a reference means.
     *
     * @return array<string, int>
     */
    public function getFileNameToIdMap(): array
    {
        $this->warmupFileNameIndexLight();

        if (null !== $this->fileNameToId) {
            return $this->fileNameToId;
        }

        $current = $this->fileNameIndexLight['current'] ?? [];
        $history = $this->fileNameIndexLight['history'] ?? [];
        if ([] === $history) {
            return $this->fileNameToId = $current;
        }

        $map = [];
        // Current filename order determines the winner even after a duplicate row.
        foreach ($current as $id) {
            foreach ($history[$id] ?? [] as $name) {
                $map[$name] = $id;
            }
        }

        return $this->fileNameToId = array_replace($map, $current);
    }

    /**
     * @return FileNameIndex
     */
    private function buildFileNameIndex(): array
    {
        /** @var iterable<array{id: int|string, fileName: string, fileNameHistory: mixed}> $rows */
        $rows = $this->createQueryBuilder('m')
            ->select('m.id AS id, m.fileName AS fileName, m.fileNameHistory AS fileNameHistory')
            ->getQuery()
            ->toIterable([], Query::HYDRATE_ARRAY);

        $current = [];
        $history = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $name = $row['fileName'];
            if (isset($current[$name])) {
                // A later row with the same filename replaces the entire previous entry.
                unset($history[$current[$name]]);
            }

            $current[$name] = $id;
            $names = $row['fileNameHistory'];
            if (\is_array($names) && [] !== $names) {
                $history[$id] = array_values(array_filter($names, \is_string(...)));
            }
        }

        return ['current' => $current, 'history' => $history];
    }

    private function readVersion(): int
    {
        if (! $this->cache instanceof CacheItemPoolInterface) {
            return 0;
        }

        $item = $this->cache->getItem(self::VERSION_CACHE_KEY);
        if (! $item->isHit()) {
            return 0;
        }

        $value = $item->get();

        return \is_int($value) ? $value : 0;
    }

    /**
     * Increment the per-table version counter. The next lookup on any
     * repository instance rebuilds the index. Safe to call from lifecycle
     * listeners on every Media write. Non-atomic across parallel requests —
     * worst case is a duplicate rebuild.
     */
    public function bumpVersion(): void
    {
        if ($this->cache instanceof CacheItemPoolInterface) {
            $item = $this->cache->getItem(self::VERSION_CACHE_KEY);
            $value = $item->isHit() ? $item->get() : null;
            $item->set((\is_int($value) ? $value : 0) + 1);
            $this->cache->save($item);
        }

        $this->resetFileNameIndexLight();
    }

    public function resetFileNameIndexLight(): void
    {
        $this->reset();
        $this->fileNameIndexLight = null;
        $this->indexVersion = null;
        $this->warmedLight = false;
        $this->fileNameToId = null;
        $this->historicalFileNameToId = null;
    }

    public function isWarmedLight(): bool
    {
        return $this->warmedLight;
    }

    /**
     * Called automatically by the Doctrine onClear event. The index holds
     * scalars, which a clear() cannot detach, so it is kept — dropping it would
     * requery every media on the next lookup, and CLI batch paths clear often
     * (every other page in pw:static). Only the version is re-checked, so a
     * long-lived worker still picks up writes made by another process.
     */
    public function onClear(): void
    {
        $this->reset();
        $this->warmedLight = false;
    }

    /**
     * Worker-mode safety (kernel.reset): the memos below are request-scoped, so
     * a tag added in one request must not be missing from the next one's filter.
     * Also reached through bumpVersion() on every media write.
     */
    public function reset(): void
    {
        $this->searchResults = [];
        $this->mediaTags = null;
        $this->mediaPageTags = null;
    }

    public function loadMedias(): void
    {
        $this->warmupFileNameIndexLight();
    }

    public function resetMediasByFileNameCache(): void
    {
        $this->resetFileNameIndexLight();
    }

    /**
     * Load the media these file names designate in one query, so the lookups that
     * follow answer from the identity map. Unknown names are ignored.
     *
     * @param string[] $fileNames
     */
    public function warmupByFileNames(array $fileNames): void
    {
        if ([] === $fileNames) {
            return;
        }

        $idsByName = $this->getFileNameToIdMap();
        $unitOfWork = $this->getEntityManager()->getUnitOfWork();
        $ids = [];
        foreach ($fileNames as $fileName) {
            $id = $idsByName[$fileName] ?? null;
            if (null !== $id && false === $unitOfWork->tryGetById($id, $this->getClassMetadata()->rootEntityName)) {
                $ids[$id] = $id;
            }
        }

        // One name costs the same query either way.
        if (\count($ids) > 1) {
            $this->findBy(['id' => array_values($ids)]);
        }
    }

    public function findOneByFileName(string $fileName): ?Media
    {
        $this->warmupFileNameIndexLight();

        $id = $this->fileNameIndexLight['current'][$fileName] ?? null;

        return null === $id ? null : $this->resolveIndexedId($id, $fileName);
    }

    /**
     * Find media by filename, falling back to filename history if not found.
     */
    public function findOneByFileNameOrHistory(string $fileName): ?Media
    {
        $this->warmupFileNameIndexLight();

        $id = $this->fileNameIndexLight['current'][$fileName] ?? null;
        if (null !== $id) {
            return $this->resolveIndexedId($id, $fileName);
        }

        if (null === $this->historicalFileNameToId) {
            $this->historicalFileNameToId = [];
            foreach ($this->fileNameIndexLight['current'] ?? [] as $owner) {
                foreach ($this->fileNameIndexLight['history'][$owner] ?? [] as $oldName) {
                    $this->historicalFileNameToId[$oldName] ??= $owner;
                }
            }
        }

        $id = $this->historicalFileNameToId[$fileName] ?? null;

        return null === $id ? null : $this->find($id);
    }

    /**
     * Resolve an id taken from the filename index. A persisted index (cache.pushword_media,
     * reused across requests in worker mode) can point at an id that no longer
     * exists if media changed out of band without bumping the version counter —
     * a bulk import bypassing the lifecycle listener, a DB restore. Rather than
     * return null (which surfaces as a hard "can't handle the value" failure when
     * rendering), rebuild the index once from the DB and retry by filename so a
     * long-lived worker self-heals.
     */
    private function resolveIndexedId(int $id, string $fileName): ?Media
    {
        $media = $this->find($id);
        if (null !== $media) {
            return $media;
        }

        $this->rememberIndex($this->buildFileNameIndex(), $this->readVersion());
        $id = $this->fileNameIndexLight['current'][$fileName] ?? null;

        return null !== $id ? $this->find($id) : null;
    }

    /**
     * Check if a filename is already used by another media (current or historical).
     * Returns the media that uses this filename, or null if available.
     *
     * @param int|null $excludeId ID of media to exclude from check (for updates)
     */
    public function isFileNameUsed(string $fileName, ?int $excludeId = null): ?Media
    {
        $qb = $this->createQueryBuilder('m')
            ->where('m.fileName = :currentName OR JSON_TEXT(m.fileNameHistory) LIKE :historyName')
            ->setParameter('currentName', $fileName)
            ->setParameter('historyName', '%"'.$fileName.'"%');

        if (null !== $excludeId) {
            $qb->andWhere('m.id != :excludeId')
                ->setParameter('excludeId', $excludeId);
        }

        /** @var Media|null */
        return $qb->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }

    /**
     * The media a console argument names: one file name, or several joined by commas.
     *
     * @return Media[]
     */
    public function findByFileNameList(string $fileNames): array
    {
        return $this->findBy(['fileName' => array_map(trim(...), explode(',', $fileNames))]);
    }

    /**
     * Another media whose current name is $fileName — the one the file at that path
     * belongs to. Unlike isFileNameUsed(), a former name does not count: it owns no file.
     */
    public function findOtherMediaNamed(string $fileName, ?int $excludeId): ?Media
    {
        $qb = $this->createQueryBuilder('m')
            ->where('m.fileName = :fileName')
            ->setParameter('fileName', $fileName);

        if (null !== $excludeId) {
            $qb->andWhere('m.id != :excludeId')
                ->setParameter('excludeId', $excludeId);
        }

        /** @var Media|null */
        return $qb->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }

    /**
     * Names several media hold at once. Nothing creates them anymore, but rows left by an
     * older version share one file, which belongs to at most one of them.
     *
     * @return list<string>
     */
    public function findSharedFileNames(): array
    {
        /** @var list<string> */
        return $this->createQueryBuilder('m')
            ->select('m.fileName')
            ->groupBy('m.fileName')
            ->having('COUNT(m.id) > 1')
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * @return array{mimeType: string[], ratioLabel: string[], dimensions: string[]}
     */
    public function getMimeTypesAndRatio(): array
    {
        $mimeTypesResults = $this->createQueryBuilder('m')
            ->select('DISTINCT m.mimeType AS mimeType')
            ->orderBy('m.mimeType', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $ratioLabelsResults = $this->createQueryBuilder('m')
            ->select('DISTINCT m.imageData.ratioLabel AS ratioLabel')
            ->orderBy('m.imageData.ratioLabel', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $dimensionsResults = $this->createQueryBuilder('m')
            ->select('DISTINCT m.imageData.width AS width, m.imageData.height AS height')
            ->where('m.imageData.width IS NOT NULL')
            ->andWhere('m.imageData.height IS NOT NULL')
            ->orderBy('m.imageData.width', 'ASC')
            ->addOrderBy('m.imageData.height', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $normalizedMimeTypes = array_map(
            static fn (mixed $mimeType): ?string => 'image/jpg' === $mimeType ? 'image/jpeg'
            : (is_string($mimeType) ? $mimeType : null),
            array_column($mimeTypesResults, 'mimeType'),
        );

        $mimeTypes = array_values(
            array_unique(
                array_filter($normalizedMimeTypes, static fn (mixed $mimeType): bool => null !== $mimeType),
            ),
        );

        $ratioLabels = array_values(
            array_unique(
                array_filter(
                    array_column($ratioLabelsResults, 'ratioLabel'),
                    static fn (mixed $ratioLabel): bool => is_string($ratioLabel) && '' !== $ratioLabel,
                ),
            ),
        );

        $dimensions = array_values(
            array_filter(
                array_unique(
                    array_map(
                        static function (mixed $dimensionRow): ?string {
                            if (! \is_array($dimensionRow)) {
                                return null;
                            }

                            $width = $dimensionRow['width'] ?? null;
                            $height = $dimensionRow['height'] ?? null;

                            if (! \is_int($width) && (! is_string($width) || ! ctype_digit($width))) {
                                return null;
                            }

                            if (! \is_int($height) && (! is_string($height) || ! ctype_digit($height))) {
                                return null;
                            }

                            return sprintf('%d×%d', (int) $width, (int) $height);
                        },
                        $dimensionsResults,
                    ),
                ),
                \is_string(...),
            ),
        );

        return [
            'mimeType' => $mimeTypes,
            'ratioLabel' => $ratioLabels,
            'dimensions' => $dimensions,
        ];
    }

    public function findDuplicate(Media $media): ?Media
    {
        $duplicates = $this->findBy(['hash' => $media->getHash()]);

        foreach ($duplicates as $duplicate) {
            if ($media->id !== $duplicate->id) {
                return $duplicate;
            }
        }

        return null;
    }

    /** @return Media[][] each inner array is a group of duplicate medias (same hash), sorted by id */
    public function findDuplicateGroups(): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $duplicateHashes = $conn->executeQuery(
            'SELECT hash FROM media WHERE hash IS NOT NULL AND LENGTH(hash) > 0 GROUP BY hash HAVING COUNT(*) > 1',
        )->fetchFirstColumn();

        if ([] === $duplicateHashes) {
            return [];
        }

        $groups = [];
        foreach ($duplicateHashes as $hash) {
            // Normalize resource streams to strings (PDO may return BLOBs as resources)
            if (\is_resource($hash)) {
                $hash = stream_get_contents($hash);
            }

            if (! \is_string($hash)) {
                continue;
            }

            if ('' === $hash) {
                continue;
            }

            /** @var Media[] $medias */
            $medias = $this->findBy(['hash' => $hash], ['id' => 'ASC']);
            if (\count($medias) > 1) {
                $groups[] = $medias;
            }
        }

        return $groups;
    }

    /** @return list<int> */
    public function getAllIds(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('m')
            ->select('m.id AS id')
            ->orderBy('m.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * @return string[]
     */
    public function getMediaTags(): array
    {
        if (null !== $this->mediaTags) {
            return $this->mediaTags;
        }

        $queryBuilder = $this->createQueryBuilder('m')
            ->select('m.tags')
            ->setMaxResults(30000);

        /** @var array{tags: string[]}[] */
        $mediaTags = $queryBuilder->getQuery()->getResult();

        return $this->mediaTags = $this->flattenTags($mediaTags);
    }

    /**
     * The tags media inherit from the pages using them — kept apart from
     * {@see self::getMediaTags()} so the two never mix in a filter's choices.
     *
     * @return string[]
     */
    public function getMediaPageTags(): array
    {
        if (null !== $this->mediaPageTags) {
            return $this->mediaPageTags;
        }

        $queryBuilder = $this->createQueryBuilder('m')
            ->select('m.pageTags AS tags')
            ->setMaxResults(30000);

        /** @var array{tags: string[]}[] */
        $pageTags = $queryBuilder->getQuery()->getResult();

        return $this->mediaPageTags = $this->flattenTags($pageTags);
    }

    /**
     * @return string[]
     */
    public function getAllTags(): array
    {
        return array_values(array_unique([...$this->pageRepository->getAllTags(), ...$this->getMediaTags()]));
    }

    public function getExprToFilterMedia(string $alias, string $filterValue): Orx
    {
        $exp = new Expr();
        $normalizedFilterValue = SearchNormalizer::normalize($filterValue);
        if ('' === $normalizedFilterValue) {
            $normalizedFilterValue = $filterValue;
        }

        $likeFilterValue = $exp->literal('%'.$filterValue.'%');
        $likeNormalizedFilterValue = $exp->literal('%'.$normalizedFilterValue.'%');

        return $exp->orX(
            $exp->like($alias.'.fileName', $likeFilterValue),
            $exp->like('JSON_TEXT('.$alias.'.fileNameHistory)', $likeFilterValue),
            $exp->like($alias.'.alt', $likeFilterValue),
            $exp->like($alias.'.altSearch', $likeNormalizedFilterValue),
            $exp->like($alias.'.alts', $likeFilterValue),
            $exp->like('JSON_TEXT('.$alias.'.tags)', $likeFilterValue),
        );
    }

    public function findOneBySearch(string $search): ?Media
    {
        return $this->findSearchMatches($search, first: true)[0] ?? null;
    }

    /**
     * @return Media[]
     */
    public function findBySearch(string $search): array
    {
        if (isset($this->searchResults[$search])) {
            return $this->searchResults[$search];
        }

        return $this->searchResults[$search] = $this->findSearchMatches($search);
    }

    /**
     * Cache only IDs: entities must be hydrated by the current EntityManager.
     * SQL keeps ownership of LIKE semantics and the single-result ranking.
     *
     * @return list<Media>
     */
    private function findSearchMatches(string $search, bool $first = false, bool $refresh = false): array
    {
        $cache = $this->debug ? null : $this->cache;
        $item = $cache?->getItem('pw.media.search.v'.$this->readVersion().'.'.($first ? 'one.' : 'all.').hash('sha256', $search));
        if (! $refresh && $item instanceof CacheItemInterface && $item->isHit()) {
            /** @var list<int> $ids */
            $ids = $item->get();
            $results = $this->hydrateSearchIds($ids);

            // A restore or bulk import may bypass the ORM's version invalidation.
            if (\count($results) !== \count($ids)) {
                return $this->findSearchMatches($search, $first, refresh: true);
            }

            return $results;
        }

        $query = $this->createQueryBuilder('m')
            ->where($this->getExprToFilterMedia('m', $search));

        if ($first) {
            $normalizedSearch = SearchNormalizer::normalize($search);
            $query
                ->setParameter('search', '%'.$search.'%')
                ->setParameter('normalizedSearch', '%'.('' === $normalizedSearch ? $search : $normalizedSearch).'%')
                ->addOrderBy(
                    'CASE'
                    .' WHEN m.fileName LIKE :search THEN 1'
                    .' WHEN JSON_TEXT(m.fileNameHistory) LIKE :search THEN 2'
                    .' WHEN m.alt LIKE :search THEN 3'
                    .' WHEN m.altSearch LIKE :normalizedSearch THEN 4'
                    .' WHEN m.alts LIKE :search THEN 5'
                    .' WHEN JSON_TEXT(m.tags) LIKE :search THEN 6'
                    .' ELSE 7 END',
                )
                ->setMaxResults(1);
        }

        /** @var list<Media> $results */
        $results = $query->getQuery()->getResult();
        if ($item instanceof CacheItemInterface) {
            $item->set(array_map(static fn (Media $media): int => (int) $media->id, $results))->expiresAfter(self::SEARCH_CACHE_TTL);
            $cache->save($item);
        }

        return $results;
    }

    /**
     * @param list<int> $ids
     *
     * @return list<Media>
     */
    private function hydrateSearchIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        if (1 === \count($ids)) {
            $media = $this->find($ids[0]);

            return null === $media ? [] : [$media];
        }

        /** @var array<int, Media> $byId */
        $byId = $this->createQueryBuilder('m', 'm.id')
            ->where('m.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $results = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $results[] = $byId[$id];
            }
        }

        return $results;
    }

    /**
     * DQL fragment for "no page references this media" — a `NOT EXISTS` rather than
     * a `LEFT JOIN … IS NULL` so it cannot multiply rows or disturb the paginator
     * counting them in the admin.
     *
     * Never "unused": a media a Twig template holds has no usage row either.
     */
    public function getNotReferencedByAPageDql(string $alias): string
    {
        return \sprintf(
            'NOT EXISTS (SELECT u.id FROM %s u WHERE u.media = %s)',
            MediaUsage::class,
            $alias,
        );
    }

    /** @return Media[] */
    public function findNotReferencedByAPage(): array
    {
        return $this->createQueryBuilder('m')
            ->where($this->getNotReferencedByAPageDql('m'))
            ->orderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** For callers that only report the number — hydrating every orphan to count it is the thing this feature exists to stop doing. */
    public function countNotReferencedByAPage(): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->where($this->getNotReferencedByAPageDql('m'))
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The derived tags currently stored for these media, to tell an update that is
     * needed from one that would rewrite the same value.
     *
     * @param list<int> $mediaIds
     *
     * @return array<int, list<string>>
     */
    public function findPageTags(array $mediaIds): array
    {
        if ([] === $mediaIds) {
            return [];
        }

        /** @var list<array{id: int, pageTags: string[]}> $rows */
        $rows = $this->createQueryBuilder('m')
            ->select('m.id AS id, m.pageTags AS pageTags')
            ->where('m.id IN (:ids)')
            ->setParameter('ids', $mediaIds)
            ->getQuery()
            ->getArrayResult();

        $toReturn = [];
        foreach ($rows as $row) {
            $toReturn[$row['id']] = array_values($row['pageTags']);
        }

        return $toReturn;
    }

    /**
     * Write the derived tags straight to the column, bypassing the ORM on purpose:
     * this is a projection of `media_usage`, and routing it through a Media entity
     * would fire the rename, hash, cache-invalidation and license listeners for a
     * value no human touched — and bump the render epoch on every page save.
     *
     * @param list<string> $pageTags
     */
    public function updatePageTags(int $mediaId, array $pageTags): void
    {
        $this->getEntityManager()->getConnection()->update(
            'media',
            ['page_tags' => json_encode($pageTags, \JSON_THROW_ON_ERROR)],
            ['id' => $mediaId],
        );
    }
}
