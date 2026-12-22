<?php

declare(strict_types=1);

namespace Pushword\Search\Tests;

use Loupe\Loupe\Internal\Index\IndexInfo;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Cache\RenderEpoch;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Search\Event\SearchDocumentEvent;
use Pushword\Search\Service\ExtractedTextCache;
use Pushword\Search\Service\Indexer;
use Pushword\StaticGenerator\Event\StaticPostGenerateEvent;

use function Safe\json_decode;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Group('integration')]
final class StaticSearchSubscriberTest extends KernelTestCase
{
    private const int JSON_CONTENT_LENGTH = 1000;

    public function testEmitsSearchJsonAndIndexDb(): void
    {
        $dir = $this->generateStatic();

        try {
            self::assertFileExists($dir.'/search.json');
            self::assertFileExists($dir.'/search/loupe.db');

            // Loupe writes in WAL mode: the documents land in `loupe.db-wal` and
            // reach `loupe.db` only once it is checkpointed. Copying the bare file
            // before that ships a valid but empty index — the JSON fallback still
            // works, so only counting the rows catches it.
            self::assertGreaterThan(
                0,
                $this->countExportedDocuments($dir),
                'the exported index must carry the documents, not just an empty header page',
            );

            // simple-jekyll-search calls .trim() on every field value, so each
            // one must be a string — an array (e.g. tags) breaks client search.
            foreach ($this->readSearchJson($dir) as $entry) {
                self::assertIsArray($entry);
                foreach ($entry as $value) {
                    self::assertIsString($value);
                }
            }
        } finally {
            new Filesystem()->remove($dir);
        }
    }

    /**
     * SearchDocumentEvent listeners receive `mixed` and may overwrite a core
     * field. Loupe's schema catches that on searchable/filterable attributes,
     * but `url` and `slug` are neither, so they reach search.json unchecked —
     * coerce them, since simple-jekyll-search calls .trim() on every value.
     */
    public function testCoercesNonStringFieldsSetByAListener(): void
    {
        $dir = $this->generateStatic(static function (SearchDocumentEvent $searchDocumentEvent): void {
            $searchDocumentEvent->setAttribute('url', 42);
            $searchDocumentEvent->setAttribute('slug', ['broken']);
        });

        try {
            foreach ($this->readSearchJson($dir) as $entry) {
                self::assertIsArray($entry);
                self::assertSame('42', $entry['url']);
                self::assertSame('', $entry['slug']);
            }
        } finally {
            new Filesystem()->remove($dir);
        }
    }

    public function testFlattensTagsAndTruncatesContent(): void
    {
        $dir = $this->generateStatic(static function (SearchDocumentEvent $searchDocumentEvent): void {
            $searchDocumentEvent->setAttribute('tags', ['alpha', 'beta']);
            $searchDocumentEvent->setAttribute('content', str_repeat('a', 2 * self::JSON_CONTENT_LENGTH));
        });

        try {
            foreach ($this->readSearchJson($dir) as $entry) {
                self::assertIsArray($entry);
                self::assertSame('alpha beta', $entry['tags']);
                self::assertIsString($entry['content']);
                self::assertSame(self::JSON_CONTENT_LENGTH, mb_strlen($entry['content']));
            }
        } finally {
            new Filesystem()->remove($dir);
        }
    }

    /** Rendering every body again made indexing most of an incremental build. */
    public function testOnlyAnIncrementalBuildReusesTheTextsOfUnchangedPages(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $host = $container->get(SiteRegistry::class)->get('localhost.dev')->getMainHost();
        $pages = $container->get(PageRepository::class)->getIndexablePagesQuery($host, '')->getQuery()->getResult();
        self::assertIsArray($pages);
        self::assertNotEmpty($pages);
        $page = $pages[0];
        self::assertInstanceOf(Page::class, $page);

        $indexer = $container->get(Indexer::class);
        $text = $this->contentOf($indexer->buildDocumentsForHost($host));

        // Same page, epoch and corpus: a marker planted in the cache shows what is reused.
        $corpus = $container->get(RenderEpoch::class)->get($host).'|'.$container->get(PageRepository::class)->getPublishedCorpusState($host)['pages'];
        $container->get(ExtractedTextCache::class)->get($page, $corpus, static fn (): string => 'marker', false);

        $dir = $this->generateStatic(incremental: true);
        self::assertSame('marker', $this->contentOf($this->readSearchJson($dir)));
        new Filesystem()->remove($dir);

        $dir = $this->generateStatic();
        self::assertSame(mb_substr($text, 0, self::JSON_CONTENT_LENGTH), $this->contentOf($this->readSearchJson($dir)));
        new Filesystem()->remove($dir);
    }

    /** @param array<mixed> $documents in page order */
    private function contentOf(array $documents): string
    {
        self::assertIsArray($documents[0]);
        self::assertIsString($documents[0]['content']);

        return $documents[0]['content'];
    }

    /**
     * A generation that reported errors would ship a search index built from a
     * broken render, so nothing is written at all.
     */
    public function testSkipsAFailedGeneration(): void
    {
        $dir = $this->generateStatic(null, ['/broken-page']);

        try {
            self::assertFileDoesNotExist($dir.'/search.json');
            self::assertFileDoesNotExist($dir.'/search/loupe.db');
        } finally {
            new Filesystem()->remove($dir);
        }
    }

    /**
     * @param ?callable(SearchDocumentEvent): void $documentListener
     * @param array<string>                        $errors
     *
     * @return string the static directory the subscriber wrote into
     */
    private function generateStatic(?callable $documentListener = null, array $errors = [], bool $incremental = false): string
    {
        self::bootKernel();
        $container = self::getContainer();
        $dispatcher = $container->get(EventDispatcherInterface::class);
        $app = $container->get(SiteRegistry::class)->get('localhost.dev');

        if (null !== $documentListener) {
            $dispatcher->addListener(SearchDocumentEvent::class, $documentListener);
        }

        $dir = sys_get_temp_dir().'/pw-search-static-'.uniqid();
        new Filesystem()->mkdir($dir);

        $dispatcher->dispatch(new StaticPostGenerateEvent($app, $dir, $incremental, $errors));

        return $dir;
    }

    /**
     * Read the exported index as a deployed endpoint would: straight off the
     * copied file, with none of the sidecars that were next to the original.
     */
    private function countExportedDocuments(string $dir): int
    {
        $pdo = new PDO('sqlite:'.$dir.'/search/loupe.db');

        // Copied before the WAL was folded in, the file carries no schema at all —
        // report that as zero documents so the assertion, not PDO, tells the story.
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = '".IndexInfo::TABLE_NAME_DOCUMENTS."'");
        self::assertNotFalse($tables);

        if (false === $tables->fetchColumn()) {
            return 0;
        }

        $statement = $pdo->query('SELECT COUNT(*) FROM '.IndexInfo::TABLE_NAME_DOCUMENTS);
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
    }

    /**
     * @return array<mixed> the decoded search.json entries
     */
    private function readSearchJson(string $dir): array
    {
        $json = json_decode((string) file_get_contents($dir.'/search.json'), true);

        self::assertIsArray($json);
        self::assertNotEmpty($json);

        return $json;
    }
}
