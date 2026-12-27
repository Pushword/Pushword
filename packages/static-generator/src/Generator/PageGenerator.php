<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Generator;

use DateTimeInterface;
use Exception;
use Override;
use Psr\Log\LoggerInterface;
use Pushword\Admin\PushwordAdminBundle;
use Pushword\Core\Entity\Page;
use Pushword\Core\Utils\PathGuard;
use Pushword\StaticGenerator\Cache\PageCachePublication;
use Pushword\StaticGenerator\DependencyInjection\Compiler\PageResetterPass;
use Pushword\StaticGenerator\DependencyInjection\Configuration;

use function Safe\preg_match;

use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

class PageGenerator extends AbstractGenerator
{
    /** Bounds the memory of a batch: its entities are dropped every so many renders. */
    private const int RENDERS_PER_ENTITY_MANAGER = 50;

    /** Renders of the running batch, null when a page is generated on its own. */
    protected ?int $batchRenders = null;

    private ?string $previousStaticDir = null;

    /** @var array<int, true>|null */
    private ?array $parentPageIdsWithChildren = null;

    #[Required]
    public RedirectionManager $redirectionManager;

    #[Required]
    public LoggerInterface $logger;

    #[Required]
    public HtmlMinification $htmlMinification;

    #[Required]
    public HtmlPublisher $htmlPublisher;

    #[Required]
    public PageCachePublication $cachePublication;

    public function setPreviousStaticDir(?string $directory): void
    {
        $this->previousStaticDir = null === $directory ? null : Path::canonicalize($directory);
    }

    #[Override]
    public function generate(?string $host = null): void
    {
        parent::generate($host);

        if (self::class === static::class) {
            throw new Exception('no plan to call generate, maybe you want to call generatePage ?');
        }
    }

    public function generatePage(Page $page): void
    {
        // A held page keeps its previously generated static file untouched so the
        // pending edit stays out of production until publication is released.
        if ($page->holdPublicationAt instanceof DateTimeInterface) {
            return;
        }

        if ($page->hasRedirection()) {
            $this->redirectionManager->addPage($page);

            return;
        }

        if ([] !== $page->redirectFrom) {
            $this->redirectionManager->addRedirectFrom($page);
        }

        // In cache mode, honour per-page opt-out via customProperties[cache] = false,
        // and leave the error page to PHP: cached, /404 would answer 200, not 404.
        if ('static' === $this->app->getStr('cache', 'none')
            && (false === $page->getCustomProperty('cache') || $page->isErrorPage())
        ) {
            return;
        }

        $this->saveAsStatic($this->generateLivePathFor($page), $this->generateFilePath($page), $page);

        $this->generateFeedFor($page);
    }

    protected function generateFilePath(Page $page, ?int $pager = null): string
    {
        $slug = '' === $page->getRealSlug() ? 'index' : $page->getRealSlug();

        if (preg_match('/.+\.(json|xml)$/i', $page->getRealSlug()) >= 1) {
            return PathGuard::joinUnder($this->getStaticDir(), $slug);
        }

        if ($pager >= 1) {
            $filePath = 'index' === $slug ? '' : rtrim($slug, '/');

            return PathGuard::joinUnder($this->getStaticDir(), $filePath, $pager.'.html');
        }

        return PathGuard::joinUnder($this->getStaticDir(), $slug.'.html');
    }

    /**
     * Generate static file for feed indexing children pages
     * (only if children pages exists).
     */
    protected function generateFeedFor(Page $page): void
    {
        if (! $this->hasChildrenPages($page)) {
            return;
        }

        $liveUri = $this->generateLivePathFor($page, 'pushword_page_feed');
        $staticFile = preg_replace('/.html$/', '.xml', $this->generateFilePath($page)) ?? throw new Exception();
        $this->saveAsStatic($liveUri, $staticFile, $page, feed: true);
    }

    /** @param int[] $parentPageIds */
    protected function setParentPageIdsWithChildren(array $parentPageIds): void
    {
        $this->parentPageIdsWithChildren = array_fill_keys($parentPageIds, true);
    }

    private function hasChildrenPages(Page $page): bool
    {
        if (null === $this->parentPageIdsWithChildren || null === $page->id) {
            return $page->hasChildrenPages();
        }

        return isset($this->parentPageIdsWithChildren[$page->id]);
    }

    protected function saveAsStatic(string $liveUri, string $destination, ?Page $page = null, bool $feed = false): void
    {
        $current = 1;
        while (null !== ($next = $this->saveStaticFile($liveUri, $destination, $page, $feed)) && $page instanceof Page) {
            if ($next !== $current + 1) {
                $this->setErrorFor($liveUri, $page, 'Invalid pager '.$next.', expected '.($current + 1));

                return;
            }

            $slug = ltrim($page->getRealSlug().'/'.$next, '/');
            if ($this->pageRepository->getPage($slug, $this->app->getHostForDoctrineSearch()) instanceof Page) {
                $this->setErrorFor($liveUri, $page, 'Pager conflicts with page '.$slug);

                return;
            }

            $current = $next;
            $liveUri = rtrim($this->generateLivePathFor($page), '/').'/'.$next;
            $destination = $this->generateFilePath($page, $next);
        }
    }

