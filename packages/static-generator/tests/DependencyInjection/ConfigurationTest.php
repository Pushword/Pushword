<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Site\SiteRegistry;
use Pushword\StaticGenerator\DependencyInjection\Configuration;
use Pushword\StaticGenerator\Generator\CaddyfileGenerator;
use Pushword\StaticGenerator\Generator\ErrorPageGenerator;
use Pushword\StaticGenerator\Generator\HtaccessGenerator;
use Pushword\StaticGenerator\Generator\HtmlMinification;
use Pushword\StaticGenerator\Generator\HtmlPublisher;
use Pushword\StaticGenerator\Generator\PageGenerator;
use Pushword\StaticGenerator\Generator\PagesGenerator;
use Pushword\StaticGenerator\Generator\RobotsGenerator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

#[Group('integration')]
final class ConfigurationTest extends KernelTestCase
{
    public function testWorkerLimitConfiguration(): void
    {
        $tree = new Configuration()->getConfigTreeBuilder()->buildTree();
        $defaults = $tree->finalize($tree->normalize([]));
        self::assertIsArray($defaults);
        self::assertSame(0, $defaults['static_max_workers']);
        $configured = $tree->finalize($tree->normalize(['static_max_workers' => 4]));
        self::assertIsArray($configured);
        self::assertSame(4, $configured['static_max_workers']);
        self::assertContains('static_max_workers', Configuration::DEFAULT_APP_FALLBACK);

        $this->expectException(InvalidConfigurationException::class);
        $tree->finalize($tree->normalize(['static_max_workers' => -1]));
    }

    public function testNativeMinificationIsSharedAndDisabledByDefault(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $minifier = $container->get(HtmlMinification::class);
        self::assertSame($minifier, $container->get(PageGenerator::class)->htmlMinification);
        self::assertSame($minifier, $container->get(PagesGenerator::class)->htmlMinification);
        self::assertSame($container->get(HtmlPublisher::class), $container->get(PagesGenerator::class)->htmlPublisher);
        self::assertSame($minifier, $container->get(ErrorPageGenerator::class)->htmlMinification);
    }

    #[TestWith([-1])]
    #[TestWith([12])]
    public function testBrotliQualityConfiguration(int $invalid): void
    {
        $tree = new Configuration()->getConfigTreeBuilder()->buildTree();
        $defaults = $tree->finalize($tree->normalize([]));
        self::assertIsArray($defaults);
        self::assertSame(7, $defaults['static_brotli_quality']);
        foreach ([0, 10, 11] as $quality) {
            $configured = $tree->finalize($tree->normalize(['static_brotli_quality' => $quality]));
            self::assertIsArray($configured);
            self::assertSame($quality, $configured['static_brotli_quality']);
        }

        $this->expectException(InvalidConfigurationException::class);
        $tree->finalize($tree->normalize(['static_brotli_quality' => $invalid]));
    }

    public function testBrotliQualityIsResolvedPerSite(): void
    {
        self::bootKernel();
        $apps = self::getContainer()->get(SiteRegistry::class);
        $app = $apps->get('localhost.dev');
        self::assertSame(7, $app->get('static_brotli_quality'));
        $app->setCustomProperty('static_brotli_quality', 10);
        self::assertSame(10, Configuration::brotliQuality($app));
        self::assertSame(7, Configuration::brotliQuality($apps->get('pushword.piedweb.com')));
    }

    public function testSqliteMmapIsOptIn(): void
    {
        $tree = new Configuration()->getConfigTreeBuilder()->buildTree();
        $defaults = $tree->finalize($tree->normalize([]));
        self::assertIsArray($defaults);
        self::assertFalse($defaults['sqlite_mmap']);
        $configured = $tree->finalize($tree->normalize(['sqlite_mmap' => true]));
        self::assertIsArray($configured);
        self::assertTrue($configured['sqlite_mmap']);
        self::assertNotContains('sqlite_mmap', Configuration::DEFAULT_APP_FALLBACK);
    }

    public function testNativeMinifierConfiguration(): void
    {
        $tree = new Configuration()->getConfigTreeBuilder()->buildTree();
        $defaults = $tree->finalize($tree->normalize([]));
        self::assertIsArray($defaults);
        self::assertNull($defaults['native_html_minifier']);
        $config = $tree->finalize($tree->normalize([
            'native_html_minifier' => '/opt/pushword/html-minifier',
            'native_html_minifier_timeout' => 0.5,
        ]));
        self::assertIsArray($config);
        self::assertSame('/opt/pushword/html-minifier', $config['native_html_minifier']);
        self::assertSame(0.5, $config['native_html_minifier_timeout']);
        self::assertNotContains('native_html_minifier', Configuration::DEFAULT_APP_FALLBACK);
        $this->expectException(InvalidConfigurationException::class);
        $tree->finalize($tree->normalize(['native_html_minifier_timeout' => 0]));
    }

