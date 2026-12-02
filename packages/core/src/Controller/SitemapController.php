<?php

declare(strict_types=1);

namespace Pushword\Core\Controller;

use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Site\RequestContext;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment as Twig;

/**
 * Handles sitemap generation in XML and TXT formats.
 */
final class SitemapController extends AbstractPushwordController
{
    public function __construct(
        SiteRegistry $apps,
        RequestContext $requestContext,
        Twig $twig,
        private readonly PageRepository $pageRepository,
    ) {
        parent::__construct($apps, $requestContext, $twig);
    }

    #[Route('/{_locale}sitemap.{_format}', name: 'pushword_page_sitemap', requirements: ['_locale' => RoutePatterns::LOCALE, '_format' => 'xml|txt'], methods: ['GET', 'HEAD'], priority: -10)]
    #[Route('/{host}/{_locale}sitemap.{_format}', name: 'custom_host_pushword_page_sitemap', requirements: ['_locale' => RoutePatterns::LOCALE, '_format' => 'xml|txt', 'host' => RoutePatterns::HOST], methods: ['GET', 'HEAD'], priority: -11)]
    public function show(Request $request, string $_format): Response
    {
        $template = '/page/sitemap.'.$_format.'.twig';
        $view = $this->getView($template);
        $leanQuery = PageRepository::class === $this->pageRepository::class
            && '@Pushword'.$template === $view
            && realpath($this->twig->getLoader()->getSourceContext($view)->getPath()) === realpath(__DIR__.'/../templates'.$template);
        $pages = $this->getPages($request, $leanQuery);

        if ([] === $pages) {
            throw $this->createNotFoundException();
        }

        // The bundled text template only writes URLs. Site templates can read translations.
        if (! $leanQuery || 'xml' === $_format) {
            $this->pageRepository->preloadTranslations($pages);
        }

        return $this->render(
            $view,
            [
                'pages' => $pages,
                'app_base_url' => $this->apps->getApp()->baseUrl,
            ]
        );
    }

    /**
     * @return list<Page>
     */
    private function getPages(Request $request, bool $leanQuery): array
    {
        $requestedLocale = rtrim($request->attributes->getString('_locale'), '/');

        $query = $this->pageRepository->getIndexablePagesQuery(
            $this->apps->getMainHost(),
            '' !== $requestedLocale ? $requestedLocale : $this->requestContext->currentSite->locale,
        )->orderBy('p.publishedAt', 'DESC');

        // The bundled views leave the standard fetch joins unused. Custom repositories may filter on them.
        if ($leanQuery) {
            $query->select('p')->resetDQLPart('join');
        }

        /** @var list<Page> */
        return $query->getQuery()->getResult();
    }
}
