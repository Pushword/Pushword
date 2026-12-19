<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\Generator;

use Doctrine\ORM\EntityManagerInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Pushword\StaticGenerator\Generator\Compressor;
use Pushword\StaticGenerator\Generator\PageGenerator;
use Pushword\StaticGenerator\Generator\RobotsGenerator;
use Pushword\StaticGenerator\GeneratorBag;
use Pushword\StaticGenerator\StaticAppGenerator;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class RobotsGeneratorTest extends KernelTestCase
{
    /** @return iterable<string, array{string, string, string, string}> */
    public static function feedHomepages(): iterable
    {
        yield 'localized homepage only' => ['homepage', 'localhost.dev', 'en', '/en'];
        yield 'localized and canonical homepages' => ['kitchen-sink', 'localhost.dev', 'en', '/en'];
        yield 'legacy homepage with no host' => ['homepage', '', 'homepage', '/'];
    }

    #[DataProvider('feedHomepages')]
    public function testExportsMainFeedWhenLiveRouteCanResolveTheHomepage(string $originalSlug, string $host, string $slug, string $channelPath): void
    {
        $container = self::getContainer();
        $repository = $container->get(PageRepository::class);
        $id = $repository->getPage($originalSlug, 'localhost.dev')?->id;
        self::assertIsInt($id);
        $updateHomepage = $container->get(EntityManagerInterface::class)->createQuery(
            'UPDATE '.Page::class.' p SET p.host = :host, p.slug = :slug WHERE p.id = :id',
        )->setParameter('id', $id);

        $staticDir = sys_get_temp_dir().'/pushword-robots-test-'.uniqid();
        $generator = $container->get(GeneratorBag::class)->get(RobotsGenerator::class);
        self::assertInstanceOf(RobotsGenerator::class, $generator);
        $generator->setStaticAppGenerator($container->get(StaticAppGenerator::class));
        $generator->setStaticDirOverride($staticDir);

        try {
            $updateHomepage->setParameter('host', $host)->setParameter('slug', $slug)->execute();
            $generator->generate('localhost.dev');

            $feed = $staticDir.'/feed.xml';
            self::assertFileExists($feed);
            $content = (string) file_get_contents($feed);
            self::assertStringContainsString('<link>https://localhost.dev'.$channelPath.'</link>', $content);
            self::assertStringContainsString('href="https://localhost.dev/feed.xml"', $content);
        } finally {
            $updateHomepage->setParameter('host', 'localhost.dev')->setParameter('slug', $originalSlug)->execute();
            new Filesystem()->remove($staticDir);
        }
    }

    public function testFinishesSitemapAndFeedCompressionBeforeReturning(): void
    {
        self::bootKernel();
        $staticDir = sys_get_temp_dir().'/pushword-robots-test-'.uniqid();
        $container = self::getContainer();
        $generator = $container->get(GeneratorBag::class)->get(RobotsGenerator::class);
        self::assertInstanceOf(RobotsGenerator::class, $generator);
        $generator->setStaticAppGenerator($container->get(StaticAppGenerator::class));
        $generator->setStaticDirOverride($staticDir);

        $compressor = new class([]) extends Compressor {
            /** @var list<string> */
            private array $pending = [];

            #[Override]
            public function compressFile(string $filePath, ?string $previousFilePath = null): void
            {
                $this->pending[] = $filePath;
            }

            #[Override]
            public function waitForCompressionToFinish(): void
            {
                foreach ($this->pending as $filePath) {
                    file_put_contents($filePath.'.zst', 'compressed XML');
                }

                $this->pending = [];
            }
        };
        new ReflectionProperty(PageGenerator::class, 'compressor')->setValue($generator, $compressor);

        try {
            $generator->generate('localhost.dev');

            self::assertSame('compressed XML', file_get_contents($staticDir.'/sitemap.xml.zst'));
            self::assertSame('compressed XML', file_get_contents($staticDir.'/feed.xml.zst'));
        } finally {
            $compressor->waitForCompressionToFinish();
            new Filesystem()->remove($staticDir);
        }
    }
}
