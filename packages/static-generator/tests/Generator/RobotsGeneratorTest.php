<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\Generator;

use Override;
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
