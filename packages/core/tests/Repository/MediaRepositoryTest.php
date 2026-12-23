<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\BackgroundTask\BackgroundTaskDispatcherInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Tests\Perf\QueryCountingTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

#[Group('integration')]
final class MediaRepositoryTest extends KernelTestCase
{
    use QueryCountingTrait;

    /** Media whose tags this test wrote straight to the column, to put back. */
    private ?string $taggedFileName = null;

    protected function tearDown(): void
    {
        $this->stopCountingQueries();
        $this->restoreTags();
        parent::tearDown();
    }

    /**
     * The admin media index asks for each tag list several times per request,
     * and every ask is a full scan of the media table. On a real one (11.6k
     * rows) that was 3 s of the page's TTFB.
     */
    public function testTagListsAreQueriedOncePerRequest(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $repo = $em->getRepository(Media::class);
        $this->startCountingQueries($em->getConnection());

        $queries = $this->countQueries(static function () use ($repo): void {
            // What MediaCrudController::configureFilters() and
            // configureResponseParameters() do between them.
            $repo->getMediaTags();
            $repo->getMediaPageTags();
            $repo->getMediaTags();
            $repo->getMediaPageTags();
            $repo->getAllTags();
        });

        // One scan for m.tags, one for m.pageTags, one for the page tags getAllTags() merges in.
        self::assertSame(3, $queries, 'each tag list must be scanned once per request');
    }

    /**
     * Worker mode: the memo is request-scoped, so a tag added by another
     * request must not be missing from the next one's filter choices.
     */
    public function testTagMemosDropAtResetBoundary(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $repo = $em->getRepository(Media::class);

        self::assertNotContains('addedElsewhere', $repo->getMediaTags());
        self::assertNotContains('inheritedElsewhere', $repo->getMediaPageTags());

        $this->writeTagsOutOfBand('1.jpg', 'tags', ['addedElsewhere']);
        $this->writeTagsOutOfBand('1.jpg', 'page_tags', ['inheritedElsewhere']);

        self::assertNotContains(
            'addedElsewhere',
            $repo->getMediaTags(),
            'within one request the memoized list is reused',
        );
        self::assertNotContains('inheritedElsewhere', $repo->getMediaPageTags());

        self::getContainer()->get('services_resetter')->reset();

        self::assertContains('addedElsewhere', $repo->getMediaTags());
        self::assertContains('inheritedElsewhere', $repo->getMediaPageTags());
    }

