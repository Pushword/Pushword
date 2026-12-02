<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Command;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\MediaUsage;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\MediaUsageRepository;

use function Safe\json_decode;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('integration')]
final class MediaUsageRebuildCommandTest extends KernelTestCase
{
    private const string HOST = 'localhost.dev';

    private const string SLUG = 'media-usage-rebuild-fixture';

    private EntityManagerInterface $entityManager;

    private MediaUsageRepository $mediaUsageRepository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->mediaUsageRepository = self::getContainer()->get(MediaUsageRepository::class);
        $this->removeFixturePage();
    }

    protected function tearDown(): void
    {
        $this->removeFixturePage();
        $this->executeRebuild(['--format' => 'agent']);
        parent::tearDown();
    }

    public function testItRebuildsWhatWasWipedBehindTheListenerBack(): void
    {
        $pageId = (int) $this->persistPage()->id;

        // The shape the command exists for: rows gone without a page write to notice.
        $this->mediaUsageRepository->deleteAll();
        self::assertSame([], $this->mediaUsageRepository->findMediaIdsForPage($pageId));

        $commandTester = $this->executeRebuild(['--format' => 'text']);

        self::assertSame(0, $commandTester->getStatusCode());
        self::assertStringContainsString('page(s) scanned', $commandTester->getDisplay());
        self::assertStringContainsString('referenced by no page', $commandTester->getDisplay());

        self::assertSame(
            [MediaUsage::SOURCE_CONTENT],
            $this->mediaUsageRepository->findSourcesByPageForMedia($this->getMediaId('1.jpg'))[$pageId] ?? [],
        );
    }

    public function testItEmitsOneJsonDocumentForAnAgent(): void
    {
        $this->persistPage();

        $commandTester = $this->executeRebuild(['--format' => 'agent']);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(trim($commandTester->getDisplay()), true);

        self::assertSame('pw:media:usage:rebuild', $decoded['tool']);
        self::assertSame('done', $decoded['result']);
        self::assertSame($this->entityManager->getRepository(Page::class)->count([]), $decoded['pages']);
        self::assertGreaterThan(0, $decoded['usages']);
        self::assertArrayHasKey('media_not_referenced_by_a_page', $decoded);
    }

    #[Group('sqlite')]
    public function testItKeepsThePreviousIndexWhenAWriteFails(): void
    {
        $pageId = (int) $this->persistPage(['rebuild-probe'])->id;
        $mediaId = $this->getMediaId('1.jpg');
        self::assertSame([$mediaId], $this->mediaUsageRepository->findMediaIdsForPage($pageId));

        $connection = $this->entityManager->getConnection();
        $connection->update('page', ['main_content' => 'No more references'], ['id' => $pageId]);
        $connection->executeStatement(
            'CREATE TRIGGER reject_media_page_tags BEFORE UPDATE OF page_tags ON media
             WHEN OLD.id = '.$mediaId."
             BEGIN SELECT RAISE(ABORT, 'fixture media tag write failure'); END",
        );

        try {
            $this->executeRebuild(['--format' => 'agent']);
            self::fail('The failed write must be reported.');
        } catch (DriverException $driverException) {
            self::assertStringContainsString('fixture media tag write failure', $driverException->getMessage());
        } finally {
            $connection->executeStatement('DROP TRIGGER reject_media_page_tags');
        }

        self::assertSame([$mediaId], $this->mediaUsageRepository->findMediaIdsForPage($pageId));
    }

    /** @param array<string, mixed> $options */
    private function executeRebuild(array $options): CommandTester
    {
        $application = new Application(self::$kernel); // @phpstan-ignore-line
        $commandTester = new CommandTester($application->find('pw:media:usage:rebuild'));
        $commandTester->execute($options);

        return $commandTester;
    }

    /** @param list<string> $tags */
    private function persistPage(array $tags = []): Page
    {
        $page = new Page();
        $page->slug = self::SLUG;
        $page->host = self::HOST;
        $page->h1 = 'Media usage rebuild fixture';
        $page->mainContent = 'Look ![](/media/default/1.jpg)';
        $page->setTags($tags);

        $this->entityManager->persist($page);
        $this->entityManager->flush();

        return $page;
    }

    private function getMediaId(string $fileName): int
    {
        $media = $this->entityManager->getRepository(Media::class)->findOneBy(['fileName' => $fileName]);
        self::assertInstanceOf(Media::class, $media, 'The fixtures are expected to hold '.$fileName);

        return (int) $media->id;
    }

    private function removeFixturePage(): void
    {
        $page = $this->entityManager->getRepository(Page::class)
            ->findOneBy(['slug' => self::SLUG, 'host' => self::HOST]);

        if (null !== $page) {
            $this->entityManager->remove($page);
            $this->entityManager->flush();
        }
    }
}
