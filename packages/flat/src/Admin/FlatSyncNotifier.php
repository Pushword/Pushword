<?php

declare(strict_types=1);

namespace Pushword\Flat\Admin;

use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\Service\FlatChangeDetector;
use Pushword\Flat\Service\FlatLockManager;
use Pushword\Flat\Sync\ConflictResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Notifies admin users about flat sync status, changes, and conflicts.
 */
final readonly class FlatSyncNotifier
{
    public function __construct(
        private FlatChangeDetector $changeDetector,
        private FlatLockManager $lockManager,
        private ConflictResolver $conflictResolver,
        private TranslatorInterface $translator,
        private RequestStack $requestStack,
        private SiteRegistry $apps,
        private FlatFileContentDirFinder $contentDirFinder,
    ) {
    }

    /**
     * Notify if there are flat file changes that need to be synced. A locked site is left out:
     * its lock warning already says so.
     */
    public function notifyIfChangesDetected(?string $host = null): void
    {
        $changedHosts = array_filter(
            $this->getWatchedHosts($host),
            fn (string $watchedHost): bool => $this->changeDetector->checkForChanges($watchedHost)['hasChanges']
                && null === $this->getActiveLock($watchedHost),
        );

        if ([] !== $changedHosts) {
            $this->addFlashOnce('info', $this->translator->trans('flatFilesModifiedNotification'), $changedHosts);
        }
    }

    /**
     * Notify if there's an active lock on flat files.
     */
    public function notifyIfLocked(?string $host = null): void
    {
        $lockedHosts = [];
        foreach ($this->getWatchedHosts($host) as $watchedHost) {
            $lock = $this->getActiveLock($watchedHost);
            if (null !== $lock) {
                $lockedHosts[$this->describeLock($lock, $watchedHost)][] = $watchedHost;
            }
        }

        foreach ($lockedHosts as $message => $hosts) {
            $this->addFlashOnce('warning', $message, $hosts);
        }
    }

    /**
     * Notify if there are unresolved conflicts.
     */
    public function notifyIfUnresolvedConflicts(?string $host = null): void
    {
        $conflicts = [];
        foreach ($this->getWatchedHosts($host) as $watchedHost) {
            $hostConflicts = $this->conflictResolver->findUnresolvedConflicts($watchedHost);
            if ([] !== $hostConflicts) {
                $conflicts[$watchedHost] = $hostConflicts;
            }
        }

        if ([] === $conflicts) {
            return;
        }

        $files = array_unique(array_merge(...array_values($conflicts)));

        $this->addFlashOnce('error', $this->translator->trans('flatUnresolvedConflicts', [
            '%count%' => \count($files),
            '%files%' => $this->preview(array_map(basename(...), $files)),
        ]), array_keys($conflicts));
    }

    /**
     * Run all notifications (conflicts, changes, lock).
     */
    public function notifyAll(?string $host = null): void
    {
        $this->notifyIfUnresolvedConflicts($host);
        // Before the locks: finding a change puts one.
        $this->notifyIfChangesDetected($host);
        $this->notifyIfLocked($host);
    }

    /**
     * Check if there are any pending issues (changes, lock, or conflicts).
     *
     * @return array{hasChanges: bool, isLocked: bool, hasConflicts: bool, conflictCount: int}
     */
    public function getStatus(?string $host = null): array
    {
        $resolvedHost = $host ?? $this->apps->getMainHost();

        $changes = $this->changeDetector->checkForChanges($resolvedHost);
        $conflicts = $this->conflictResolver->findUnresolvedConflicts($resolvedHost);

        return [
            'hasChanges' => $changes['hasChanges'],
            'isLocked' => $this->lockManager->isLocked($resolvedHost),
            'hasConflicts' => [] !== $conflicts,
            'conflictCount' => \count($conflicts),
        ];
    }

    /**
     * @return string[] the given host, or every host mirrored in flat files
     */
    private function getWatchedHosts(?string $host): array
    {
        return null !== $host ? [$host] : array_filter($this->apps->getHosts(), $this->contentDirFinder->has(...));
    }

    /**
     * The lock of the host or, failing that, the one taken without naming any host.
     *
     * @return array{locked: bool, lockedAt: int, lockedBy: string, ttl: int, reason: string, lockedByUser?: string}|null
     */
    private function getActiveLock(string $host): ?array
    {
        foreach ([$host, null] as $lockedHost) {
            if ($this->lockManager->isLocked($lockedHost)) {
                return $this->lockManager->getLockInfo($lockedHost);
            }
        }

        return null;
    }

    /**
     * @param array{locked: bool, lockedAt: int, lockedBy: string, ttl: int, reason: string, lockedByUser?: string} $lock
     */
    private function describeLock(array $lock, string $host): string
    {
        if ($this->lockManager->isWebhookLocked($host)) {
            return $this->translator->trans('flatWebhookLockTitle').'. '.$this->translator->trans('flatWebhookLockMessage', [
                '%user%' => $lock['lockedByUser'] ?? '',
                '%reason%' => $lock['reason'],
            ]);
        }

        $reason = FlatLockManager::LOCK_TYPE_MANUAL === $lock['reason'] ? 'flatLockReasonManual' : $lock['reason'];

        return $this->translator->trans('flatLockWarning', ['%reason%' => $this->translator->trans($reason)]);
    }

    /**
     * @param string[] $hosts the hosts the message is about, named unless it is about all of them
     */
    private function addFlashOnce(string $type, string $message, array $hosts): void
    {
        $flashBag = $this->getFlashBag();
        if (! $flashBag instanceof FlashBagInterface) {
            return;
        }

        if (\count($hosts) < \count($this->apps->getHosts())) {
            $message = $this->preview($hosts).' – '.$message;
        }

        // EasyAdmin prints a flash message as HTML; a lock reason and a file name are free text.
        $message = htmlspecialchars($message);
        if (! \in_array($message, $flashBag->peek($type), true)) {
            $flashBag->add($type, $message);
        }
    }

    /**
     * @param string[] $names
     */
    private function preview(array $names): string
    {
        return implode(', ', \array_slice($names, 0, 3)).(\count($names) > 3 ? ', …' : '');
    }

    private function getFlashBag(): ?FlashBagInterface
    {
        $request = $this->requestStack->getCurrentRequest();
        if (! $request instanceof Request) {
            return null;
        }

        if (! $request->hasSession()) {
            return null;
        }

        $session = $request->getSession();
        if (! $session instanceof FlashBagAwareSessionInterface) {
            return null;
        }

        return $session->getFlashBag();
    }
}
