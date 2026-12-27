<?php

declare(strict_types=1);

namespace Pushword\Core\Component\EntityFilter\Filter;

use Psr\Cache\CacheItemPoolInterface;
use Pushword\Core\Component\EntityFilter\Attribute\AsFilter;
use Pushword\Core\Component\EntityFilter\Manager;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\Typographer;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Render-time typography: sources stay plain ASCII (git-friendly, greppable),
 * the typographic characters only exist in the rendered output.
 * Disable per page with `filter_typography: 0`.
 */
#[AsFilter]
class Typography implements FilterInterface
{
    /** Bump when {@see Typographer} changes its output: the pool outlives deploys. */
    private const int CACHE_VERSION = 1;

    /** Reading an entry costs more than fixing a shorter text. */
    private const int MIN_CACHED_LENGTH = 8192;

    public function __construct(
        private readonly Typographer $typographer,
        private readonly SiteRegistry $apps,
        #[Autowire(service: 'cache.pushword_markdown')]
        private readonly ?CacheItemPoolInterface $cache = null,
    ) {
    }

    public function apply(mixed $propertyValue, Page $page, Manager $manager, string $property = ''): mixed
    {
        if (! \is_string($propertyValue) || '' === $propertyValue) {
            return $propertyValue;
        }

        $locale = '' !== $page->locale ? $page->locale : $this->apps->get($page->host)->locale;

        if (! $this->cache instanceof CacheItemPoolInterface || \strlen($propertyValue) < self::MIN_CACHED_LENGTH) {
            return $this->typographer->fix($propertyValue, $locale);
        }

        $item = $this->cache->getItem('pw_typo.'.hash('xxh128', self::CACHE_VERSION.'|'.$locale.'|'.$propertyValue));
        $fixed = $item->isHit() ? $item->get() : null;
        if (! \is_string($fixed)) {
            $fixed = $this->typographer->fix($propertyValue, $locale);
            $this->cache->save($item->set($fixed));
        }

        return $fixed;
    }
}
