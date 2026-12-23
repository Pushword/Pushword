<?php

declare(strict_types=1);

namespace Pushword\Core\Component\EntityFilter\Filter;

use Pushword\Core\Component\EntityFilter\Attribute\AsFilter;
use Pushword\Core\Component\EntityFilter\Manager;
use Pushword\Core\Component\EntityFilter\ValueObject\LinkTarget;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;

/**
 * Hide links pointing to pages that are not yet published.
 * Converts <a href="...">text</a> to
 * <span title="..." data-status="unpublished" data-href="...">text</span>
 * so the text stays visible, the URL is not clickable for visitors, and a
 * tooltip helps debugging. A small JS snippet restores the <a> for logged-in
 * editors using the original data-href.
 */
#[AsFilter]
final readonly class HtmlUnpublishedLink implements FilterInterface
{
    public const string HTML_REGEX = '/<a(?P<before>\s+[^>]*?)href=(?P<quote>["\'])(?P<href>[^"\']+)(?P=quote)(?P<after>[^>]*)>(?P<content>(?:(?!<\/a>).)*)<\/a>/is';

    public const string UNPUBLISHED_TITLE = 'Page en cours de publication';

    public function __construct(
        private PageRepository $pageRepository,
    ) {
    }

    public function apply(mixed $propertyValue, Page $page, Manager $manager, string $property = ''): mixed
    {
        assert(is_scalar($propertyValue));
        $body = (string) $propertyValue;

        if (! str_contains($body, '<a ')) {
            return $body;
        }

        $unpublished = $this->pageRepository->findUnpublishedAmong(LinkTarget::slugsByHost($body, $page));
        if ([] === $unpublished) {
            return $body;
        }

        return preg_replace_callback(
            self::HTML_REGEX,
            static fn (array $match): string => self::maybeMaskLink($match, $page, $unpublished),
            $body
        ) ?? $body;
    }

    /**
     * @param array<int|string, string>          $match
     * @param array<string, array<string, true>> $unpublished host => slug => true
     */
    private static function maybeMaskLink(array $match, Page $currentPage, array $unpublished): string
    {
        $href = $match['href'];
        $target = LinkTarget::fromHref($href, $currentPage);
        if (! $target instanceof LinkTarget || ! isset($unpublished[$target->host][$target->slug])) {
            return $match[0];
        }

        return '<span title="'.self::UNPUBLISHED_TITLE.'" data-status="unpublished" data-href="'.htmlspecialchars($href, \ENT_QUOTES | \ENT_HTML5).'">'.$match['content'].'</span>';
    }
}
