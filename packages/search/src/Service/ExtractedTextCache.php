<?php

declare(strict_types=1);

namespace Pushword\Search\Service;

use DateTimeInterface;
use Psr\Cache\CacheItemInterface;
use Pushword\Core\Entity\Page;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

/**
 * Keeps the text extracted from each page of a host, one entry per page.
 *
 * Extracting it renders the page's body, which the static build has just done for its
 * HTML: indexing then took a third of a full build. So the build stores the text of every
 * page it renders ({@see remember()}), and the index reads it back.
 *
 * A text is reused under the rule `pw:static --incremental` applies to the page's file:
 * neither the page nor the host's render epoch moved.
 */
final class ExtractedTextCache
{
    /** Bounds the staleness of a text no build renders, when it ages without a write (`yearsSince()`…). */
    private const int LIFETIME = 86400;

    /** @var array<string, FilesystemAdapter> */
    private array $caches = [];

    public function __construct(
        private readonly string $textCacheDir,
    ) {
    }

    /**
     * @param callable(Page): string $extract
     * @param bool                   $reuse   false extracts the text anew, for the next build to reuse
     */
    public function get(string $host, Page $page, string $renderEpoch, callable $extract, bool $reuse = true): string
    {
        if (null === $page->id) {
            return $extract($page);
        }

        $item = $this->item($host, $page->id);
        $signature = $this->signature($page, $renderEpoch);
        $entry = $item->get();
        if ($reuse && \is_array($entry) && ($entry[0] ?? null) === $signature && \is_string($entry[1] ?? null)) {
            return $entry[1];
        }

        $text = $extract($page);
        $this->cache($host)->save($item->set([$signature, $text])->expiresAfter(self::LIFETIME));

        return $text;
    }

    /** The text of a page the build has just rendered: it stays true as long as that HTML does. */
    public function remember(string $host, Page $page, string $renderEpoch, string $text): void
    {
        if (null !== $page->id) {
            $this->cache($host)->save($this->item($host, $page->id)->set([$this->signature($page, $renderEpoch), $text]));
        }
    }

    public function clear(string $host): void
    {
        $this->cache($host)->clear();
    }

    private function item(string $host, int $pageId): CacheItemInterface
    {
        return $this->cache($host)->getItem((string) $pageId);
    }

    private function cache(string $host): FilesystemAdapter
    {
        return $this->caches[$host] ??= new FilesystemAdapter(namespace: hash('xxh128', $host), directory: $this->textCacheDir);
    }

    private function signature(Page $page, string $renderEpoch): string
    {
        return hash('xxh128', implode('|', [
            $renderEpoch,
            $page->host,
            $page->slug,
            $page->updatedAt?->format(DateTimeInterface::ATOM),
            $page->mainContent,
        ]));
    }
}
