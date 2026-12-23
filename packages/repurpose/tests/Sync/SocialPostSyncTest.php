<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Tests\Sync;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Repurpose\Entity\SocialPost;
use Pushword\Repurpose\Entity\SocialPostRevision;
use Pushword\Repurpose\Repository\SocialPostRepository;
use Pushword\Repurpose\Sync\SocialPostSync;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The decisive P3 test: a carousel round-trips through the flat sync — export to a
 * pretty, multi-line JSON file, import it back byte-for-byte, and get swept when
 * the file is deleted (flat is authoritative). This is unproven ground: no
 * existing test covers a nested structure through the flat sync.
 */
#[Group('integration')]
final class SocialPostSyncTest extends KernelTestCase
{
    private const string HOST = 'localhost.dev';

    private const string PAGE = 'demo/round-trip';

    private const string NETWORK = 'linkedin';

    private string $contentDir;

    private SocialPostSync $sync;

    private SocialPostRepository $repository;

    private EntityManagerInterface $em;

    /**
     * @return array<string, mixed>
     */
    private function spec(string $status = 'draft'): array
    {
        return [
            'page' => self::PAGE,
            'network' => self::NETWORK,
            'format' => 'linkedin-4-5',
            'status' => $status,
            'palette' => ['bg' => '#0b1120', 'text' => '#f8fafc', 'accent' => '#38bdf8'],
            'slides' => [
                ['layout' => 'bottom', 'title' => 'Slide one', 'image' => ['media' => '1.jpg', 'focusX' => 0.5, 'focusY' => 0.3, 'zoom' => 1.2]],
                ['layout' => 'center', 'title' => 'Slide two', 'paragraph' => 'A nested, several-levels-deep spec.'],
            ],
        ];
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->contentDir = sys_get_temp_dir().'/pw-social-sync-'.getmypid().'-'.abs(crc32(self::class));
        new Filesystem()->mkdir($this->contentDir);

        $siteConfig = $container->get(SiteRegistry::class)->switchSite(self::HOST)->get();
        $siteConfig->setCustomProperty('flat_content_dir', $this->contentDir);

        $finder = $container->get(FlatFileContentDirFinder::class);
        new ReflectionProperty(FlatFileContentDirFinder::class, 'contentDir')->setValue($finder, []);

        $this->sync = $container->get(SocialPostSync::class);
        $this->repository = $container->get(SocialPostRepository::class);
        $this->em = $container->get('doctrine.orm.default_entity_manager');

        // A clean slate for our key.
        $existing = $this->repository->findOneByKey(self::HOST, self::PAGE, self::NETWORK);
        if ($existing instanceof SocialPost) {
            $this->em->remove($existing);
            $this->em->flush();
        }
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->contentDir);
        parent::tearDown();
    }

    private function filePath(): string
    {
        return $this->contentDir.'/social-post/'.self::PAGE.'/'.self::NETWORK.'.json';
    }

    private function persist(SocialPost $post): void
    {
        $this->em->persist($post);
        $this->em->flush();
    }

    /** Run for every host after the page and media syncs, a flush compares all they loaded. */
    public function testAHostWithoutCarouselIsNotFlushed(): void
    {
        $host = 'admin-block-editor.test';
        self::assertSame([], $this->repository->findByHost($host));
        $listener = new class {
            public int $flushes = 0;

            public function preFlush(): void
            {
                ++$this->flushes;
            }
        };
        $this->em->getEventManager()->addEventListener(Events::preFlush, $listener);

        $this->sync->import($host);

        self::assertSame(0, $listener->flushes);
    }

    public function testExportWritesPrettyMultiLineJson(): void
    {
        $post = new SocialPost();
        $post->host = self::HOST;
        $post->spec = $this->spec();
        $this->persist($post);

        $this->sync->export(self::HOST);

        $file = $this->filePath();
        self::assertFileExists($file, 'a nested slug nests into its own folder');
        $content = (string) file_get_contents($file);

        // Pretty-printed: the deep spec stays multi-line and diffable, not one blob.
        self::assertGreaterThan(15, substr_count($content, "\n"));
        self::assertSame($this->spec(), json_decode($content, true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testExportRejectsPagePathOutsideSocialPostDirectory(): void
    {
        $post = new SocialPost();
        $post->host = self::HOST;
        $post->spec = [...$this->spec(), 'page' => '../../../outside'];
        $this->persist($post);

        try {
            $this->sync->export(self::HOST);
            self::fail('The escaping path should have been rejected.');
        } catch (InvalidArgumentException) {
            self::assertFileDoesNotExist($this->contentDir.'/outside.json');
        } finally {
            $this->em->remove($post);
            $this->em->flush();
        }
    }

    public function testImportUpdatesTheDatabaseFromTheFile(): void
    {
        $post = new SocialPost();
        $post->host = self::HOST;
        $post->spec = $this->spec('draft');
        $this->persist($post);
        $this->sync->export(self::HOST);

        // Edit the file, then import: the file is authoritative.
        new Filesystem()->dumpFile($this->filePath(), json_encode($this->spec('posted'), \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR));
        $this->sync->import(self::HOST);
        $this->em->clear();

        $reloaded = $this->repository->findOneByKey(self::HOST, self::PAGE, self::NETWORK);
        self::assertNotNull($reloaded);
        self::assertSame('posted', $reloaded->status);
        self::assertSame($this->spec(), $this->em->getRepository(SocialPostRevision::class)->findFor($reloaded, 1)?->spec);
    }

    /** The last carousel gone, its folder may go too: the rows still follow the files. */
    public function testDeletingTheFolderSweepsTheRows(): void
    {
        $post = new SocialPost();
        $post->host = self::HOST;
        $post->spec = $this->spec();
        $this->persist($post);
        self::assertDirectoryDoesNotExist($this->contentDir.'/social-post');

        $this->sync->import(self::HOST);

        self::assertNull($this->repository->findOneByKey(self::HOST, self::PAGE, self::NETWORK));
    }

    public function testDeletingTheFileSweepsTheRow(): void
    {
        $post = new SocialPost();
        $post->host = self::HOST;
        $post->spec = $this->spec();
        $this->persist($post);
        $this->sync->export(self::HOST);

        new Filesystem()->remove($this->filePath());
        $this->sync->import(self::HOST);
        $this->em->clear();

        self::assertNull(
            $this->repository->findOneByKey(self::HOST, self::PAGE, self::NETWORK),
            'a carousel whose file is gone is removed (flat is authoritative)',
        );
    }
}
