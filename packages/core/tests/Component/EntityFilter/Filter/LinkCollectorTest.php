<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Component\EntityFilter\Filter;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Component\EntityFilter\Filter\LinkCollector;
use Pushword\Core\Component\EntityFilter\Manager;
use Pushword\Core\Component\EntityFilter\ManagerPool;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Service\LinkCollectorService;
use Pushword\Core\Tests\Perf\QueryCountingTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('integration')]
final class LinkCollectorTest extends KernelTestCase
{
    use QueryCountingTrait;

    protected function tearDown(): void
    {
        $this->stopCountingQueries();
        parent::tearDown();
    }

    public function testLoadsTheImagesOfTwigCallsInOneQuery(): void
    {
        $filter = $this->makeFilter(new LinkCollectorService());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $repository = self::getContainer()->get(MediaRepository::class);
        $names = ['collector-a.jpg', 'collector-b.webp', 'collector-prose.jpg'];
        $media = [];
        foreach ($names as $name) {
            $media[] = $item = new Media();
            $item->setProjectDir(self::getContainer()->getParameter('kernel.project_dir'));
            $item->setFileName($name)->setAlt($name)->setMimeType('image/jpeg')->setSize(1)->setHash(sha1($name, true));
            $entityManager->persist($item);
        }

        $entityManager->flush();
        $entityManager->clear();

        try {
            $page = $this->createPage();
            $manager = $this->getManager($page);
            $repository->findOneByFileName('collector-unknown.jpg'); // builds the name index
            $this->startCountingQueries($entityManager->getConnection());

            $content = "{{ gallery({'collector-a.jpg': 'A', '/media/collector-b.webp': 'B', 'missing.jpg': ''}) }} ![](/media/collector-prose.jpg)";
            self::assertSame(1, $this->countQueries(static fn (): mixed => $filter->apply($content, $page, $manager)));
            self::assertSame(0, $this->countQueries(static function () use ($repository): void {
                self::assertNotNull($repository->findOneByFileName('collector-a.jpg'));
                self::assertNotNull($repository->findOneByFileName('collector-b.webp'));
            }));
            self::assertSame(0, $this->countQueries(static fn (): mixed => $filter->apply($content, $page, $manager)), 'loaded media are not read again');
            self::assertSame(1, $this->countQueries(static fn () => $repository->findOneByFileName('collector-prose.jpg')), 'a Markdown image is left to its cached fragment');
        } finally {
            foreach ($media as $item) {
                $managed = $entityManager->find(Media::class, $item->id);
                self::assertNotNull($managed);
                $entityManager->remove($managed);
            }

            $entityManager->flush();
        }
    }

    public function testLoadsTheImagesOfTwigTagsWithoutAnyPrintStatement(): void
    {
        self::bootKernel();
        $repository = $this->createMock(MediaRepository::class);
        $repository->expects(self::once())->method('warmupByFileNames')->with(['tag-only.png']);
        $filter = new LinkCollector(new LinkCollectorService(), self::getContainer()->get(PageRepository::class), $repository);
        $page = $this->createPage();

        $filter->apply("{% set cover = 'tag-only.png' %} prose.jpg", $page, $this->getManager($page));
    }

    public function testCollectMarkdownLinks(): void
    {
        $service = new LinkCollectorService();
        $filter = $this->makeFilter($service);
        $page = $this->createPage();
        $manager = $this->getManager($page);

        $content = 'Check [our tours](/alps/hiking) and [more](/beach-trips)';
        $filter->apply($content, $page, $manager);

        self::assertTrue($service->isSlugRegistered('alps/hiking'));
        self::assertTrue($service->isSlugRegistered('beach-trips'));
    }

