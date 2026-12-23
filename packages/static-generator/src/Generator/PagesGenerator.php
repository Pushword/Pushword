<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Generator;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Pushword\Core\Entity\Page;
use Pushword\Core\Twig\MediaExtension;
use Pushword\StaticGenerator\GenerationStateManager;
use Pushword\StaticGenerator\IncrementalGeneratorInterface;
use Symfony\Component\Stopwatch\StopwatchEvent;
use Throwable;

class PagesGenerator extends PageGenerator implements IncrementalGeneratorInterface
{
    private bool $incremental = false;

    public function setIncremental(bool $incremental): void
    {
        $this->incremental = $incremental;
    }

    #[Override]
    public function generate(?string $host = null): void
    {
        $this->generateSelection($host, null);
    }

    /** @param list<string> $slugs */
    public function generateSelectedSlugs(array $slugs): void
    {
        $this->generateSelection(null, $slugs);
    }

    /** @param list<string>|null $slugs */
    private function generateSelection(?string $host, ?array $slugs): void
    {
        parent::generate($host);

        $pages = $this->loadPublishedPages($slugs);
        if (null === $pages) {
            return;
        }

        $this->preloadMediaCache();
        $this->pinRenderLightCache();
        $this->getPageRepository()->preloadTranslations($pages);
        $this->preloadParentPageIdsWithChildren();

        $stateManager = $this->staticAppGenerator->getStateManager();
        $hostName = $this->app->getMainHost();
        $epoch = $this->staticAppGenerator->getSampledRenderEpoch($hostName);

        $totalPages = \count($pages);
        $currentPage = 0;

        foreach ($pages as $page) {
            ++$currentPage;

            // In incremental mode, skip pages that haven't changed
            if (null === $slugs && $this->incremental && ! $this->needsRegeneration($page, $hostName, $epoch)) {
                $this->staticAppGenerator->writeln(\sprintf(
                    '[%d/%d] <comment>Skipped</comment> %s/%s (unchanged)',
                    $currentPage,
                    $totalPages,
                    $hostName,
                    $page->slug ?: 'index',
                ));

                continue;
            }

            // Held pages keep their current static file until publication is released.
            if (null !== $page->holdPublicationAt) {
                $this->staticAppGenerator->writeln(\sprintf(
                    '[%d/%d] <comment>Held</comment> %s/%s (publication on hold)',
                    $currentPage,
                    $totalPages,
                    $hostName,
                    $page->slug ?: 'index',
                ));

                continue;
            }

            $slug = $page->slug ?: 'index';
            $this->staticAppGenerator->writeln(\sprintf(
                '[%d/%d] Generating %s/%s',
                $currentPage,
                $totalPages,
                $hostName,
                $slug,
            ));

            $stopwatch = $this->staticAppGenerator->getStopwatch();

            try {
                $stopwatch?->start('generatePage');
                $stopwatch?->start('page:'.$slug);
                $redirects = $this->renderPage($page, null !== $slugs);
                $event = $stopwatch?->stop('page:'.$slug);
                $stopwatch?->stop('generatePage');

                if ($event instanceof StopwatchEvent && $event->getDuration() > 500) {
                    $this->staticAppGenerator->writeln(\sprintf(
                        '    <comment>⏱ %dms (slow)</comment>',
                        $event->getDuration(),
                    ));
                }

                // Update state for this page
                $stateManager->setPageState($hostName, $page->slug, $this->toImmutable($page->updatedAt), $epoch, $redirects); // @phpstan-ignore argument.type
            } catch (Throwable $e) {
                if (true === $stopwatch?->isStarted('page:'.$slug)) {
                    $stopwatch->stop('page:'.$slug);
                }

                if (true === $stopwatch?->isStarted('generatePage')) {
                    $stopwatch->stop('generatePage');
                }

                $this->setError(\sprintf('Failed to generate %s/%s: %s', $hostName, $slug, $e->getMessage()));
            }

            if (0 === $currentPage % 2) {
                static::getKernel()->getContainer()->get('doctrine.orm.entity_manager')->clear();
            }
        }

        $this->finishCompression();

        $notice = $this->minificationSkippedNotice();
        if (null !== $notice) {
            $this->staticAppGenerator->writeln('<comment>'.$notice.'</comment>');
        }
    }

    /**
     * Check if a page needs regeneration.
     */
    private function needsRegeneration(Page $page, string $host, string $epoch): bool
    {
        // Redirections are always processed (they update the redirection manager)
        if ($page->hasRedirection() || [] !== $page->redirectFrom) {
            return true;
        }

        $stateManager = $this->staticAppGenerator->getStateManager();

        return $stateManager->needsRegeneration(
            $host,
            $page->slug,
            $this->toImmutable($page->updatedAt), // @phpstan-ignore argument.type
            $epoch,
        );
    }

    /**
     * Convert DateTimeInterface to DateTimeImmutable.
     */
    private function toImmutable(DateTimeInterface $dateTime): DateTimeImmutable
    {
        return $dateTime instanceof DateTimeImmutable
            ? $dateTime
            : DateTimeImmutable::createFromInterface($dateTime);
    }

    /**
     * Preload all Media entities into a cache to avoid N+1 queries during rendering.
     */
    private function preloadMediaCache(): void
    {
        $container = static::getKernel()->getContainer();

        // No version bump here: media writes bump it themselves
        // (MediaCacheInvalidationListener), and MediaRepository never persists an
        // empty index, so the transient-empty poisoning this used to guard
        // against cannot be cached anymore. Bumping on every build was
        // re-rendering every image-bearing markdown fragment for nothing.
        /** @var MediaExtension $mediaExtension */
        $mediaExtension = $container->get(MediaExtension::class);
        $mediaExtension->preloadMediaCache();
    }

