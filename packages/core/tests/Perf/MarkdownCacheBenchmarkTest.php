<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Perf;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Cache\CompressedCacheMarshaller;
use Pushword\Core\Component\EntityFilter\Filter\Markdown;
use Pushword\Core\Content\ContentPipelineFactory;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\LinkProvider;
use Pushword\Core\Service\Markdown\MarkdownParser;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Twig\MediaExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Twig\Environment;

/** Run with ./.scripts/test --benchmark MarkdownCacheBenchmarkTest. */
#[Group('benchmark')]
final class MarkdownCacheBenchmarkTest extends KernelTestCase
{
    public function testColdAndWarmPageBodies(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $filesystem = new Filesystem();
        $directory = sys_get_temp_dir().'/pushword-markdown-'.getmypid();
        $cache = new FilesystemAdapter('markdown', 2592000, $directory, new CompressedCacheMarshaller(new DefaultMarshaller()));
        $filter = new Markdown(new MarkdownParser(
            $container->get(LinkProvider::class),
            $container->get(MediaExtension::class),
            $container->get(SiteRegistry::class),
            $container->get(Environment::class),
            $cache,
        ));
        $page = new Page();
        $page->host = 'localhost.dev';
        $manager = $container->get(ContentPipelineFactory::class)->getLegacyManager($page);

        $bodies = [];
        for ($i = 1; $i <= 200; ++$i) {
            $sections = [];
            for ($j = 1; $j <= 8; ++$j) {
                $sections[] = "## Section $i.$j\n\nVisit the **next stop** on route $i.$j.\n\n- Stage $j\n- Destination $i";
            }

            $bodies[] = implode("\n\n", $sections);
        }

        try {
            $cache->clear();
            $digests = [];
            foreach (['cold', 'warm'] as $pass) {
                $hash = hash_init('sha256');
                memory_reset_peak_usage();
                $before = memory_get_usage();
                $start = hrtime(true);
                foreach ($bodies as $body) {
                    $html = $filter->apply($body, $page, $manager);
                    self::assertIsString($html);
                    self::assertSame(8, substr_count($html, '<h2>'));
                    hash_update($hash, $html);
                }

                $ms = (hrtime(true) - $start) / 1e6;
                $peak = memory_get_peak_usage() - $before;
                $digests[$pass] = hash_final($hash);
                $files = 0;
                $bytes = 0;
                foreach (new Finder()->files()->in($directory) as $file) {
                    ++$files;
                    $bytes += $file->getSize();
                }

                self::assertGreaterThan(0, $files);
                fwrite(\STDERR, sprintf(
                    "[BENCHMARK] Markdown %s: %d bodies, %.2f ms, %d peak heap bytes above start, %d files, %d payload bytes, SHA-256 %s\n",
                    $pass,
                    \count($bodies),
                    $ms,
                    $peak,
                    $files,
                    $bytes,
                    $digests[$pass],
                ));
            }

            self::assertSame($digests['cold'], $digests['warm']);
        } finally {
            $filesystem->remove($directory);
        }
    }
}
