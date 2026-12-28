<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Cache;

use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use Pushword\Core\Cache\PageCacheSuppressor;
use Pushword\Core\Cache\RenderEpoch;
use Pushword\Core\Component\EntityFilter\Filter\LinkCollector;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\ValueObject\PageRedirection;
use Pushword\Core\Site\SiteConfig;
use Pushword\Core\Site\SiteRegistry;
use Pushword\StaticGenerator\Cache\Message\PageCacheRefreshMessage;
use Pushword\StaticGenerator\StaticAppGenerator;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Two reactions to a Page write:
 *
 * - Invalidate the page's own cached file before returning, then queue its refresh.
 * - Bump the host render epoch when the change can alter *other* pages' output
 *   (listings, navs, feeds, breadcrumbs). The bump feeds every consumer of the
 *   epoch: the sweep message for cache-mode hosts, cron `pw:static --incremental`
 *   for full-static ones — so it is deliberately not gated on cache mode.
 *
 * The suppressor (bulk flat imports) mutes the per-page message and the file
 * operations, never the bump: the deploy chain runs `pw:static --incremental`
 * after the import and relies on the epoch to know listings must resweep.
 * (HostSweepDispatcher separately drops sweep-queueing while suppressed.)
 */
#[AsEntityListener(event: Events::postPersist, entity: Page::class)]
#[AsEntityListener(event: Events::preUpdate, entity: Page::class)]
#[AsEntityListener(event: Events::postUpdate, entity: Page::class)]
#[AsEntityListener(event: Events::preRemove, entity: Page::class)]
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class PageCacheInvalidator implements ResetInterface
{
    /**
     * What cards, navs, sitemaps and feeds render of *other* pages
     * (see card.html.twig, rss.xml.twig, sitemap.xml.twig, breadcrumbs).
     */
    private const array LISTING_RELEVANT_FIELDS = [
        'title', 'h1', 'name', 'slug', 'parentPage', 'publishedAt', 'weight', 'locale', 'mainImage', 'host',
        'metaRobots', 'variantOf',
    ];

    /**
     * What the hreflang links of its translations depend on. Those often live on
     * another host, whose epoch has to move too.
     */
    private const array HREFLANG_RELEVANT_FIELDS = ['slug', 'host', 'locale', 'publishedAt', 'metaRobots', 'variantOf'];

    /**
     * Listing relevance is decided in preUpdate and bumps the epoch in postUpdate.
     * File invalidation waits for postFlush. Worker mode: reset() drains entries
     * a failed flush would leave behind. The value tells whether the hosts of the
     * page's translations are concerned too.
     *
     * @var array<int, bool>
     */
    private array $pendingListingRelevant = [];

    /** @var array<int, array{Page, ?Page}> */
    private array $pendingRefreshes = [];

    /** @var list<Page> */
    private array $pendingRemovals = [];

    /** @var array<int, Page> */
    private array $previousPaths = [];

    /** @var list<string> Hosts of the pages whose translations were linked or unlinked */
    private array $pendingHosts = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly SiteRegistry $apps,
        private readonly PageCacheSuppressor $suppressor,
        private readonly PageCacheFileManager $fileManager,
        private readonly RenderEpoch $renderEpoch,
    ) {
    }

    public function postPersist(Page $page): void
    {
        $this->queueRefresh($page);

        // A new published page appears in listings, navs and feeds.
        if ($page->isPublished()) {
            $this->bumpEpochs($page, withTranslations: true);
        }
    }

    public function preUpdate(Page $page, PreUpdateEventArgs $preUpdateEventArgs): void
    {
        if ($preUpdateEventArgs->hasChangedField('slug') || $preUpdateEventArgs->hasChangedField('host')) {
            $previous = clone $page;
            foreach (['slug', 'host'] as $field) {
                if ($preUpdateEventArgs->hasChangedField($field)) {
                    $oldValue = $preUpdateEventArgs->getOldValue($field);
                    if (null === $oldValue || \is_string($oldValue)) {
                        $previous->{$field} = $oldValue;
                    }
                }
            }

            $this->previousPaths[spl_object_id($page)] = $previous;
        }

        $changeSet = $preUpdateEventArgs->getEntityChangeSet();
        if ($this->isListingRelevant($page, $changeSet)) {
            $this->pendingListingRelevant[spl_object_id($page)] = $this->isHreflangRelevant($changeSet);
        }
    }

    public function postUpdate(Page $page): void
    {
        $objectId = spl_object_id($page);
        $this->queueRefresh($page, $this->previousPaths[$objectId] ?? null);
        unset($this->previousPaths[$objectId]);
        $withTranslations = $this->pendingListingRelevant[$objectId] ?? null;
        unset($this->pendingListingRelevant[$objectId]);

        if (null !== $withTranslations) {
            $this->bumpEpochs($page, $withTranslations);
        }
    }

    public function preRemove(Page $page): void
    {
        // Suppressed = a bulk import owns the files (`--force` deletes every
        // page before re-importing it — its output must survive that reset).
        if (! $this->suppressor->isSuppressed() && $this->isCacheSite($page)) {
            $this->pendingRemovals[] = clone $page;
        }

        // Every listing that displayed the page must drop it.
        if ($page->isPublished()) {
            $this->bumpEpochs($page, withTranslations: true);
        }
    }

    /**
     * Linking or unlinking two existing pages changes their relation alone, for which
     * Doctrine fires no entity event. Page keeps the relation symmetric: each page
     * concerned has its own collection scheduled here.
     */
    public function onFlush(OnFlushEventArgs $onFlushEventArgs): void
    {
        foreach ($onFlushEventArgs->getObjectManager()->getUnitOfWork()->getScheduledCollectionUpdates() as $collection) {
            $page = $collection->getOwner();
            // postPersist() covers a new page and its translations.
            if (! $page instanceof Page || null === $page->id || ! $page->isPublished()) {
                continue;
            }

            if ('translations' === $collection->getMapping()->fieldName && $this->changesLanguageLinks($collection)) {
                $this->queueRefresh($page);
                $this->pendingHosts[] = $page->host;
            }
        }
    }

    public function reset(): void
    {
        $this->pendingListingRelevant = [];
        $this->pendingRefreshes = [];
        $this->pendingRemovals = [];
        $this->previousPaths = [];
        $this->pendingHosts = [];
    }

    public function postFlush(): void
    {
        // No rendering or cache writes inside the transaction. Invalidate before
        // dispatch so both sync handlers and an idle async queue behave correctly.
        $pending = $this->pendingRefreshes;
        $removed = $this->pendingRemovals;
        $hosts = $this->pendingHosts;
        $this->pendingRefreshes = [];
        $this->pendingRemovals = [];
        $this->pendingHosts = [];

        // Before the dispatch: a sync handler stamps the page with the current epoch.
        foreach (array_unique($hosts) as $host) {
            $this->renderEpoch->bump($host);
        }

        foreach ($removed as $page) {
            $this->fileManager->delete($page);
        }

        foreach ($pending as [$page, $previous]) {
            $this->fileManager->invalidate($page, $previous);

            if ($this->isCacheSite($page) && null !== $page->id) {
                $this->bus->dispatch(new PageCacheRefreshMessage($page->id));
            }
        }
    }

    /**
     * @param array<string, array{mixed, mixed}|PersistentCollection<array-key, object>> $changeSet
     */
    private function isListingRelevant(Page $page, array $changeSet): bool
    {
        // Draft edits touch no listing: drafts are not rendered anywhere else.
        // An appearing/disappearing publication date is the exception — that IS
        // the transition listings react to.
        if (! $page->isPublished() && ! isset($changeSet['publishedAt'])) {
            return false;
        }

        if ([] !== array_intersect(self::LISTING_RELEVANT_FIELDS, array_keys($changeSet))) {
            return true;
        }

        if ($this->togglesRedirection($changeSet)) {
            return true;
        }

        // A prose edit stays private to the page — unless it adds or removes an
        // internal link, which other pages render via linked_slugs & friends.
        if (isset($changeSet['mainContent']) && \is_array($changeSet['mainContent'])) {
            [$old, $new] = $changeSet['mainContent'];

            return LinkCollector::extractLinkSlugs(\is_string($old) ? $old : '')
                !== LinkCollector::extractLinkSlugs(\is_string($new) ? $new : '');
        }

        return false;
    }

    /**
     * @param array<string, array{mixed, mixed}|PersistentCollection<array-key, object>> $changeSet
     */
    private function isHreflangRelevant(array $changeSet): bool
    {
        return [] !== array_intersect(self::HREFLANG_RELEVANT_FIELDS, array_keys($changeSet))
            || $this->togglesRedirection($changeSet);
    }

    /**
     * A page that becomes a redirection, or stops being one, leaves or joins the
     * listings and the hreflang links without any metadata change.
     *
     * @param array<string, array{mixed, mixed}|PersistentCollection<array-key, object>> $changeSet
     */
    private function togglesRedirection(array $changeSet): bool
    {
        if (! isset($changeSet['mainContent']) || ! \is_array($changeSet['mainContent'])) {
            return false;
        }

        [$old, $new] = $changeSet['mainContent'];

        return (\is_string($old) && PageRedirection::fromContent($old) instanceof PageRedirection)
            !== (\is_string($new) && PageRedirection::fromContent($new) instanceof PageRedirection);
    }

    /**
     * Linking a draft shows nowhere: its publication will bump.
     *
     * @param PersistentCollection<array-key, object> $translations
     */
    private function changesLanguageLinks(PersistentCollection $translations): bool
    {
        return [] !== $translations->getDeleteDiff()
            || array_any($translations->getInsertDiff(), static fn (mixed $page): bool => $page instanceof Page && $page->isPublished());
    }

    private function bumpEpochs(Page $page, bool $withTranslations): void
    {
        $hosts = [$page->host];
        if ($withTranslations) {
            foreach ($page->translations as $translation) {
                $hosts[] = $translation->host;
            }
        }

        foreach (array_unique($hosts) as $host) {
            $this->renderEpoch->bump($host);
        }
    }

    private function queueRefresh(Page $page, ?Page $previous = null): void
    {
        if ($this->suppressor->isSuppressed() || $page->holdPublicationAt instanceof DateTimeInterface || null === $page->id) {
            return;
        }

        if (! $this->isCacheSite($page) && (! $previous instanceof Page || ! $this->isCacheSite($previous))) {
            return;
        }

        $this->pendingRefreshes[spl_object_id($page)] = [$page, $previous];
    }

    private function isCacheSite(Page $page): bool
    {
        $app = $this->apps->findByHost($page->host);

        return $app instanceof SiteConfig && StaticAppGenerator::isCacheMode($app);
    }
}