    /**
     * The pages of a batch read one corpus, so they share the entities already loaded.
     * A page generated on its own starts afresh: its process may have been alive, and
     * its entities stale, for hours.
     */
    private function resetRenderServices(): void
    {
        $sharesEntities = null !== $this->batchRenders && 0 !== $this->batchRenders++ % self::RENDERS_PER_ENTITY_MANAGER;

        /** @var ResetInterface $resetter */
        $resetter = static::getKernel()->getContainer()->get($sharesEntities ? PageResetterPass::SERVICE : 'services_resetter');
        $resetter->reset();
    }

    /** Returns the next page number, including when the file is unchanged. */
    private function saveStaticFile(string $liveUri, string $destination, ?Page $page, bool $feed): ?int
    {
        $revision = $page instanceof Page && 'static' === $this->app->getStr('cache', 'none')
            ? $this->cachePublication->revision($page)
            : null;
        $stopwatch = $this->staticAppGenerator->getStopwatch();

        $request = Request::create($liveUri);
        $renderKernel = static::getKernel();
        if ($page instanceof Page) {
            $request->attributes->set('_pushword_page', $page);
            $stopwatch?->start('page.render');

            try {
                $this->resetRenderServices();
                /** @var StaticPageRenderer $renderer */
                $renderer = $renderKernel->getContainer()->get(StaticPageRenderer::class);
                $renderEpoch = $this->staticAppGenerator->getSampledRenderEpoch($this->app->getMainHost());
                $response = $renderer->render($request, $page, $feed, $renderEpoch);
            } catch (Throwable) {
                // Keep the HTTP error response and its debug detail for failed renders.
                $renderKernel->getContainer()->get('services_resetter')->reset();
                $response = $renderKernel->handle($request);
            } finally {
                $stopwatch?->stop('page.render');
            }
        } else {
            $stopwatch?->start('kernel.handle');
            $response = $renderKernel->handle($request);
            $stopwatch?->stop('kernel.handle');
        }

        if ($response->isRedirect()) {
            $location = $response->headers->get('location');
            if (null !== $location) {
                $this->redirectionManager->add($liveUri, $location, $response->getStatusCode());
            }

            return null;
        }

        if (Response::HTTP_OK !== $response->getStatusCode()) {
            if (Response::HTTP_INTERNAL_SERVER_ERROR === $response->getStatusCode()) {
                $detail = '';
                $body = static::getKernel()->isDebug()
                    ? $response->getContent()
                    : static::getDebugKernel()->handle($request)->getContent();

                if (\is_string($body) && '' !== $body) {
                    $text = strip_tags($body);
                    $text = (string) preg_replace('/\s+/', ' ', trim($text));
                    $detail = ' - '.mb_substr($text, 0, 300);
                }

                $this->setErrorFor($liveUri, $page, 'status code '.$response->getStatusCode().$detail);
            } else {
                $this->logWarning($liveUri, $page, 'status code '.$response->getStatusCode().' - skipping');
            }

            return null;
        }

        $content = $response->getContent();
        if (false === $content) {
            $this->setErrorFor($liveUri, $page, 'no content');

            return null;
        }

        $isHtml = $this->responseIsHtml($response);
        if ($isHtml && ! mb_check_encoding($content, 'UTF-8')) {
            $this->setErrorFor($liveUri, $page, 'invalid UTF-8 before minification');

            return null;
        }

        $next = null;
        if ($isHtml && $page instanceof Page) {
            if (str_contains($content, '<!-- pager:')) {
                preg_match('#<!-- pager:(\d+) -->#', $content, $match);
                $next = (int) ($match[1] ?? 0);
            }

            // Under a publication lock the page must be on disk before the lock is released.
            if (null === $revision && $this->publishNatively($destination, $content)) {
                return $next;
            }

            $stopwatch?->start('html.compress');
            $content = $this->compress($content);
            $stopwatch?->stop('html.compress');
        }

        if ($isHtml && ! mb_check_encoding($content, 'UTF-8')) {
            $this->setErrorFor($liveUri, $page, 'invalid UTF-8 after minification');

            return null;
        }

        // Skip write+compression if content is identical (useful in incremental mode)
        if (file_exists($destination) && $content === file_get_contents($destination)) {
            return $next;
        }

        if (null === $revision) {
            $this->writeFile($destination, $content, $isHtml);
        } else {
            $this->cachePublication->publish($page, $revision, function () use ($destination, $content, $isHtml): void {
                $this->writeFile($destination, $content, $isHtml);
                // An async compressor must finish under the publication lock too:
                // otherwise it could recreate an old sidecar after invalidation.
                $this->finishCompression();
            });
        }

        return $next;
    }

