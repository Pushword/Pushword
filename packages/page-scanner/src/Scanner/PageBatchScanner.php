<?php

declare(strict_types=1);

namespace Pushword\PageScanner\Scanner;

use Generator;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Symfony\Component\Stopwatch\Stopwatch;

/** Scans a list of pages in this process: the whole corpus, or the share of one worker. */
final readonly class PageBatchScanner
{
    public function __construct(
        private PageScannerService $scanner,
        private PageRepository $pageRepo,
    ) {
    }

    /**
     * @param Page[] $pages
     *
     * @return Generator<int, PageScanResult>
     */
    public function scan(array $pages, bool $checkUnpublished = false, ?Stopwatch $stopwatch = null): Generator
    {
        $linkedDocsScanner = $this->scanner->linkedDocsScanner;
        $linkGraphScanner = $this->scanner->linkGraphScanner;
        if ($checkUnpublished) {
            $linkedDocsScanner->enableCheckUnpublished();
        }

        // Templates fingerprint the corpus on every page they render: ask the database once.
        $this->pageRepo->pinLightCache();

        try {
            $stopwatch?->start('preload.caches');
            $this->scanner->preloadCaches();
            $this->pageRepo->preloadTranslations($pages);
            foreach ($pages as $page) {
                $this->pageRepo->warmupSlugCache($page->host);
            }

            $stopwatch?->stop('preload.caches');

            foreach ($pages as $page) {
                // Both accumulate: start each page from a clean slate.
                $linkedDocsScanner->enableDeferredExternalMode();
                $linkGraphScanner->reset();

                $stopwatch?->start('scanPage');
                $startedAt = hrtime(true);
                $errors = $this->scanner->scan($page);
                $duration = hrtime(true) - $startedAt;
                $stopwatch?->stop('scanPage');

                yield new PageScanResult(
                    (int) $page->id,
                    $page->host,
                    $page->slug,
                    $page->isIndexable(),
                    true === $errors ? [] : $errors,
                    $linkGraphScanner->getEdges(),
                    $linkedDocsScanner->getDeferredExternalChecks(),
                    intdiv($duration, 1_000_000),
                );
            }
        } finally {
            $linkedDocsScanner->disableDeferredExternalMode();
            $this->pageRepo->releaseLightCache();
        }
    }
}
