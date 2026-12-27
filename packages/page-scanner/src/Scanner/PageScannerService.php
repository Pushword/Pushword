<?php

declare(strict_types=1);

namespace Pushword\PageScanner\Scanner;

use LogicException;
use Pushword\Core\Controller\PageController;
use Pushword\Core\Entity\Page;
use Pushword\Core\Router\PushwordRouteGenerator;
use Pushword\Core\Service\LinkCollectorService;
use Pushword\Core\Site\RequestContext;
use Pushword\Core\Twig\MediaExtension;
use Pushword\Core\Utils\TwigErrorExtractor;
use Pushword\PageScanner\Service\ErrorIgnoreRules;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Translation\DataCollectorTranslator;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;

/**
 * Permit to find error in image or link.
 *
 * @phpstan-type PageDetails array{id: int, slug: string, h1: string, metaRobots: string, host: string}
 * @phpstan-type ScanError array{code: string, message: string, page: PageDetails}
 */
final class PageScannerService
{
    /** @var list<ScanError> */
    private array $errors = [];

    /** @var string[] What the page being scanned asked not to be told about. */
    private array $pageIgnorePatterns = [];

    #[Required]
    public LinkedDocsScanner $linkedDocsScanner;

    #[Required]
    public ParentPageScanner $parentPageScanner;

    #[Required]
    public TodoScanner $todoScanner;

    #[Required]
    public BrokenImageScanner $brokenImageScanner;

    #[Required]
    public TwigErrorScanner $twigErrorScanner;

    #[Required]
    public DateShortcodeScanner $dateShortcodeScanner;

    #[Required]
    public MissingAltScanner $missingAltScanner;

    #[Required]
    public TranslationLocaleScanner $translationLocaleScanner;

    #[Required]
    public LinkGraphScanner $linkGraphScanner;

    /** @var DataCollectorTranslator|Translator */
    private readonly TranslatorInterface $translator;

    public function __construct(
        private readonly PushwordRouteGenerator $router,
        private readonly PageController $pageController,
        private readonly TwigErrorExtractor $errorExtractor,
        private readonly MediaExtension $mediaExtension,
        private readonly RequestContext $requestContext,
        private readonly RenderedPageFactsExtractor $renderedPageFactsExtractor,
        private readonly LinkCollectorService $linkCollector,
        TranslatorInterface $translator,
    ) {
        if (! $translator instanceof DataCollectorTranslator && ! $translator instanceof Translator) {
            throw new LogicException('Expected DataCollectorTranslator or Translator, got '.$translator::class);
        }

        $this->translator = $translator;
        $this->router->setUseCustomHostPath(false);
    }

    /**
     * Preload caches to avoid N+1 queries during scanning.
     * Call this before scanning multiple pages.
     */
    public function preloadCaches(): void
    {
        $this->mediaExtension->preloadMediaCache();
        $this->linkedDocsScanner->preloadPageCache();
    }

    /**
     * @return list<ScanError>|true
     */
    public function scan(Page $page): array|bool
    {
        $this->errors = [];
        $this->pageIgnorePatterns = ErrorIgnoreRules::forPage($page);

        // A list skips the pages already linked above it. Kept from one page to the
        // next, that memory would shorten every list, and the links it dropped would
        // go unchecked. Likewise a caption would hide a missing alt on another page.
        $this->linkCollector->reset();
        $this->mediaExtension->reset();

        $this->requestContext->setPager($page->getRealSlug(), 1);
        $pageHtml = $this->getHtml($page);
        $facts = $this->renderedPageFactsExtractor->extract($pageHtml);

        $this->addErrors($page, $this->linkedDocsScanner->scan($page, $pageHtml, $facts, $this->requestContext->lastPager ?? 1));
        $this->addErrors($page, $this->parentPageScanner->scan($page, $pageHtml));
        $this->addErrors($page, $this->todoScanner->scan($page, $pageHtml));
        $this->addErrors($page, $this->brokenImageScanner->scan($page, $pageHtml));
        $this->addErrors($page, $this->twigErrorScanner->scan($page, $pageHtml));
        $this->addErrors($page, $this->dateShortcodeScanner->scan($page, $pageHtml, $facts));
        $this->addErrors($page, $this->missingAltScanner->scan($page, $pageHtml, $facts));
        $this->addErrors($page, $this->translationLocaleScanner->scan($page, $pageHtml));

        // Reports nothing: it only rides the loop to collect the link graph from
        // the HTML we just rendered. Call reset() before scanning a page set.
        $this->linkGraphScanner->scan($page, $pageHtml, $facts);

        return [] === $this->errors ? true : $this->errors;
    }

    private function getHtml(Page $page): string
    {
        try {
            $this->pageController->setHost($page->host);
            $this->requestContext->currentPage = $page;
            $this->translator->setLocale('' !== $page->locale ? $page->locale : $this->requestContext->currentSite->locale);

            // Nothing to render, but its findings are still worded in its own language,
            // not in the one of the page scanned before it.
            if ($page->hasRedirection()) {
                return '';
            }

            $response = $this->pageController->showPage($page);

            if ($response->isRedirect()) {
                return '';
            }

            if (Response::HTTP_OK !== $response->getStatusCode()) {
                $this->addRenderError($page, sprintf('error occurred generating the page (%d)', $response->getStatusCode()));

                return '';
            }

            $content = $response->getContent();
            if (false === $content) {
                $this->addRenderError($page, 'error occurred generating the page (empty response)');

                return '';
            }

            return $content;
        } catch (RuntimeError|SyntaxError $twigError) {
            $this->addRenderError($page, $this->errorExtractor->formatErrorMessage($twigError));

            return '';
        } catch (Throwable $exception) {
            $this->addRenderError($page, $this->errorExtractor->formatGenericErrorMessage($exception));

            return '';
        }
    }

    /**
     * @param array<array{code: string, message: string}> $errors the scanners already
     *                                                            dropped what the page asked to ignore
     */
    private function addErrors(Page $page, array $errors): void
    {
        if ([] === $errors) {
            return;
        }

        $details = $this->pageDetails($page);
        foreach ($errors as $error) {
            $this->errors[] = $this->record($details, $error['code'], $error['message']);
        }
    }

    /**
     * The only finding this service raises itself: the page did not render, so
     * every scanner below it was handed an empty HTML.
     */
    private function addRenderError(Page $page, string $message): void
    {
        if (ErrorIgnoreRules::matches($this->pageIgnorePatterns, ScanErrorCode::RenderError->value, $message)) {
            return;
        }

        $this->errors[] = $this->record($this->pageDetails($page), ScanErrorCode::RenderError->value, $message);
    }

    /**
     * @param PageDetails $page
     *
     * @return ScanError
     */
    private function record(array $page, string $code, string $message): array
    {
        return [
            'code' => $code,
            'message' => $message,
            'page' => $page,
        ];
    }

    /** @return PageDetails */
    private function pageDetails(Page $page): array
    {
        return [
            'id' => $page->id ?? 0,
            'slug' => $page->slug,
            'h1' => $page->h1,
            'metaRobots' => $page->metaRobots,
            'host' => $page->host,
        ];
    }
}