    /** Hands a rendered page over, to be minified, written and compressed while PHP renders the next one. */
    private function publishNatively(string $destination, string $html): bool
    {
        $operation = $this->htmlMinification->nativeOperation($html);
        if (null === $operation) {
            return false;
        }

        $previousFilePath = $this->previousFilePath($destination);
        $compressor = $this->compressor(null !== $previousFilePath);

        return $this->htmlPublisher->publish(
            $html,
            $operation,
            $destination,
            $previousFilePath,
            $compressor->availableCompressors ?? [],
            $compressor->brotliQuality ?? CompressionAlgorithm::BROTLI_QUALITY,
            $compressor->reuseBrotli ?? true,
            // Even over an identical page: the worker may have failed between it and its compressed files.
            fn () => $this->writeFile($destination, $this->compress($html), true),
        );
    }

    private function writeFile(string $destination, string $content, bool $isHtml): void
    {
        $stopwatch = $this->staticAppGenerator->getStopwatch();
        $stopwatch?->start('file.write');
        $this->filesystem->dumpFile($destination, $content);
        $stopwatch?->stop('file.write');

        if ($isHtml || str_contains($destination, '.xml')) {
            $previousFilePath = $this->previousFilePath($destination);
            $this->compressor(null !== $previousFilePath)?->compressFile($destination, $previousFilePath);
        }
    }

    private ?Compressor $compressor = null;

    /** The same file in the export this build replaces. */
    private function previousFilePath(string $filePath): ?string
    {
        if (null === $this->previousStaticDir || $this->previousStaticDir === Path::canonicalize($this->getStaticDir())) {
            return null;
        }

        return PathGuard::joinUnder($this->previousStaticDir, Path::makeRelative($filePath, $this->getStaticDir()));
    }

    private function compressor(bool $hasPreviousExport): ?Compressor
    {
        if (! $this->useGenerator(PagesCompressor::class)) {
            return null;
        }

        $quality = Configuration::brotliQuality($this->app);
        $reuseBrotli = ! $hasPreviousExport
            || $quality === $this->staticAppGenerator->getStateManager()->getBrotliQuality($this->app->getMainHost());
        if (! $this->compressor instanceof Compressor
            || $this->compressor->brotliQuality !== $quality
            || $this->compressor->reuseBrotli !== $reuseBrotli
        ) {
            $this->finishCompression();
            $this->compressor = new Compressor(brotliQuality: $quality, reuseBrotli: $reuseBrotli);
        }

        return $this->compressor;
    }

    private int $minificationSkippedReported = 0;

    /**
     * One line per host when the environment's libxml forced us to serve
     * unminified HTML, so a broken host is visible instead of silently bigger.
     * The counter is process-wide, hence the delta: hosts sharing a process
     * would otherwise each report their predecessors' pages too.
     */
    protected function minificationSkippedNotice(): ?string
    {
        $skipped = HtmlMinifier::$skippedOnBrokenLibxml - $this->minificationSkippedReported;
        if (0 === $skipped) {
            return null;
        }

        $this->minificationSkippedReported = HtmlMinifier::$skippedOnBrokenLibxml;

        return \sprintf(
            '%d page(s) served unminified: libxml %s drops multi-byte characters on 4096-byte parse boundaries — upgrade libxml',
            $skipped,
            \LIBXML_DOTTED_VERSION,
        );
    }

    /**
     * Wait for all compression processes to finish.
     * Should be called after generating all pages.
     */
    public function finishCompression(): void
    {
        $this->htmlPublisher->finish();
        if ($this->compressor instanceof Compressor) {
            $this->compressor->waitForCompressionToFinish();
        }
    }

    private function setErrorFor(string $liveUri, ?Page $page = null, string $msg = ''): void
    {
        $identifier = $page instanceof Page && class_exists(PushwordAdminBundle::class) ?
                     '['.$liveUri.']('.$this->router->getRouter()->generate('admin_page_edit', ['entityId' => $page->id]).')'
                     : $liveUri;
        $this->setError('An error occured when generating '.$identifier.('' !== $msg ? ' ('.$msg.')' : ''));
        // throw new Exception('An error occured when generating `'.$liveUri.'`'); //exit($this->kernel->handle($request));
    }

    private function logWarning(string $liveUri, ?Page $page = null, string $msg = ''): void
    {
        $base = $this->apps->get()->getStr('base_live_url');
        $url = $base.$liveUri;
        $identifier = $page instanceof Page && class_exists(PushwordAdminBundle::class) ?
                     '['.$url.']('.$base.$this->router->getRouter()->generate('admin_page_edit', ['entityId' => $page->id]).')'
                     : $url;
        $this->logger->warning('Skipping generation for '.$identifier.('' !== $msg ? ' ('.$msg.')' : ''));
    }

    private function responseIsHtml(Response $response): bool
    {
        return str_contains($response->headers->all()['content-type'][0] ?? '', 'html');
    }

    protected function compress(string $html): string
    {
        return $this->htmlMinification->compress($html);
    }
}
