<?php

declare(strict_types=1);

namespace Pushword\Search\Service;

use DateTimeInterface;
use Pushword\Core\Entity\Page;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

/**
 * Keeps the text extracted from each page between two static builds.
 *
 * Extracting it renders the page a second time, which made indexing most of an
 * incremental build. A text is reused under the rule `pw:static --incremental` applies
 * to the page's file: neither the page nor the host's render epoch moved. One entry per
 * page, overwritten in place, so the cache cannot outgrow the corpus. A full build
 * renders everything again, texts included.
 */
final readonly class ExtractedTextCache
{
    /** Bounds the staleness of text that ages without a write (`yearsSince()`…). */
    private const int LIFETIME = 86400;

    private FilesystemAdapter $cache;

    public function __construct(string $textCacheDir)
    {
        $this->cache = new FilesystemAdapter(namespace: '', defaultLifetime: self::LIFETIME, directory: $textCacheDir);
    }

    /**
     * @param string                 $corpus  what the text depends on besides the page itself
     * @param callable(Page): string $extract
     * @param bool                   $reuse   false extracts the text anew, for the next build to reuse
     */
    public function get(Page $page, string $corpus, callable $extract, bool $reuse = true): string
    {
        if (null === $page->id) {
            return $extract($page);
        }

        $item = $this->cache->getItem('text.'.$page->id);
        $signature = hash('xxh128', implode('|', [
            $corpus,
            $page->host,
            $page->slug,
            $page->updatedAt?->format(DateTimeInterface::ATOM),
            $page->mainContent,
        ]));

        $entry = $item->get();
        if ($reuse && \is_array($entry) && ($entry[0] ?? null) === $signature && \is_string($entry[1] ?? null)) {
            return $entry[1];
        }

        $text = $extract($page);
        $this->cache->save($item->set([$signature, $text]));

        return $text;
    }
}
