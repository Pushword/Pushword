<?php

declare(strict_types=1);

namespace Pushword\Core\Controller;

use LogicException;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Router\PushwordRouteGenerator;
use Pushword\Core\Site\RequestContext;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\DataCollectorTranslator;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment as Twig;

final class PageController extends AbstractPushwordController
{
    /** @var DataCollectorTranslator|Translator */
    private readonly TranslatorInterface $translator;

    public function __construct(
        SiteRegistry $apps,
        RequestContext $requestContext,
        Twig $twig,
        private readonly PageResolver $pageResolver,
        TranslatorInterface $translator,
        private readonly PushwordRouteGenerator $routeGenerator,
        private readonly PageRepository $pageRepository,
    ) {
        if (! $translator instanceof DataCollectorTranslator && ! $translator instanceof Translator) {
            throw new LogicException('A symfony codebase changed make this hack impossible (cf setLocale). Get `'.$translator::class.'`');
        }

        parent::__construct($apps, $requestContext, $twig);

        $this->translator = $translator;
    }

    public function setHost(string $host): self
    {
        $this->requestContext->switchSite($host);

        return $this;
    }

    #[Route('/{host}/{slug}', name: 'custom_host_pushword_page', requirements: ['slug' => RoutePatterns::SLUG, 'host' => RoutePatterns::HOST], defaults: ['slug' => ''], methods: ['GET', 'HEAD', 'POST'], priority: -60)]
    #[Route('/{slug}', name: 'pushword_page', requirements: ['slug' => RoutePatterns::SLUG], methods: ['GET', 'HEAD', 'POST'], priority: -70)]
    #[Route('/{host}/{pager}', name: 'custom_host_pushword_page_homepage_pager', requirements: ['host' => RoutePatterns::HOST, 'pager' => RoutePatterns::PAGER_OPTIONAL], defaults: ['pager' => 1], methods: ['GET', 'HEAD', 'POST'], priority: -80)]
    #[Route('/{pager}', name: 'pushword_page_homepage_pager', requirements: ['pager' => RoutePatterns::PAGER], defaults: ['slug' => '', 'pager' => 1], methods: ['GET', 'HEAD', 'POST'], priority: -80)]
    #[Route('/{host}/{slug}/{pager}', name: 'custom_host_pushword_page_pager', requirements: [
        'slug' => RoutePatterns::SLUG,
        'host' => RoutePatterns::HOST,
        'pager' => RoutePatterns::PAGER,
    ], defaults: ['slug' => '', 'pager' => 1], methods: ['GET', 'HEAD', 'POST'], priority: -80)]
    #[Route('/{slug}/{pager}', name: 'pushword_page_pager', requirements: ['slug' => RoutePatterns::SLUG_WITH_TRAILING, 'pager' => RoutePatterns::PAGER], defaults: ['slug' => '', 'pager' => 1], methods: ['GET', 'HEAD', 'POST'], priority: -80)]
    public function show(Request $request, string $slug = ''): Response
    {
        // Bot scans like /wp-login.php match the custom-host route's {host} segment
        // (they look like a hostname) but resolve to no configured site. Serving them
        // would silently render the default site's page at a junk URL; 404 cheaply
        // instead, before any page lookup.
        $routeHost = $request->attributes->getString('host', '');
        if ('' !== $routeHost && ! $this->apps->isKnownHost($routeHost)) {
            throw $this->createNotFoundException();
        }

        $normalizedSlug = '' === $slug ? 'homepage' : $slug;
        $page = $this->pageResolver->findPageOr404($request, $normalizedSlug, true);

        if (! $page instanceof Page) {
            $redirect = $this->resolveRedirectFrom($normalizedSlug);
            if (null !== $redirect) {
                return $this->redirectEditorial($redirect['url'], $redirect['code']);
            }

            throw $this->createNotFoundException();
        }

        $host = $request->query->get('host');
        if ('' !== $host && $host === $request->getHost()) {
            $redirect = $this->checkIfUriIsCanonical($request, $page);
            if (false !== $redirect) {
                return $this->redirect($redirect, Response::HTTP_MOVED_PERMANENTLY);
            }
        }

        if ($page->hasRedirection()) {
            return $this->redirectEditorial($this->resolveRedirectionUrl($page), $page->getRedirectionCode());
        }

        $request->setLocale($page->locale);
        $this->translator->setLocale($page->locale);

        $response = $this->showPage($page);

        // Visited at its own URL, the error page answers with the status it carries
        // for a missing one. Not in showPage(): error.html.twig embeds that through
        // render(controller()), which throws on a non-2xx fragment.
        if ($page->isErrorPage()) {
            $response->setStatusCode(Response::HTTP_NOT_FOUND);
        }

        return $response;
    }

    public function showPage(Page $page): Response
    {
        // The CMS error page is a subrequest. A failed listing's bounds would
        // otherwise raise another 404 while Symfony renders the first one.
        if ($page->isErrorPage()) {
            $this->requestContext->setPager($page->getRealSlug(), 1);
        }

        $this->requestContext->currentPage = $page;

        $params = ['page' => $page, ...$this->requestContext->currentSite->getParamsForRendering()];

        $view = $this->getView($page->getTemplate() ?? '/page/page.html.twig');

        $response = $this->render($view, $params, new Response());
        $html = (string) $response->getContent();
        $current = $this->requestContext->currentPager;
        $last = $this->requestContext->lastPager;
        if (null !== $last && $current > $last) {
            throw $this->createNotFoundException();
        }

        // The list in the body determines the bounds after the head was rendered.
        $links = $last > 1 ? $this->renderView($this->getView('/page/_pagination_links.html.twig'), [
            'page' => $page, 'current' => $current, 'last' => $last,
        ]) : '';
        if ($current < $last && ! str_contains($html, '<!-- pager:')) {
            $links .= '<!-- pager:'.($current + 1).' -->';
        }

        return $response->setContent(str_replace('<!-- pushword:pagination -->', $links, $html));
    }

    private function redirectEditorial(string $url, int $code): RedirectResponse
    {
        // An editor can retarget a 308 after it has been served.
        return new RedirectResponse($url, $code, Response::HTTP_PERMANENTLY_REDIRECT === $code
            ? ['Cache-Control' => 'no-cache, private']
            : []);
    }

    /**
     * Serve a `redirectFrom` entry: when no page owns the requested slug, an old path
     * declared on a destination page's redirectFrom resolves here. Internal targets are
     * route-generated so the canonical (host-prefixed) URL is used.
     *
     * @return ?array{url: string, code: int}
     */
    private function resolveRedirectFrom(string $slug): ?array
    {
        $host = $this->requestContext->currentSite->getMainHost();
        $redirect = $this->pageRepository->getRedirectFor(Page::normalizeSlug($slug), $host);

        if (null === $redirect) {
            return null;
        }

        return ['url' => $this->generateRedirectTarget($redirect['url'], $host), 'code' => $redirect['code']];
    }

    private function resolveRedirectionUrl(Page $page): string
    {
        return $this->generateRedirectTarget($page->getRedirectionUrl(), $page->host);
    }

    /**
     * Turn a redirect target into its final URL: an internal `/slug` that maps to an
     * existing page is route-generated (canonical, host-prefixed); anything else is
     * returned as-is (external URL, or internal target with no page).
     */
    private function generateRedirectTarget(string $url, string $host): string
    {
        if (! str_starts_with($url, '/')) {
            return $url;
        }

        $targetPage = $this->pageRepository->getPageBySlug(ltrim($url, '/'), $host);

        return $targetPage instanceof Page ? $this->routeGenerator->generate($targetPage) : $url;
    }

    /** @noRector */
    private function checkIfUriIsCanonical(Request $request, Page $page): false|string
    {
        $requestUri = $request->getRequestUri();

        $expected = $this->generateUrl('pushword_page', ['slug' => $page->getRealSlug()]);

        if ($requestUri !== $expected) {
            return $request->getBasePath().$expected;
        }

        return false;
    }
}
