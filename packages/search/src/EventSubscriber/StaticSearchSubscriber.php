<?php

declare(strict_types=1);

namespace Pushword\Search\EventSubscriber;

use Pushword\Search\Service\ExtractedTextCache;
use Pushword\Search\Service\Indexer;
use Pushword\Search\Service\IndexManager;
use Pushword\StaticGenerator\Event\StaticPageRenderedEvent;
use Pushword\StaticGenerator\Event\StaticPostGenerateEvent;
use Pushword\StaticGenerator\Event\StaticPreGenerateEvent;

use function Safe\json_encode;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Builds the per-host index as part of `pw:static` (opt-out via config) and
 * ships it into the static output:
 *  - the SQLite Loupe index, for a PHP/FrankenPHP endpoint at the edge, and/or
 *  - a client-side `search.json` fallback for zero-PHP deployments.
 */
final readonly class StaticSearchSubscriber implements EventSubscriberInterface
{
    private const int JSON_CONTENT_LENGTH = 1000;

    public function __construct(
        private Indexer $indexer,
        private ExtractedTextCache $textCache,
        private IndexManager $indexManager,
        private Filesystem $filesystem,
        private bool $indexOnStatic,
        private string $staticMode,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            StaticPreGenerateEvent::class => 'onPreGenerate',
            StaticPageRenderedEvent::class => 'onPageRendered',
            StaticPostGenerateEvent::class => 'onPostGenerate',
        ];
    }

    /** A full build renders everything again: the texts it finds at the end must be its own. */
    public function onPreGenerate(StaticPreGenerateEvent $event): void
    {
        if ($this->indexOnStatic && ! $event->incremental) {
            $this->textCache->clear($event->app->getMainHost());
        }
    }

    public function onPageRendered(StaticPageRenderedEvent $event): void
    {
        if (! $this->indexOnStatic) {
            return;
        }

        try {
            $this->indexer->rememberText($event->page, $event->renderEpoch);
        } catch (Throwable) {
            // The index extracts this text itself at the end, and reports what fails.
        }
    }

    public function onPostGenerate(StaticPostGenerateEvent $event): void
    {
        if (! $this->indexOnStatic || [] !== $event->errors) {
            return;
        }

        $host = $event->app->getMainHost();
        $documents = $this->indexer->buildDocumentsForHost($host, reuseUnchanged: true);
        $this->indexManager->replaceAll($host, $documents);

        if (\in_array($this->staticMode, ['endpoint', 'both'], true)) {
            // The documents just written are still in the WAL; without this the
            // copied file is an empty index.
            $this->indexManager->checkpoint($host);

            $this->filesystem->copy(
                $this->indexManager->getIndexFile($host),
                $event->staticDir.'/search/loupe.db',
                true,
            );
        }

        if (\in_array($this->staticMode, ['json', 'both'], true)) {
            $this->writeSearchJson($event->staticDir, $documents);
        }
    }

    /**
     * @param list<array<string, mixed>> $documents
     */
    private function writeSearchJson(string $staticDir, array $documents): void
    {
        $entries = array_map(static function (array $doc): array {
            $tags = array_filter((array) ($doc['tags'] ?? []), is_scalar(...));

            return [
                'title' => self::toString($doc['title'] ?? ''),
                'h1' => self::toString($doc['h1'] ?? ''),
                'url' => self::toString($doc['url'] ?? ''),
                'slug' => self::toString($doc['slug'] ?? ''),
                // tags must be a string here, not the array kept for the Loupe index.
                'tags' => implode(' ', array_map(strval(...), $tags)),
                'content' => mb_substr(self::toString($doc['content'] ?? ''), 0, self::JSON_CONTENT_LENGTH),
            ];
        }, $documents);

        $this->filesystem->dumpFile($staticDir.'/search.json', json_encode($entries));
    }

    /**
     * Document values are mixed because SearchDocumentEvent subscribers may
     * replace any of them. The client-side search.json is consumed by
     * simple-jekyll-search, which calls .trim() on every field value, so coerce
     * at this boundary rather than trusting the shape.
     */
    private static function toString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