    public function testConf(): void
    {
        self::bootKernel();

        $apps = self::getContainer()->get(SiteRegistry::class);

        self::assertSame(Configuration::DEFAULT_ASSETS, $apps->get()->get('static_assets'));
        self::assertSame(0, $apps->get()->get('static_max_workers'));
        // BC: static_copy still works
        self::assertSame(Configuration::DEFAULT_ASSETS, $apps->get()->get('static_copy'));
    }

    public function testCacheDefaults(): void
    {
        $config = new Configuration();
        $tree = $config->getConfigTreeBuilder()->buildTree();
        /** @var array{static_html_max_age: int, static_html_stale_while_revalidate: int} $finalized */
        $finalized = $tree->finalize($tree->normalize([]));

        self::assertSame(10800, $finalized['static_html_max_age']);
        self::assertSame(3600, $finalized['static_html_stale_while_revalidate']);
    }

    public function testCacheCanBeOverridden(): void
    {
        $config = new Configuration();
        $tree = $config->getConfigTreeBuilder()->buildTree();
        /** @var array{static_html_max_age: int, static_html_stale_while_revalidate: int} $finalized */
        $finalized = $tree->finalize($tree->normalize([
            'static_html_max_age' => 86400,
            'static_html_stale_while_revalidate' => 0,
        ]));

        self::assertSame(86400, $finalized['static_html_max_age']);
        self::assertSame(0, $finalized['static_html_stale_while_revalidate']);
    }

    public function testStaticSymlinkAcceptsBool(): void
    {
        $config = new Configuration();
        $tree = $config->getConfigTreeBuilder()->buildTree();
        $normalized = $tree->normalize(['static_symlink' => true]);
        /** @var array{static_symlink: mixed} $finalized */
        $finalized = $tree->finalize($normalized);

        self::assertTrue($finalized['static_symlink']);
    }

    public function testStaticSymlinkAcceptsArray(): void
    {
        $config = new Configuration();
        $tree = $config->getConfigTreeBuilder()->buildTree();
        $normalized = $tree->normalize(['static_symlink' => ['media']]);
        /** @var array{static_symlink: mixed} $finalized */
        $finalized = $tree->finalize($normalized);

        self::assertSame(['media'], $finalized['static_symlink']);
    }

    public function testStaticSymlinkRejectsInvalidArray(): void
    {
        $config = new Configuration();
        $tree = $config->getConfigTreeBuilder()->buildTree();

        $this->expectException(InvalidConfigurationException::class);
        $normalized = $tree->normalize(['static_symlink' => ['invalid']]);
        $tree->finalize($normalized);
    }

    public function testCacheModeDefaultsToNone(): void
    {
        $config = new Configuration();
        $tree = $config->getConfigTreeBuilder()->buildTree();
        /** @var array{cache: string} $finalized */
        $finalized = $tree->finalize($tree->normalize([]));

        self::assertSame('none', $finalized['cache']);
    }

    public function testCacheModeAcceptsStatic(): void
    {
        $config = new Configuration();
        $tree = $config->getConfigTreeBuilder()->buildTree();
        /** @var array{cache: string} $finalized */
        $finalized = $tree->finalize($tree->normalize(['cache' => 'static']));

        self::assertSame('static', $finalized['cache']);
    }

    public function testCacheModeRejectsInvalidValue(): void
    {
        $config = new Configuration();
        $tree = $config->getConfigTreeBuilder()->buildTree();

        $this->expectException(InvalidConfigurationException::class);
        $normalized = $tree->normalize(['cache' => 'invalid']);
        $tree->finalize($normalized);
    }

    public function testDefaultGeneratorCacheContainsOnlyPageRelatedGenerators(): void
    {
        self::assertContains(PagesGenerator::class, Configuration::DEFAULT_GENERATOR_CACHE);
        self::assertNotContains(HtaccessGenerator::class, Configuration::DEFAULT_GENERATOR_CACHE);
        self::assertNotContains(CaddyfileGenerator::class, Configuration::DEFAULT_GENERATOR_CACHE);
        self::assertNotContains(RobotsGenerator::class, Configuration::DEFAULT_GENERATOR_CACHE);
        // PHP renders the error page with its 404 status; a cached 404.html would answer 200.
        self::assertNotContains(ErrorPageGenerator::class, Configuration::DEFAULT_GENERATOR_CACHE);
    }
}
