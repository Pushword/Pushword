<?php

declare(strict_types=1);

namespace Pushword\Core\Component\EntityFilter\ValueObject;

use Pushword\Core\Component\EntityFilter\Filter\HtmlUnpublishedLink;
use Pushword\Core\Entity\Page;

/**
 * The host and slug an href points at, as written: whether a page answers there is for
 * the caller to check.
 */
final readonly class LinkTarget
{
    private function __construct(
        public string $host,
        public string $slug,
    ) {
    }

    /** Null when it is not a page link (anchor, mailto/tel/js/data, relative path…). */
    public static function fromHref(string $href, Page $currentPage): ?self
    {
        if (str_starts_with($href, '/')) {
            return new self($currentPage->host, self::extractSlug($href));
        }

        if (! str_starts_with($href, 'http://') && ! str_starts_with($href, 'https://')) {
            return null;
        }

        $parts = parse_url($href);
        $host = $parts['host'] ?? '';

        return '' === $host ? null : new self($host, self::extractSlug($parts['path'] ?? ''));
    }

    /** @return array<string, list<string>> host => slugs of every link of the body */
    public static function slugsByHost(string $body, Page $currentPage): array
    {
        if (false === preg_match_all(HtmlUnpublishedLink::HTML_REGEX, $body, $matches)) {
            return [];
        }

        $slugsByHost = [];
        foreach ($matches['href'] as $href) {
            $target = self::fromHref($href, $currentPage);
            if ($target instanceof self) {
                $slugsByHost[$target->host][] = $target->slug;
            }
        }

        return $slugsByHost;
    }

    private static function extractSlug(string $path): string
    {
        $slug = trim((string) strtok($path, '#?'), '/');

        return '' !== $slug ? $slug : 'homepage';
    }
}
