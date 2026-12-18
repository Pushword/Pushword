<?php

declare(strict_types=1);

namespace Pushword\Core\Controller;

use DateTime;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Site\RequestContext;

use function Safe\preg_match;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

final readonly class PageResolver
{
    public function __construct(
        private PageRepository $pageRepository,
        private RequestContext $requestContext,
        private Security $security,
    ) {
    }

    public function findPageOr404(Request $request, string $slug, bool $extractPager = false): ?Page
    {
        $slug = self::normalizeSlug($slug);

        // Use pre-loaded page from static generator if available (avoids DB re-query)
        $preloaded = $request->attributes->get('_pushword_page');
        $page = $preloaded instanceof Page && self::normalizeSlug($preloaded->slug) === $slug
            ? $preloaded
            : $this->pageRepository->getPage($slug, $this->requestContext->currentSite->getHostForDoctrineSearch());

        if (! $page instanceof Page && $extractPager) {
            $page = $this->extractPager($request, $slug);
        }

        if (! $page instanceof Page) {
            return null;
        }

        if ('' === $page->locale) {
            $page->locale = $this->requestContext->currentSite->locale;
        }

        if ((! $page->isPublished() || $page->createdAt > new DateTime()) && ! $this->security->isGranted('ROLE_EDITOR')) {
            return null;
        }

        $this->requestContext->currentPage = $page;

        return $page;
    }

    private function extractPager(Request $request, string $slug): ?Page
    {
        if (1 !== preg_match('#(?:^|/)([1-9]\d*)$#', $slug, $match)) {
            return null;
        }

        /** @var array{0: string, 1: string} $match */
        $pager = filter_var($match[1], \FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
        if (false === $pager) {
            return null;
        }

        $unpaginatedSlug = substr($slug, 0, -\strlen($match[0]));
        $page = $this->findPageOr404($request, $unpaginatedSlug);
        if (! $page instanceof Page) {
            return null;
        }

        // The request listener ran before we knew this was a pager rather than a numeric slug.
        $this->requestContext->setPager($unpaginatedSlug, $pager);
        $request->attributes->set('pager', $pager);
        $request->attributes->set('slug', $unpaginatedSlug);

        return $page;
    }

    public static function normalizeSlug(?string $slug): string
    {
        return (null === $slug || '' === $slug) ? 'homepage' : rtrim(strtolower($slug), '/');
    }
}
