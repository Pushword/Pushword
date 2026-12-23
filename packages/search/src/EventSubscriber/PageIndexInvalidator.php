<?php

declare(strict_types=1);

namespace Pushword\Search\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Pushword\Core\Cache\PageCacheSuppressor;
use Pushword\Core\Entity\Page;
use Pushword\Core\Site\SiteConfig;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Search\Message\ReindexPageMessage;
use Pushword\Search\Message\RemovePageMessage;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Incremental search index updates: a single-page reindex on save, a removal on delete.
 *
 * Dispatch waits for terminate: Doctrine calls these listeners inside the transaction,
 * where a synchronous reindex rendered the page and wrote the index with the database
 * locked, made the editor wait for both, and rolled the save back when it failed. After
 * terminate the response is already sent, whatever the transport.
 */
#[AsEntityListener(event: Events::postPersist, entity: Page::class)]
#[AsEntityListener(event: Events::postUpdate, entity: Page::class)]
#[AsEntityListener(event: Events::preRemove, entity: Page::class)]
final class PageIndexInvalidator implements ResetInterface
{
    /** @var array<int, ReindexPageMessage|RemovePageMessage> by page id: the last write wins */
    private array $pending = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly SiteRegistry $siteRegistry,
        private readonly PageCacheSuppressor $suppressor,
        private readonly bool $incremental,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function postPersist(Page $page): void
    {
        $this->queueReindex($page);
    }

    public function postUpdate(Page $page): void
    {
        $this->queueReindex($page);
    }

    public function preRemove(Page $page): void
    {
        if ($this->shouldRun($page) && null !== $page->id) {
            $this->pending[$page->id] = new RemovePageMessage($page->id, $page->host);
        }
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    #[AsEventListener(event: ConsoleEvents::TERMINATE)]
    #[AsEventListener(event: WorkerMessageHandledEvent::class)]
    #[AsEventListener(event: WorkerMessageFailedEvent::class)]
    public function dispatchPending(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $pageId => $message) {
            try {
                $this->bus->dispatch($message);
            } catch (Throwable $throwable) {
                // The page is saved: an unwritable index must neither lose the pages
                // queued behind it nor bring a Messenger worker down.
                $this->logger?->error('Search: page {id} could not be indexed — {error}', [
                    'id' => $pageId,
                    'error' => $throwable->getMessage(),
                ]);
            }
        }
    }

    public function reset(): void
    {
        $this->pending = [];
    }

    private function queueReindex(Page $page): void
    {
        if ($this->shouldRun($page) && null !== $page->id) {
            $this->pending[$page->id] = new ReindexPageMessage($page->id);
        }
    }

    private function shouldRun(Page $page): bool
    {
        return $this->incremental
            && ! $this->suppressor->isSuppressed()
            && $this->siteRegistry->findByHost($page->host) instanceof SiteConfig;
    }
}
