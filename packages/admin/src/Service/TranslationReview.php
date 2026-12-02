<?php

declare(strict_types=1);

namespace Pushword\Admin\Service;

use Doctrine\ORM\EntityManagerInterface;
use Pushword\Admin\Controller\PageCheatSheetCrudController;
use Pushword\Admin\Entity\PageTranslationReview;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Site\SiteConfig;
use Pushword\Core\Site\SiteRegistry;

/**
 * @phpstan-type SiteLocale array{host: string, locale: string}
 * @phpstan-type Translation array{page: Page, status: 'unreviewed'|'changed'|'current'}
 * @phpstan-type ReviewRow array{source: Page, fingerprint: string, translations: array<string, list<Translation>>}
 */
final readonly class TranslationReview
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private PageRepository $pages,
        private SiteRegistry $sites,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @return array<string, SiteLocale> */
    public function options(): array
    {
        $options = [];
        foreach ($this->sites->getAll() as $host => $site) {
            foreach (array_unique([$site->locale, ...$site->getLocales()]) as $locale) {
                $options[$this->key($host, $locale)] = ['host' => $host, 'locale' => $locale];
            }
        }

        return $options;
    }

    /**
     * @param SiteLocale                $source
     * @param array<string, SiteLocale> $targets
     *
     * @return array{rows: list<ReviewRow>, hasNext: bool}
     */
    public function list(array $source, array $targets, string $search, int $offset): array
    {
        $site = $this->sites->get($source['host']);
        $locales = [$source['locale']];
        if ($source['locale'] === $site->locale) {
            $locales[] = '';
        }

        $query = $this->pages->createQueryBuilder('p')
            ->andWhere('p.host IN (:hosts) AND p.locale IN (:locales)')
            ->setParameter('hosts', (array) $site->getHostForDoctrineSearch())
            ->setParameter('locales', $locales)
            ->andWhere('p.slug <> :cheatsheet')
            ->setParameter('cheatsheet', PageCheatSheetCrudController::CHEATSHEET_SLUG)
            ->orderBy('p.updatedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults(self::PAGE_SIZE + 1);
        $this->pages->andNotRedirection($query);
        if ('' !== $search) {
            $query->andWhere('LOWER(p.h1) LIKE :search OR LOWER(p.slug) LIKE :search')
                ->setParameter('search', '%'.mb_strtolower($search).'%');
        }

        /** @var list<Page> $sources */
        $sources = $query->getQuery()->getResult();
        $hasNext = \count($sources) > self::PAGE_SIZE;
        $sources = \array_slice($sources, 0, self::PAGE_SIZE);
        if ([] === $sources) {
            return ['rows' => [], 'hasNext' => false];
        }

        $this->pages->preloadTranslations($sources);
        $reviews = $this->entityManager->getRepository(PageTranslationReview::class)->findBy(['source' => $sources]);
        $fingerprints = [];
        foreach ($reviews as $review) {
            $fingerprints[spl_object_id($review->source)][spl_object_id($review->translation)] = $review->sourceFingerprint;
        }

        $rows = [];
        foreach ($sources as $page) {
            $fingerprint = self::fingerprint($page);
            $matches = [];
            foreach ($page->translations as $translation) {
                $site = '' === $translation->host ? $this->sites->getDefault() : $this->sites->findByHost($translation->host);
                if (! $site instanceof SiteConfig) {
                    continue;
                }

                $key = $this->key($site->getMainHost(), $translation->locale ?: $site->locale);
                if (! isset($targets[$key]) || $translation->hasRedirection()) {
                    continue;
                }

                $reviewed = $fingerprints[spl_object_id($page)][spl_object_id($translation)] ?? null;
                $matches[$key][] = ['page' => $translation, 'status' => match ($reviewed) {
                    null => 'unreviewed',
                    $fingerprint => 'current',
                    default => 'changed',
                }];
            }

            $rows[] = ['source' => $page, 'fingerprint' => $fingerprint, 'translations' => $matches];
        }

        return ['rows' => $rows, 'hasNext' => $hasNext];
    }

    public function markReviewed(Page $source, Page $translation, string $fingerprint): void
    {
        $review = $this->entityManager->find(PageTranslationReview::class, ['source' => $source, 'translation' => $translation]);
        if (null === $review) {
            $review = new PageTranslationReview($source, $translation, $fingerprint);
            $this->entityManager->persist($review);
        }

        $review->sourceFingerprint = $fingerprint;
        $this->entityManager->flush();
    }

    public static function fingerprint(Page $page): string
    {
        return hash('xxh128', serialize([$page->h1, $page->title, $page->name, $page->mainContent, $page->getSearchExcerpt()]));
    }

    private function key(string $host, string $locale): string
    {
        return $host.'|'.$locale;
    }
}