    public function testCollectHtmlHrefs(): void
    {
        $service = new LinkCollectorService();
        $filter = $this->makeFilter($service);
        $page = $this->createPage();
        $manager = $this->getManager($page);

        $content = '<a href="/products/item-1">Item</a> and <a href=\'/services\'>Services</a>';
        $filter->apply($content, $page, $manager);

        self::assertTrue($service->isSlugRegistered('products/item-1'));
        self::assertTrue($service->isSlugRegistered('services'));
    }

    public function testIgnoreExternalLinks(): void
    {
        $service = new LinkCollectorService();
        $filter = $this->makeFilter($service);
        $page = $this->createPage();
        $manager = $this->getManager($page);

        $content = '[External](https://example.com) and <a href="https://other.com">Other</a>';
        $filter->apply($content, $page, $manager);

        self::assertEmpty($service->getRegisteredSlugs());
    }

    public function testHandleAnchorsAndQueryStrings(): void
    {
        $service = new LinkCollectorService();
        $filter = $this->makeFilter($service);
        $page = $this->createPage();
        $manager = $this->getManager($page);

        $content = '[Link](/page#section) and <a href="/other?param=1">Other</a>';
        $filter->apply($content, $page, $manager);

        self::assertTrue($service->isSlugRegistered('page'));
        self::assertTrue($service->isSlugRegistered('other'));
    }

    public function testContentPassedThrough(): void
    {
        $service = new LinkCollectorService();
        $filter = $this->makeFilter($service);
        $page = $this->createPage();
        $manager = $this->getManager($page);

        $content = 'Original content [link](/page)';
        $result = $filter->apply($content, $page, $manager);

        self::assertSame($content, $result);
    }

    public function testCollectMarkdownLinksWithClosingParenthesis(): void
    {
        $service = new LinkCollectorService();
        $filter = $this->makeFilter($service);
        $page = $this->createPage();
        $manager = $this->getManager($page);

        $content = '[Simple link](/simple-page)';
        $filter->apply($content, $page, $manager);

        self::assertTrue($service->isSlugRegistered('simple-page'));
    }

    public function testCollectLinksWithUnderscores(): void
    {
        $service = new LinkCollectorService();
        $filter = $this->makeFilter($service);
        $page = $this->createPage();
        $manager = $this->getManager($page);

        $content = '[Link](/my_page_slug) and <a href="/another_page">Test</a>';
        $filter->apply($content, $page, $manager);

        self::assertTrue($service->isSlugRegistered('my_page_slug'));
        self::assertTrue($service->isSlugRegistered('another_page'));
    }

    public function testIgnoreRelativeLinks(): void
    {
        $service = new LinkCollectorService();
        $filter = $this->makeFilter($service);
        $page = $this->createPage();
        $manager = $this->getManager($page);

        $content = '[Relative](relative-page) and <a href="another-relative">Test</a>';
        $filter->apply($content, $page, $manager);

        self::assertEmpty($service->getRegisteredSlugs());
    }

    public function testTrailingSlashesAreNormalized(): void
    {
        $service = new LinkCollectorService();
        $filter = $this->makeFilter($service);
        $page = $this->createPage();
        $manager = $this->getManager($page);

        $content = '[Link](/page-with-slash/)';
        $filter->apply($content, $page, $manager);

        self::assertTrue($service->isSlugRegistered('page-with-slash'));
        self::assertFalse($service->isSlugRegistered('page-with-slash/'));
    }

    private function createPage(): Page
    {
        $page = new Page();
        $page->slug = 'test-page';
        $page->locale = 'en';
        $page->host = 'localhost';

        return $page;
    }

    private function makeFilter(LinkCollectorService $service): LinkCollector
    {
        self::bootKernel();

        /** @var PageRepository $pageRepository */
        $pageRepository = self::getContainer()->get(PageRepository::class);

        return new LinkCollector($service, $pageRepository, self::getContainer()->get(MediaRepository::class));
    }

    private function getManager(Page $page): Manager
    {
        self::bootKernel();

        return self::getContainer()->get(ManagerPool::class)->getManager($page);
    }
}
