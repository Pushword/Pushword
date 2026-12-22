<?php

declare(strict_types=1);

namespace Pushword\Core\Component\EntityFilter\Filter;

use Pushword\Core\Component\EntityFilter\Attribute\AsFilter;
use Pushword\Core\Component\EntityFilter\Manager;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Service\LinkCollectorService;

/**
 * Collects internal link slugs from raw content before Twig/Markdown processing.
 * This allows Twig functions to filter out already-linked pages from listings.
 */
#[AsFilter]
final readonly class LinkCollector implements FilterInterface
{
    /**
     * Match markdown links: [text](/slug) or [text](/slug#anchor) or [text](/slug?param).
     */
    private const string MARKDOWN_LINK_REGEX = '/\]\(\/([a-z0-9][a-z0-9\-\_\/]*?)(?:[#\?\)])/i';

    /**
     * Match HTML href: href="/slug" or href='/slug'.
     */
    private const string HTML_HREF_REGEX = '/href=["\']\/([a-z0-9][a-z0-9\-\_\/]*?)["\'\#\?]/i';

    private const string TWIG_TOKEN_REGEX = '/\{\{.*?\}\}|\{%.*?%\}/s';

    private const string IMAGE_FILE_NAME_REGEX = '/[a-z0-9][a-z0-9._-]*\.(?:jpe?g|png|gif|webp|avif|svg)\b/i';

    public function __construct(
        private LinkCollectorService $linkCollector,
        private PageRepository $pageRepository,
        private MediaRepository $mediaRepository,
    ) {
    }

    public function apply(mixed $propertyValue, Page $page, Manager $manager, string $property = ''): mixed
    {
        assert(is_scalar($propertyValue));

        $slugs = self::extractLinkSlugs((string) $propertyValue);

        foreach ($slugs as $slug) {
            $this->linkCollector->registerSlug($slug);
        }

        // Batch-load these internal link targets in a single query so the
        // downstream Html*Link filters resolve each link from the warm slug
        // cache instead of firing one getPageBySlug() per link.
        $this->pageRepository->warmupSlugCacheFor($slugs, $page->host);
        $this->mediaRepository->warmupByFileNames(self::extractTwigImages((string) $propertyValue));

        return $propertyValue;
    }

    /**
     * Internal link targets of a raw content string, in occurrence order. Also
     * the seam PageCacheInvalidator diffs to decide whether a content edit can
     * affect other pages (linked_slugs, exclude_linked, contains_link_to…).
     *
     * @return string[]
     */
    public static function extractLinkSlugs(string $content): array
    {
        return [
            ...self::extractSlugs(self::MARKDOWN_LINK_REGEX, $content),
            ...self::extractSlugs(self::HTML_HREF_REGEX, $content),
        ];
    }

    /**
     * Images named in Twig calls — galleries, cards. Those are looked up on every
     * render, one query each, whereas a Markdown image is usually already baked into
     * its cached fragment and would be loaded here for nothing.
     *
     * @return string[]
     */
    private static function extractTwigImages(string $content): array
    {
        if (! str_contains($content, '{{') && ! str_contains($content, '{%')) {
            return [];
        }

        preg_match_all(self::TWIG_TOKEN_REGEX, $content, $tokens);
        preg_match_all(self::IMAGE_FILE_NAME_REGEX, implode("\n", $tokens[0]), $images);

        return array_unique($images[0]);
    }

    /**
     * @return string[]
     */
    private static function extractSlugs(string $pattern, string $content): array
    {
        if (false === preg_match_all($pattern, $content, $matches) || [] === $matches[1]) {
            return [];
        }

        return array_map(static fn (string $slug): string => rtrim($slug, '/'), $matches[1]);
    }
}