    /**
     * The memo is only safe because every media write invalidates it: a request
     * that saves a media and then renders the tag filter must see the new tag.
     */
    public function testAMediaWriteInvalidatesTheTagMemo(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $repo = $em->getRepository(Media::class);

        self::assertNotContains('savedInRequest', $repo->getMediaTags()); // warms the memo

        /** @var string $mediaDir */
        $mediaDir = self::getContainer()->getParameter('pw.media_dir');
        $fileName = '_tag-memo-test.jpg';
        $path = rtrim($mediaDir, '/').'/'.$fileName;
        file_put_contents($path, 'test');

        $media = new Media();
        $media->setProjectDir(self::getContainer()->getParameter('kernel.project_dir'))
            ->setStoreIn($mediaDir)
            ->setFileName($fileName)
            ->setMimeType('image/jpeg')
            ->setTags(['savedInRequest'])
            ->size = 1;
        $em->persist($media);
        $em->flush();

        try {
            self::assertContains('savedInRequest', $repo->getMediaTags());
        } finally {
            $em->remove($media);
            $em->flush();
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Straight to the column, no ORM: this stands in for the write another
     * request made, which nothing in this process can have invalidated.
     *
     * @param string[] $tags
     */
    private function writeTagsOutOfBand(string $fileName, string $column, array $tags): void
    {
        $this->taggedFileName = $fileName;
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->update(
            'media',
            [$column => json_encode($tags, \JSON_THROW_ON_ERROR)],
            ['media' => $fileName], // the fileName column, named 'media' for BC
        );
    }

    private function restoreTags(): void
    {
        if (null === $this->taggedFileName) {
            return;
        }

        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->update(
            'media',
            ['tags' => '[]', 'page_tags' => '[]'],
            ['media' => $this->taggedFileName],
        );

        $this->taggedFileName = null;
    }

    public function testFindDuplicate(): void
    {
        $repo = $this->getMediaRepository();

        $duplicate = $repo->findDuplicate(new Media()->setHash('testFakeHash'));
        self::assertNull($duplicate);

        $duplicate = $repo->findDuplicate($this->getMediaToTestDuplicate());
        self::assertInstanceOf(Media::class, $duplicate);
    }

    /** A former name owns no file, so only the current name counts, and never the media itself. */
    public function testFindOtherMediaNamedMatchesCurrentNamesOnly(): void
    {
        $repo = $this->getMediaRepository();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $suffix = uniqid();
        $media = $this->namedMedia('other-named-'.$suffix.'.png');
        $media->fileNameHistory = ['former-'.$suffix.'.png'];

        $em->persist($media);
        $em->flush();

        try {
            $found = $repo->findOtherMediaNamed('other-named-'.$suffix.'.png', null);
            self::assertSame($media->id, $found?->id);
            self::assertNull($repo->findOtherMediaNamed('other-named-'.$suffix.'.png', $media->id));
            self::assertNull($repo->findOtherMediaNamed('former-'.$suffix.'.png', null));
            self::assertNull($repo->findOtherMediaNamed('unknown-'.$suffix.'.png', null));
        } finally {
            $em->remove($media);
            $em->flush();
        }
    }

    public function testFindByFileNameListReadsOneConsoleArgument(): void
    {
        $repo = $this->getMediaRepository();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $suffix = uniqid();
        $first = $this->namedMedia('list-a-'.$suffix.'.png');
        $second = $this->namedMedia('list-b-'.$suffix.'.png');
        foreach ([$first, $second] as $media) {
            $em->persist($media);
        }

        $em->flush();

        try {
            self::assertEqualsCanonicalizing([$first, $second], $repo->findByFileNameList($first->getFileName().', '.$second->getFileName()));
            self::assertSame([$first], $repo->findByFileNameList($first->getFileName()));
            self::assertSame([], $repo->findByFileNameList('list-unknown-'.$suffix.'.png'));
        } finally {
            foreach ([$first, $second] as $media) {
                $em->remove($media);
            }

            $em->flush();
        }
    }

    public function testFindSharedFileNamesListsOnlyNamesSeveralMediaHold(): void
    {
        $repo = $this->getMediaRepository();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $suffix = uniqid();
        $shared = 'shared-'.$suffix.'.png';
        $medias = [
            $this->namedMedia($shared),
            $this->namedMedia($shared),
            $this->namedMedia('alone-'.$suffix.'.png'),
        ];
        $medias[0]->fileNameHistory = ['former-a-'.$suffix.'.png'];
        $medias[1]->fileNameHistory = ['former-b-'.$suffix.'.png'];
        foreach ($medias as $media) {
            $em->persist($media);
        }

        $em->flush();

        try {
            $names = $repo->findSharedFileNames();
            self::assertContains($shared, $names);
            self::assertNotContains('alone-'.$suffix.'.png', $names);
            $map = $repo->getFileNameToIdMap();
            foreach ([$medias[0], $medias[1]] as $media) {
                $former = $media->fileNameHistory[0];
                if ($media->id === $map[$shared]) {
                    self::assertSame($media->id, $map[$former]);
                } else {
                    self::assertArrayNotHasKey($former, $map);
                }
            }
        } finally {
            foreach ($medias as $media) {
                $em->remove($media);
            }

            $em->flush();
        }
    }

    public function testFindOneBySearchMatchesFileName(): void
    {
        $repo = $this->getMediaRepository();

        $result = $repo->findOneBySearch('1.jpg');

        self::assertNotNull($result);
        self::assertStringContainsString('1.jpg', $result->getFileName());
    }

    public function testFindOneBySearchMatchesAlt(): void
    {
        $repo = $this->getMediaRepository();

        $result = $repo->findOneBySearch('Demo 1');

        self::assertNotNull($result);
        self::assertStringContainsString('Demo', $result->getAlt());
    }

    public function testFindOneBySearchMatchesPartialFileName(): void
    {
        $repo = $this->getMediaRepository();

        $result = $repo->findOneBySearch('piedweb-logo');

        self::assertNotNull($result);
        self::assertSame('piedweb-logo.png', $result->getFileName());
    }

    public function testFindOneBySearchReturnsNullForNoMatch(): void
    {
        $repo = $this->getMediaRepository();

        $result = $repo->findOneBySearch('zzz_nonexistent_file_xyz');

        self::assertNull($result);
    }

    public function testFindOneBySearchFileNamePriorityOverAlt(): void
    {
        $repo = $this->getMediaRepository();

        // 'logo' appears in fileName 'piedweb-logo.png' and 'logo.svg'
        // The method should return a result matching via fileName first
        $result = $repo->findOneBySearch('logo');

        self::assertNotNull($result);
        self::assertStringContainsString('logo', $result->getFileName());
    }

    public function testFindOneByFileNameUsesLightIndex(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $repo = $em->getRepository(Media::class);

        $em->clear();
        $repo->resetFileNameIndexLight();

        $media = $repo->findOneByFileName('1.jpg');
        self::assertNotNull($media);
        self::assertSame('1.jpg', $media->getFileName());

        // Second call is served from the in-process index.
        self::assertSame($media, $repo->findOneByFileName('1.jpg'));

        // Unknown filename returns null (before and after warmup).
        self::assertNull($repo->findOneByFileName('zzz_nonexistent_file_xyz.jpg'));
    }

    public function testFindOneByFileNameOrHistoryFallsBackToHistory(): void
    {
        self::bootKernel();
        self::getContainer()->set(BackgroundTaskDispatcherInterface::class, self::createStub(BackgroundTaskDispatcherInterface::class));
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $repo = $em->getRepository(Media::class);

        $source = $repo->findOneByFileName('1.jpg');
        self::assertNotNull($source);
        $originalFileName = $source->getFileName();
        $renamedFileName = 'renamed-for-history-test.jpg';

        $source->setFileName($renamedFileName);
        self::assertContains($originalFileName, $source->fileNameHistory);
        $em->flush();

        try {
            // Exact match on current filename works.
            $byCurrent = $repo->findOneByFileNameOrHistory($renamedFileName);
            self::assertNotNull($byCurrent);
            self::assertSame($source->id, $byCurrent->id);

            // History fallback resolves the old filename to the same entity.
            $byHistory = $repo->findOneByFileNameOrHistory($originalFileName);
            self::assertNotNull($byHistory);
            self::assertSame($source->id, $byHistory->id);

            // Unknown filename returns null.
            self::assertNull($repo->findOneByFileNameOrHistory('nope-history.jpg'));
        } finally {
            $source->setFileName($originalFileName);
            $source->fileNameHistory = [];
            $em->flush();
        }
    }

    public function testLookupStillResolvesAfterOnClear(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $repo = $em->getRepository(Media::class);

        self::assertNotNull($repo->findOneByFileName('1.jpg'));

        $em->clear();
        // The index survives a clear (it holds scalars), and the ids it carries
        // still resolve against a cleared entity manager.
        self::assertNotNull($repo->findOneByFileName('1.jpg'));
    }

    public function testPersistentCacheHitAcrossInstances(): void
    {
        self::bootKernel();
        self::getContainer()->get('doctrine.orm.default_entity_manager');
        $registry = self::getContainer()->get(ManagerRegistry::class);
        $cache = new ArrayAdapter();

        // First repo: cold cache pool. Warms the index and writes it to the pool.
        $repoA = new MediaRepository($registry, $cache, debug: false);
        self::assertNotNull($repoA->findOneByFileName('1.jpg'));

        $versionItem = $cache->getItem(MediaRepository::VERSION_CACHE_KEY);
        $versionValue = $versionItem->isHit() ? $versionItem->get() : 0;
        $version = \is_int($versionValue) ? $versionValue : 0;
        self::assertTrue($cache->hasItem(MediaRepository::INDEX_CACHE_KEY_PREFIX.$version));

        // Second repo: fresh in-process state, warm cache pool.
        // Reads the index back from the shared pool and still resolves filenames.
        $repoB = new MediaRepository($registry, $cache, debug: false);
        $media = $repoB->findOneByFileName('1.jpg');
        self::assertNotNull($media);
        self::assertSame('1.jpg', $media->getFileName());
    }

    /**
     * The index survives a clear, so the version counter is what keeps a
     * long-lived worker honest about writes made by another process.
     */
    public function testOnClearRechecksVersion(): void
    {
        self::bootKernel();
        self::getContainer()->get('doctrine.orm.default_entity_manager');
        $registry = self::getContainer()->get(ManagerRegistry::class);
        $cache = new ArrayAdapter();

        $repo = new MediaRepository($registry, $cache, debug: false);
        $media = $repo->findOneByFileName('1.jpg'); // warms the index at version 0
        self::assertNotNull($media);

        // Another process writes a media: it publishes an index at the next
        // version and bumps the shared counter. Nothing resets us in-process.
        $indexItem = $cache->getItem(MediaRepository::INDEX_CACHE_KEY_PREFIX.'1');
        $indexItem->set(['current' => ['written-elsewhere.jpg' => $media->id], 'history' => []]);

        $cache->save($indexItem);

        $versionItem = $cache->getItem(MediaRepository::VERSION_CACHE_KEY);
        $versionItem->set(1);

        $cache->save($versionItem);

        $repo->onClear();

        self::assertNotNull(
            $repo->findOneByFileName('written-elsewhere.jpg'),
            'onClear must re-check the version, so a write from another process is picked up',
        );
    }

    public function testWarmIndexRechecksVersionWithoutClearingTheEntityManager(): void
    {
        self::bootKernel();
        $registry = self::getContainer()->get(ManagerRegistry::class);
        $cache = new ArrayAdapter();
        $repo = new MediaRepository($registry, $cache, debug: false);
        $media = $repo->findOneByFileName('1.jpg');
        self::assertNotNull($media);
        $id = $media->id;
        self::assertIsInt($id);
        self::assertSame($id, $repo->getFileNameToIdMap()['1.jpg']);
        self::assertNull($repo->findOneByFileNameOrHistory('not-in-history.jpg'));

        $index = $cache->getItem(MediaRepository::INDEX_CACHE_KEY_PREFIX.'1');
        $index->set([
            'current' => ['external-rename.jpg' => $id],
            'history' => [$id => ['1.jpg', 'external-history.jpg']],
        ]);
        $cache->save($index);
        $cache->save($cache->getItem(MediaRepository::VERSION_CACHE_KEY)->set(1));

        self::assertSame($id, $repo->findOneByFileName('external-rename.jpg')?->id);
        self::assertSame($id, $repo->findOneByFileNameOrHistory('external-history.jpg')?->id);
        self::assertSame([
            '1.jpg' => $id,
            'external-history.jpg' => $id,
            'external-rename.jpg' => $id,
        ], $repo->getFileNameToIdMap());
    }

    public function testFileNameMapReusesTheCurrentNamesWhenThereIsNoHistory(): void
    {
        self::bootKernel();
        $registry = self::getContainer()->get(ManagerRegistry::class);
        $current = [];
        for ($id = 1; $id <= 4096; ++$id) {
            $current['media-'.$id.'.jpg'] = $id;
        }

        $cache = new ArrayAdapter();
        $cache->save($cache->getItem(MediaRepository::INDEX_CACHE_KEY_PREFIX.'0')->set(['current' => $current, 'history' => []]));
        $repo = new MediaRepository($registry, $cache, debug: false);
        $repo->warmupFileNameIndexLight();

        $before = memory_get_usage();
        $map = $repo->getFileNameToIdMap();
        $allocated = memory_get_usage() - $before;

        self::assertSame($current, $map);
        self::assertLessThan(4096, $allocated, 'The map should share the warmed current names via copy-on-write.');
    }

    public function testHistoricalLookupKeepsFirstMatchAndRebuildsAfterVersionChange(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $registry = self::getContainer()->get(ManagerRegistry::class);
        $first = $em->getRepository(Media::class)->findOneByFileName('1.jpg');
        $second = $em->getRepository(Media::class)->findOneByFileName('piedweb-logo.png');
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertIsInt($first->id);
        self::assertIsInt($second->id);

        $cache = new ArrayAdapter();
        $index = $cache->getItem(MediaRepository::INDEX_CACHE_KEY_PREFIX.'0');
        $index->set([
            'current' => ['first.jpg' => $first->id, 'second.jpg' => $second->id],
            // A duplicate current name can replace its owner later in the query.
            // Historical collisions still follow the order of the current names.
            'history' => [$second->id => ['former.jpg', 'first.jpg'], $first->id => ['former.jpg']],
        ]);
        $cache->save($index);

        $repo = new MediaRepository($registry, $cache, debug: false);
        self::assertSame($first->id, $repo->findOneByFileNameOrHistory('former.jpg')?->id);
        self::assertSame($first->id, $repo->findOneByFileNameOrHistory('former.jpg')->id);

        self::assertSame($first->id, $repo->findOneByFileNameOrHistory('first.jpg')?->id);
        self::assertSame($first->id, $repo->getFileNameToIdMap()['first.jpg']);
        self::assertSame($second->id, $repo->getFileNameToIdMap()['former.jpg']);

        $nextIndex = $cache->getItem(MediaRepository::INDEX_CACHE_KEY_PREFIX.'1');
        $nextIndex->set([
            'current' => ['second.jpg' => $second->id],
            'history' => [$second->id => ['former.jpg']],
        ]);
        $cache->save($nextIndex);
        $version = $cache->getItem(MediaRepository::VERSION_CACHE_KEY);
        $version->set(1);

        $cache->save($version);

        $repo->onClear();
        self::assertSame($second->id, $repo->findOneByFileNameOrHistory('former.jpg')?->id);
    }

    /**
     * The point of keeping the index across a clear: an unchanged version must
     * not cost a rebuild. Guards the pw:static win, which no other test would
     * notice disappearing.
     */
    public function testOnClearReusesIndexWhenVersionUnchanged(): void
    {
        self::bootKernel();
        self::getContainer()->get('doctrine.orm.default_entity_manager');
        $registry = self::getContainer()->get(ManagerRegistry::class);
        $cache = new ArrayAdapter();

        $repo = new MediaRepository($registry, $cache, debug: false);
        self::assertNotNull($repo->findOneByFileName('1.jpg')); // warms at version 0

        // Poison the pool at the version already in use: only a rebuild — the
        // thing this must avoid — would read it back.
        $indexItem = $cache->getItem(MediaRepository::INDEX_CACHE_KEY_PREFIX.'0');
        $indexItem->set(['current' => ['rebuilt-marker.jpg' => 1], 'history' => []]);

        $cache->save($indexItem);

        $repo->onClear();

        self::assertNull(
            $repo->findOneByFileName('rebuilt-marker.jpg'),
            'onClear must keep the index when the version is unchanged, not requery',
        );
        self::assertNotNull($repo->findOneByFileName('1.jpg'));
    }

    public function testSelfHealsStaleIndexId(): void
    {
        self::bootKernel();
        self::getContainer()->get('doctrine.orm.default_entity_manager');
        $registry = self::getContainer()->get(ManagerRegistry::class);
        $cache = new ArrayAdapter();

        // Poison the persisted index so '1.jpg' maps to an id that does not exist
        // in the DB — what a worker reads when media changed out of band (bulk
        // import, DB restore) without bumping the version counter. version=0 since
        // no version item is set, so this is the key warmup() will read.
        $indexItem = $cache->getItem(MediaRepository::INDEX_CACHE_KEY_PREFIX.'0');
        $indexItem->set(['current' => ['1.jpg' => 999999], 'history' => []]);

        $cache->save($indexItem);

        $repo = new MediaRepository($registry, $cache, debug: false);

        // Without self-healing this returns null and rendering throws
        // "Internal - Can't handle the value submitted". It must rebuild and resolve.
        $media = $repo->findOneByFileName('1.jpg');
        self::assertNotNull($media, 'stale cached index id must self-heal via a rebuild');
        self::assertSame('1.jpg', $media->getFileName());

        // A fresh instance reads the still-poisoned cache (the heal is in-process,
        // not written back) — findOneByFileNameOrHistory must self-heal too.
        $repoFresh = new MediaRepository($registry, $cache, debug: false);
        $viaHistory = $repoFresh->findOneByFileNameOrHistory('1.jpg');
        self::assertNotNull($viaHistory);
        self::assertSame('1.jpg', $viaHistory->getFileName());
    }

    public function testDoctrineListenerBumpsVersionOnWrite(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $cache = self::getContainer()->get('cache.pushword_media');
        $repo = $em->getRepository(Media::class);

        // Read version before any write.
        $before = $cache->getItem(MediaRepository::VERSION_CACHE_KEY);
        $versionBefore = $before->isHit() ? $before->get() : 0;
        $versionBefore = \is_int($versionBefore) ? $versionBefore : 0;

        // Warm the in-process index so we can later verify it was reset.
        self::assertNotNull($repo->findOneByFileName('1.jpg'));
        self::assertTrue($repo->isWarmedLight());

        // Create a physical file so MediaHashListener can compute its sha1.
        $testFileName = '_cache-invalidation-test.jpg';
        /** @var string $mediaDir */
        $mediaDir = self::getContainer()->getParameter('pw.media_dir');
        $testFilePath = \rtrim($mediaDir, '/').'/'.$testFileName;
        if (! file_exists($testFilePath)) {
            file_put_contents($testFilePath, 'test');
        }

        // Write a new Media via Doctrine — postPersist listener fires on flush.
        $media = new Media();
        $media->setProjectDir(self::getContainer()->getParameter('kernel.project_dir'))
            ->setStoreIn($mediaDir)
            ->setFileName($testFileName)
            ->setMimeType('image/jpeg')
            ->size = 1;
        $em->persist($media);
        $em->flush();

        try {
            $after = $cache->getItem(MediaRepository::VERSION_CACHE_KEY);
            $versionAfter = $after->isHit() ? $after->get() : 0;
            $versionAfter = \is_int($versionAfter) ? $versionAfter : 0;
            self::assertGreaterThan($versionBefore, $versionAfter, 'postPersist must bump pw.media.version');

            // In-process light index must have been reset by the listener.
            self::assertFalse($repo->isWarmedLight(), 'Listener must reset in-process index after persist');

            // Next lookup rebuilds and sees the newly persisted media.
            self::assertNotNull($repo->findOneByFileName($testFileName));
        } finally {
            $em->remove($media);
            $em->flush();
            if (file_exists($testFilePath)) {
                unlink($testFilePath);
            }
        }
    }

    public function testBumpVersionInvalidatesPersistentCache(): void
    {
        self::bootKernel();
        $registry = self::getContainer()->get(ManagerRegistry::class);
        $cache = new ArrayAdapter();

        $repoA = new MediaRepository($registry, $cache, debug: false);
        self::assertNotNull($repoA->findOneByFileName('1.jpg'));

        $readVersion = static function () use ($cache): int {
            $value = $cache->getItem(MediaRepository::VERSION_CACHE_KEY)->get();

            return \is_int($value) ? $value : 0;
        };

        $versionBefore = $readVersion();
        $repoA->bumpVersion();
        $versionAfter = $readVersion();
        self::assertSame($versionBefore + 1, $versionAfter);

        // New repo sees the bumped version → cache miss on the old key → rebuilds.
        $repoB = new MediaRepository($registry, $cache, debug: false);
        self::assertNotNull($repoB->findOneByFileName('1.jpg'));
        self::assertTrue($cache->hasItem(MediaRepository::INDEX_CACHE_KEY_PREFIX.$versionAfter));
    }

    private function namedMedia(string $fileName): Media
    {
        $media = new Media();
        $media->setFileName($fileName);
        $media->setAlt(uniqid('alt-'));
        $media->setMimeType('image/png');
        $media->setHash(sha1(uniqid($fileName), true));

        return $media;
    }

    private function getMediaRepository(): MediaRepository
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        return $em->getRepository(Media::class);
    }

    public function getMediaToTestDuplicate(): Media
    {
        return new Media()->setProjectDir(self::getContainer()->getParameter('kernel.project_dir'))
            ->setStoreIn(self::getContainer()->getParameter('pw.media_dir'))
            ->setMimeType('image/jpeg')
            ->setSize(2)
            ->setDimensions([1000, 1000])
            ->setFileName('1.jpg')
            ->setAlt('Demo 1')
            ->setHash();
    }
}