    /**
     * Generate only the given slugs (used by parallel workers).
     *
     * @param string[] $slugs
     */
    public function generateSlugs(array $slugs, string $workerStateFile, string $workerRedirectionsFile, ?string $host = null, ?string $sampledEpoch = null, bool $planned = false): void
    {
        parent::generate($host);

        $pages = $this->loadPublishedPages($slugs, worker: true);
        if (null === $pages) {
            return;
        }

        $this->preloadMediaCache();
        $this->pinRenderLightCache();
        $hostName = $this->app->getMainHost();

        $this->getPageRepository()->preloadTranslations($pages);
        $this->preloadParentPageIdsWithChildren();

        if (null !== $sampledEpoch) {
            $this->staticAppGenerator->setSampledRenderEpoch($hostName, $sampledEpoch);
        }

        $epoch = $this->staticAppGenerator->getSampledRenderEpoch($hostName);
        $totalPages = \count($pages);
        $currentPage = 0;
        $pageStates = [];

        foreach ($pages as $page) {
            ++$currentPage;

            if ($this->incremental && ! $this->needsRegeneration($page, $hostName, $epoch)) {
                echo \sprintf("[%d/%d] Skipped %s/%s (unchanged)\n", $currentPage, $totalPages, $hostName, $page->slug ?: 'index');

                continue;
            }

            if (null !== $page->holdPublicationAt) {
                echo \sprintf("[%d/%d] Held %s/%s (publication on hold)\n", $currentPage, $totalPages, $hostName, $page->slug ?: 'index');

                continue;
            }

            $slug = $page->slug ?: 'index';
            echo \sprintf("[%d/%d] Generating %s/%s\n", $currentPage, $totalPages, $hostName, $slug);

            try {
                $redirects = $this->renderPage($page, $planned);
                $pageStates[$page->slug] = GenerationStateManager::pageState(
                    $this->toImmutable($page->updatedAt), // @phpstan-ignore argument.type
                    $epoch,
                    $redirects,
                );
            } catch (Throwable $e) {
                $this->setError(\sprintf('Failed to generate %s/%s: %s', $hostName, $slug, $e->getMessage()));
            }

            if (0 === $currentPage % 2) {
                static::getKernel()->getContainer()->get('doctrine.orm.entity_manager')->clear();
            }
        }

        $this->finishCompression();

        $notice = $this->minificationSkippedNotice();
        if (null !== $notice) {
            echo $notice."\n";
        }

        // Write worker state
        file_put_contents($workerStateFile, json_encode(
            [$hostName => ['pages' => $pageStates]],
            \JSON_THROW_ON_ERROR,
        ));

        // Write worker redirections
        $this->redirectionManager->exportToFile($workerRedirectionsFile);
    }

    /**
     * @param string[]|null $slugs
     *
     * @return Page[]|null
     */
    private function loadPublishedPages(?array $slugs, bool $worker = false): ?array
    {
        $host = $this->app->getMainHost();
        $repository = $this->getPageRepository();
        if (null === $slugs) {
            return $repository->getPublishedPages($host);
        }

        $pages = [];
        foreach (array_chunk($slugs, 500) as $chunk) {
            array_push($pages, ...$repository->getPublishedPages($host, ['slug', 'IN', $chunk], ['id ASC']));
        }

        $loadedSlugs = array_map(static fn (Page $page): string => $page->slug, $pages);
        $missingSlugs = array_diff($slugs, $loadedSlugs);
        if ([] !== $missingSlugs) {
            $this->setError(\sprintf(
                '%s could not load %d published page(s) of %s, including %s; refusing an incomplete static export.',
                $worker ? 'Worker' : 'Static planner',
                \count($missingSlugs),
                $host,
                implode(', ', \array_slice($missingSlugs, 0, 3)),
            ));

            return null;
        }

        return $pages;
    }

    /** @return list<array{string, string, int}> */
    private function renderPage(Page $page, bool $planned): array
    {
        if (! $planned) {
            $this->generatePage($page);

            return [];
        }

        $offset = $this->redirectionManager->count();
        // Save aliases with the rendered redirects so a hold can replay the last published set.
        $this->generatePage($page);

        return $this->redirectionManager->drainSince($offset);
    }

    public function generatePageBySlug(string $slug, ?string $host = null): void
    {
        parent::generate($host);

        $this->preloadMediaCache();
        // A long-lived worker may hold the maps pinned by its last full build.
        $this->pinRenderLightCache();
        $pages = $this->getPageRepository()
            ->getPublishedPages($this->app->getMainHost(), ['slug', 'LIKE', $slug]);

        foreach ($pages as $page) {
            $this->generatePage($page);
        }

        $this->finishCompression();
    }

    private function preloadParentPageIdsWithChildren(): void
    {
        $this->setParentPageIdsWithChildren(
            $this->getPageRepository()->findParentPageIdsWithChildren($this->app->getMainHost()),
        );
    }

    private function pinRenderLightCache(): void
    {
        $renderManager = static::getKernel()->getContainer()->get('doctrine.orm.entity_manager');
        $this->enableSqliteRenderMapping($renderManager);
        $renderManager->getRepository(Page::class)->pinLightCache();
    }

    private function enableSqliteRenderMapping(EntityManagerInterface $renderManager): void
    {
        if ('Linux' !== \PHP_OS_FAMILY || true !== $this->params->get('pw.static_generator.sqlite_mmap')) {
            return;
        }

        $connection = $renderManager->getConnection();
        $path = $connection->getParams()['path'] ?? null;
        if (\is_string($path) && is_file($path) && $connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement('PRAGMA main.mmap_size=268435456');
        }
    }
}
