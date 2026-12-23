<?php

declare(strict_types=1);

namespace Pushword\Flat;

use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\Sync\ConversationSyncInterface;
use Pushword\Flat\Sync\FlatSyncInterface;
use Pushword\Flat\Sync\MediaSync;
use Pushword\Flat\Sync\PageSync;
use Pushword\Flat\Sync\SnippetSync;
use Pushword\Flat\Sync\UserSync;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\Service\ResetInterface;

final class FlatFileSync implements ResetInterface
{
    private ?Stopwatch $stopwatch = null;

    /** Users belong to every host, like the media library: once per run is enough. */
    private bool $usersImported = false;

    /**
     * @param iterable<FlatSyncInterface> $taggedSyncs
     */
    public function __construct(
        public readonly PageSync $pageSync,
        public readonly MediaSync $mediaSync,
        private readonly SiteRegistry $apps,
        private readonly ?ConversationSyncInterface $conversationSync = null,
        private readonly ?UserSync $userSync = null,
        public readonly ?SnippetSync $snippetSync = null,
        private readonly iterable $taggedSyncs = [],
    ) {
    }

    /** Opens a new run: what every host shares is synced again. */
    public function reset(): void
    {
        $this->usersImported = false;
        $this->mediaSync->reset();
    }

    public function setOutput(OutputInterface $output): void
    {
        $this->mediaSync->setOutput($output);
        $this->pageSync->setOutput($output);
        $this->userSync?->setOutput($output);
        $this->snippetSync?->setOutput($output);
    }

    public function setStopwatch(Stopwatch $stopwatch): void
    {
        $this->stopwatch = $stopwatch;
        $this->mediaSync->setStopwatch($stopwatch);
        $this->pageSync->setStopwatch($stopwatch);
    }

    /** @param string[] $pageSlugs */
    public function sync(?string $host = null, bool $forceExport = false, ?string $exportDir = null, string $entity = 'all', array $pageSlugs = []): void
    {
        if (\in_array($entity, ['media', 'all'], true)) {
            $this->stopwatch?->start('media.sync');
            $this->mediaSync->sync($host, $forceExport, $exportDir);
            $this->stopwatch?->stop('media.sync');
        }

        if (\in_array($entity, ['page', 'all'], true)) {
            $this->stopwatch?->start('page.sync');
            $this->pageSync->sync($host, $forceExport, $exportDir, $pageSlugs);
            $this->stopwatch?->stop('page.sync');
        }

        if (\in_array($entity, ['conversation', 'all'], true) && $this->conversationSync instanceof ConversationSyncInterface) {
            $this->stopwatch?->start('conversation.sync');
            $this->conversationSync->sync($host, $forceExport);
            $this->stopwatch?->stop('conversation.sync');
        }

        if (\in_array($entity, ['user', 'all'], true)) {
            $this->importUsers();
        }

        if (\in_array($entity, ['snippet', 'all'], true) && $this->snippetSync instanceof SnippetSync) {
            $this->stopwatch?->start('snippet.sync');
            $this->snippetSync->sync($host, $forceExport);
            $this->stopwatch?->stop('snippet.sync');
        }

        foreach ($this->taggedSyncs as $taggedSync) {
            if (\in_array($entity, [$taggedSync->getEntityName(), 'all'], true)) {
                $taggedSync->sync($host, $forceExport);
            }
        }
    }

    private function importUsers(): void
    {
        if ($this->usersImported || ! $this->userSync instanceof UserSync) {
            return;
        }

        $this->stopwatch?->start('user.sync');
        $this->userSync->import();
        $this->stopwatch?->stop('user.sync');
        $this->usersImported = true;
    }

    /** @param string[] $pageSlugs */
    public function import(?string $host = null, string $entity = 'all', bool $force = false, array $pageSlugs = []): void
    {
        if (\in_array($entity, ['media', 'all'], true)) {
            $this->stopwatch?->start('media.sync');
            $this->mediaSync->import($host);
            $this->stopwatch?->stop('media.sync');
        }

        if (\in_array($entity, ['page', 'all'], true)) {
            $this->stopwatch?->start('page.sync');
            $this->pageSync->import($host, $force, $pageSlugs);
            $this->stopwatch?->stop('page.sync');
        }

        if (\in_array($entity, ['conversation', 'all'], true) && $this->conversationSync instanceof ConversationSyncInterface) {
            $this->stopwatch?->start('conversation.sync');
            $this->conversationSync->import($host);
            $this->stopwatch?->stop('conversation.sync');
        }

        if (\in_array($entity, ['user', 'all'], true)) {
            $this->importUsers();
        }

        if (\in_array($entity, ['snippet', 'all'], true) && $this->snippetSync instanceof SnippetSync) {
            $this->stopwatch?->start('snippet.sync');
            $this->snippetSync->import($host);
            $this->stopwatch?->stop('snippet.sync');
        }

        foreach ($this->taggedSyncs as $taggedSync) {
            if (\in_array($entity, [$taggedSync->getEntityName(), 'all'], true)) {
                $taggedSync->import($host);
            }
        }
    }

    /** @param string[] $pageSlugs */
    public function export(?string $host = null, ?string $exportDir = null, bool $force = false, string $entity = 'all', array $pageSlugs = []): void
    {
        if (\in_array($entity, ['media', 'all'], true)) {
            $this->stopwatch?->start('media.sync');
            $this->mediaSync->export($host, $force, $exportDir);
            $this->stopwatch?->stop('media.sync');
        }

        if (\in_array($entity, ['page', 'all'], true)) {
            $this->stopwatch?->start('page.sync');
            $this->pageSync->export($host, $force, $exportDir, $pageSlugs);
            $this->stopwatch?->stop('page.sync');
        }

        if (\in_array($entity, ['conversation', 'all'], true) && $this->conversationSync instanceof ConversationSyncInterface) {
            $this->stopwatch?->start('conversation.sync');
            $this->conversationSync->export($host, $force);
            $this->stopwatch?->stop('conversation.sync');
        }

        if (\in_array($entity, ['snippet', 'all'], true) && $this->snippetSync instanceof SnippetSync) {
            $this->stopwatch?->start('snippet.sync');
            $this->snippetSync->export($host);
            $this->stopwatch?->stop('snippet.sync');
        }

        foreach ($this->taggedSyncs as $taggedSync) {
            if (\in_array($entity, [$taggedSync->getEntityName(), 'all'], true)) {
                $taggedSync->export($host);
            }
        }
    }

    /**
     * Whether exporting pages for this host would rewrite nothing.
     * {@see PageSync::isMirrorCurrent()}.
     */
    public function isPageMirrorCurrent(?string $host = null): bool
    {
        return $this->pageSync->isMirrorCurrent($host);
    }

    /** @return string[] */
    public function getHosts(): array
    {
        return $this->apps->getHosts();
    }
}
