<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Sync;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\FlatFileSync;
use Pushword\Flat\Sync\SyncStateManager;
use Pushword\Snippet\Entity\Snippet;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

#[Group('integration')]
final class SnippetSyncTest extends KernelTestCase
{
    private string $snippetsDir;

    private EntityManagerInterface $em;

    private FlatFileSync $sync;

    private string $slug;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->sync = $container->get(FlatFileSync::class);
        $this->snippetsDir = $container->get(FlatFileContentDirFinder::class)->get('localhost.dev').'/pw-snippets';
        $this->slug = 'sync-test-'.uniqid();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->snippetsDir.'/'.$this->slug.'.md');

        $snippet = $this->em->getRepository(Snippet::class)->findOneBy(['slug' => $this->slug]);
        if ($snippet instanceof Snippet) {
            $this->em->remove($snippet);
            $this->em->flush();
        }

        parent::tearDown();
    }

    public function testExportWritesMarkdownWithFrontMatter(): void
    {
        $snippet = new Snippet();
        $snippet->host = 'localhost.dev';
        $snippet->slug = $this->slug;
        $snippet->name = 'Sync Test';
        $snippet->setTags('alpha beta');
        $snippet->content = '# Hello flat sync';

        $this->em->persist($snippet);
        $this->em->flush();

        $this->sync->export('localhost.dev', entity: 'snippet');

        $path = $this->snippetsDir.'/'.$this->slug.'.md';
        self::assertFileExists($path);

        $written = (string) file_get_contents($path);
        self::assertStringContainsString('name: ', $written);
        self::assertStringContainsString('Sync Test', $written);
        self::assertStringContainsString('alpha', $written);
        self::assertStringContainsString('# Hello flat sync', $written);
    }

    public function testImportDeletesSnippetWhoseFileWasRemoved(): void
    {
        // A: present as a file, must survive the import.
        new Filesystem()->dumpFile($this->snippetsDir.'/'.$this->slug.'.md', "---\nname: Keep\n---\nkeep\n");
        $this->sync->import('localhost.dev', entity: 'snippet');

        // B: in the database only (its file was removed), must be deleted.
        $orphanSlug = $this->createSnippetWithoutFile();
        $this->sync->export('localhost.dev', entity: 'snippet');
        unlink($this->snippetsDir.'/'.$orphanSlug.'.md');

        $this->sync->import('localhost.dev', entity: 'snippet');

        $repo = $this->em->getRepository(Snippet::class);
        self::assertNull($repo->findOneBy(['slug' => $orphanSlug]), 'snippet with no file should be deleted');
        self::assertInstanceOf(Snippet::class, $repo->findOneBy(['slug' => $this->slug]), 'snippet with a file should be kept');
    }

    /** No file mirrors it yet: nobody removed it, even if another file was edited meanwhile. */
    public function testASnippetCreatedSinceTheLastSyncSurvivesAnImport(): void
    {
        $stateManager = self::getContainer()->get(SyncStateManager::class);
        new ReflectionMethod($stateManager, 'saveState')->invoke($stateManager, ['snippet' => time() - 1], 'localhost.dev');
        $slug = $this->createSnippetWithoutFile();
        $removedSlug = $this->createSnippetWithoutFile(prefix: 'zz-file-removed-', createdAt: new DateTime('-1 day'));
        new Filesystem()->dumpFile($this->snippetsDir.'/'.$this->slug.'.md', "---\nname: Edited\n---\nedited\n");

        $this->sync->import('localhost.dev', entity: 'snippet');

        $repository = $this->em->getRepository(Snippet::class);
        $snippet = $repository->findOneBy(['slug' => $slug]);
        self::assertInstanceOf(Snippet::class, $snippet);
        self::assertFileExists($this->snippetsDir.'/'.$slug.'.md');
        self::assertNull($repository->findOneBy(['slug' => $removedSlug]));

        unlink($this->snippetsDir.'/'.$slug.'.md');
        $this->em->remove($snippet);
        $this->em->flush();
    }

    /** Dated later than its snippet, the file would be imported by every sync. */
    public function testAnExportedFileTakesTheDateOfItsSnippetAndIsNotWrittenAgain(): void
    {
        $slug = $this->createSnippetWithoutFile(createdAt: new DateTime('-1 day'));
        $path = $this->snippetsDir.'/'.$slug.'.md';
        $snippet = $this->em->getRepository(Snippet::class)->findOneBy(['slug' => $slug]);
        self::assertInstanceOf(Snippet::class, $snippet);

        try {
            $this->sync->export('localhost.dev', entity: 'snippet');
            clearstatcache();
            self::assertSame($snippet->updatedAt?->getTimestamp(), filemtime($path));

            touch($path, 1_000_000_000);
            $this->sync->export('localhost.dev', entity: 'snippet');
            clearstatcache();
            self::assertSame(1_000_000_000, filemtime($path));
        } finally {
            new Filesystem()->remove($path);
            $this->em->remove($snippet);
            $this->em->flush();
        }
    }

    private function createSnippetWithoutFile(string $host = 'localhost.dev', string $prefix = 'without-file-', ?DateTime $createdAt = null): string
    {
        $snippet = new Snippet();
        $snippet->host = $host;
        $snippet->slug = $prefix.uniqid();
        $snippet->createdAt = $createdAt;
        $snippet->updatedAt = $createdAt;
        $snippet->name = 'Without file';
        $snippet->content = 'only in the database';

        $this->em->persist($snippet);
        $this->em->flush();

        return $snippet->slug;
    }

    public function testImportCreatesAndUpdatesSnippetFromFile(): void
    {
        new Filesystem()->dumpFile(
            $this->snippetsDir.'/'.$this->slug.'.md',
            "---\nname: 'Imported snippet'\ntags:\n  - news\n---\n\nImported **body**\n",
        );

        $this->sync->import('localhost.dev', entity: 'snippet');

        $snippet = $this->em->getRepository(Snippet::class)->findOneBy(['slug' => $this->slug]);
        self::assertInstanceOf(Snippet::class, $snippet);
        self::assertSame('Imported snippet', $snippet->name);
        self::assertSame(['news'], $snippet->getTagList());
        self::assertStringContainsString('Imported **body**', $snippet->content);
    }

    public function testExportWritesGlobalSnippetToBaseSnippetsDir(): void
    {
        $globalDir = self::getContainer()->get(FlatFileContentDirFinder::class)->getBaseDir().'/pw-snippets';

        $globalSlug = 'global-export-'.uniqid();
        $snippet = new Snippet();
        $snippet->host = ''; // "All hosts"
        $snippet->slug = $globalSlug;
        $snippet->name = 'Global Export';
        $snippet->content = '# Global body';

        $this->em->persist($snippet);
        $this->em->flush();

        $path = $globalDir.'/'.$globalSlug.'.md';

        try {
            // localhost.dev is the default app's primary host, so the global pass runs.
            $this->sync->export('localhost.dev', entity: 'snippet');

            self::assertFileExists($path, 'a global snippet must be exported outside any host folder');
            self::assertStringContainsString('# Global body', (string) file_get_contents($path));
        } finally {
            new Filesystem()->remove($path);
            $this->em->remove($snippet);
            $this->em->flush();
        }
    }

    public function testImportCreatesGlobalSnippetFromBaseSnippetsDir(): void
    {
        $globalDir = self::getContainer()->get(FlatFileContentDirFinder::class)->getBaseDir().'/pw-snippets';

        $globalSlug = 'global-import-'.uniqid();
        $path = $globalDir.'/'.$globalSlug.'.md';
        new Filesystem()->dumpFile($path, "---\nname: Global Import\n---\n\nglobal content\n");

        try {
            $this->sync->import('localhost.dev', entity: 'snippet');

            $snippet = $this->em->getRepository(Snippet::class)->findOneBy(['slug' => $globalSlug]);
            self::assertInstanceOf(Snippet::class, $snippet);
            self::assertSame('', $snippet->host, 'a snippet under the base snippets dir is global (host = "")');
            self::assertSame('Global Import', $snippet->name);
        } finally {
            new Filesystem()->remove($path);
            $snippet = $this->em->getRepository(Snippet::class)->findOneBy(['slug' => $globalSlug]);
            if ($snippet instanceof Snippet) {
                $this->em->remove($snippet);
                $this->em->flush();
            }
        }
    }

    public function testGlobalSnippetsAreNotTouchedByNonPrimaryHostPass(): void
    {
        $globalDir = self::getContainer()->get(FlatFileContentDirFinder::class)->getBaseDir().'/pw-snippets';

        $globalSlug = 'global-guard-'.uniqid();
        $snippet = new Snippet();
        $snippet->host = ''; // "All hosts"
        $snippet->slug = $globalSlug;
        $snippet->name = 'Global Guard';
        $snippet->content = 'global';

        $this->em->persist($snippet);
        $this->em->flush();

        $path = $globalDir.'/'.$globalSlug.'.md';

        try {
            // pushword.piedweb.com is NOT the default app's primary host, so the
            // global directory must be left untouched (synced once, on the primary pass).
            $this->sync->export('pushword.piedweb.com', entity: 'snippet');

            self::assertFileDoesNotExist($path, 'a non-primary host pass must not export global snippets');
        } finally {
            new Filesystem()->remove($path);
            $this->em->remove($snippet);
            $this->em->flush();
        }
    }

    public function testImportDeletesGlobalSnippetWhoseFileWasRemoved(): void
    {
        $globalDir = self::getContainer()->get(FlatFileContentDirFinder::class)->getBaseDir().'/pw-snippets';

        // A: present as a global file, must survive the import.
        $keepSlug = 'global-keep-'.uniqid();
        $keepPath = $globalDir.'/'.$keepSlug.'.md';
        new Filesystem()->dumpFile($keepPath, "---\nname: Keep\n---\nkeep\n");

        $this->sync->import('localhost.dev', entity: 'snippet');

        // B: a global snippet in the database only (its file was removed), must be deleted.
        $orphanSlug = $this->createSnippetWithoutFile(host: '');
        $this->sync->export('localhost.dev', entity: 'snippet');
        unlink($globalDir.'/'.$orphanSlug.'.md');

        try {
            $this->sync->import('localhost.dev', entity: 'snippet');

            $repo = $this->em->getRepository(Snippet::class);
            self::assertNull($repo->findOneBy(['slug' => $orphanSlug, 'host' => '']), 'global snippet with no file should be deleted');
            self::assertInstanceOf(Snippet::class, $repo->findOneBy(['slug' => $keepSlug, 'host' => '']), 'global snippet with a file should be kept');
        } finally {
            new Filesystem()->remove($keepPath);
            foreach ([$keepSlug, $orphanSlug] as $slug) {
                $found = $this->em->getRepository(Snippet::class)->findOneBy(['slug' => $slug]);
                if ($found instanceof Snippet) {
                    $this->em->remove($found);
                }
            }

            $this->em->flush();
        }
    }
}
