<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\DependencyInjection;

use InvalidArgumentException;
use Pushword\Core\Site\SiteConfig;
use Pushword\StaticGenerator\Generator\CaddyfileGenerator;
use Pushword\StaticGenerator\Generator\CNAMEGenerator;
use Pushword\StaticGenerator\Generator\CompressionAlgorithm;
use Pushword\StaticGenerator\Generator\CopierGenerator;
use Pushword\StaticGenerator\Generator\ErrorPageGenerator;
use Pushword\StaticGenerator\Generator\GeneratorInterface;
use Pushword\StaticGenerator\Generator\HtaccessGenerator;
use Pushword\StaticGenerator\Generator\MediaGenerator;
use Pushword\StaticGenerator\Generator\PagesCompressor;
use Pushword\StaticGenerator\Generator\PagesGenerator;
use Pushword\StaticGenerator\Generator\RedirectionHtmlGenerator;
use Pushword\StaticGenerator\Generator\RobotsGenerator;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    final public const array DEFAULT_APP_FALLBACK = [
        'static_generators',
        'static_max_workers',
        'static_brotli_quality',
        'static_symlink',
        'static_dir',
        'static_assets',
        'static_assets_clean',
        'static_copy',
        'static_html_max_age',
        'static_html_stale_while_revalidate',
        'cache',
    ];

    /**
     * Generators used in `cache: static` mode — we only want HTML + media, nothing web-server-global.
     * No ErrorPageGenerator: PHP stays behind the cache and renders the error page itself,
     * with its 404 status, where a cached 404.html would answer /404 with a 200.
     *
     * @var array<class-string<GeneratorInterface>>
     */
    final public const array DEFAULT_GENERATOR_CACHE = [
        PagesGenerator::class,
        MediaGenerator::class,
        PagesCompressor::class,
    ];

    /**
     * The default generator covers Apache/Litespeed and FrankenPHP/Caddy.
     *
     * @var array<class-string<GeneratorInterface>>
     */
    final public const array DEFAULT_GENERATOR = [
        PagesGenerator::class,
        RobotsGenerator::class,
        ErrorPageGenerator::class,
        CopierGenerator::class,
        MediaGenerator::class,
        HtaccessGenerator::class,
        CaddyfileGenerator::class,
        PagesCompressor::class,
    ];

    /**
     * @var array<class-string<GeneratorInterface>>
     */
    final public const array DEFAULT_GENERATOR_APACHE = [
        PagesGenerator::class,
        RobotsGenerator::class,
        ErrorPageGenerator::class,
        CopierGenerator::class,
        MediaGenerator::class,
        HtaccessGenerator::class,
        PagesCompressor::class,
    ];

    /**
     * @var array<class-string<GeneratorInterface>>
     */
    final public const array DEFAULT_GENERATOR_GITHUB = [
        PagesGenerator::class,
        RobotsGenerator::class,
        ErrorPageGenerator::class,
        CopierGenerator::class,
        MediaGenerator::class,
        RedirectionHtmlGenerator::class,
        CNAMEGenerator::class,
    ];

    /**
     * @var array<class-string<GeneratorInterface>>
     */
    final public const array DEFAULT_GENERATOR_FRANKENPHP = [
        PagesGenerator::class,
        RobotsGenerator::class,
        ErrorPageGenerator::class,
        CopierGenerator::class,
        MediaGenerator::class,
        CaddyfileGenerator::class,
        PagesCompressor::class,
    ];

    /**
     * @var string[]
     */
    final public const array DEFAULT_ASSETS = ['assets', 'bundles'];

    public static function brotliQuality(SiteConfig $app): int
    {
        $quality = $app->get('static_brotli_quality') ?? CompressionAlgorithm::BROTLI_QUALITY;
        if (! \is_int($quality) || $quality < 0 || $quality > 11) {
            throw new InvalidArgumentException('static_brotli_quality must be an integer from 0 to 11.');
        }

        return $quality;
    }

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('static_generator');
        $treeBuilder->getRootNode()->children()
            ->integerNode('static_max_workers')
                ->info('Maximum parallel page workers, including --workers. Zero keeps CPU and memory based auto-detection.')
                ->min(0)
                ->defaultValue(0)
            ->end()
            ->integerNode('static_brotli_quality')
                ->info('Brotli compression quality for static HTML and XML sidecars.')
                ->min(0)
                ->max(11)
                ->defaultValue(CompressionAlgorithm::BROTLI_QUALITY)
            ->end()
            ->booleanNode('sqlite_mmap')
                ->info('Map up to 256 MiB of the local SQLite database on Linux static render connections.')
                ->defaultFalse()
            ->end()
            ->stringNode('native_html_minifier')
                ->info('Optional trusted executable path. Null keeps PHP HTML minification; never resolved from site content.')
                ->defaultNull()
            ->end()
            ->floatNode('native_html_minifier_timeout')
                ->info('Maximum seconds per native HTML request, including IPC. Failure falls back to PHP.')
                ->min(0.001)
                ->defaultValue(5.0)
            ->end()
            ->variableNode('app_fallback_properties')->defaultValue(self::DEFAULT_APP_FALLBACK)->cannotBeEmpty()->end()
            ->variableNode('static_symlink')
                ->info("true/false for all, or array of ['media', 'assets'] to symlink selectively. GitHub pages forces copy.")
                ->defaultTrue()
                ->validate()
                    ->ifTrue(static function (mixed $v): bool {
                        if (\is_bool($v)) {
                            return false;
                        }

                        if (\is_array($v)) {
                            /** @var array<string> $v */
                            return [] !== array_diff($v, ['media', 'assets']);
                        }

                        return true;
                    })
                    ->thenInvalid('static_symlink must be a bool or an array containing only "media" and/or "assets".')
                ->end()
            ->end()
            ->variableNode('static_generators')
                ->defaultValue(self::DEFAULT_GENERATOR)
                ->validate()
                    ->ifInArray(['apache'])->then(static fn (): array => self::DEFAULT_GENERATOR_APACHE)
                    ->ifInArray(['github'])->then(static fn (): array => self::DEFAULT_GENERATOR_GITHUB)
                    ->ifInArray(['frankenphp'])->then(static fn (): array => self::DEFAULT_GENERATOR_FRANKENPHP)
                ->end()
            ->end()

            ->scalarNode('static_dir')
                ->defaultValue('%kernel.project_dir%/static/{main_host}')
                ->info('If null or empty, static dir will be %kernel.project_dir%/static/{main_host}/.')
            ->end()
            ->variableNode('static_assets')
                ->info('file or folder in your public dir to copy in static')
                ->defaultValue(self::DEFAULT_ASSETS)
            ->end()
            ->booleanNode('static_assets_clean')
                ->info('Remove stale files in static assets dir before copying (useful with Vite hashed filenames)')
                ->defaultFalse()
            ->end()
            ->variableNode('static_copy')
                ->info('Deprecated: use static_assets instead')
                ->defaultValue(self::DEFAULT_ASSETS)
            ->end()
            ->integerNode('static_html_max_age')
                ->info('Cache TTL for HTML pages in seconds (default: 10800 = 3 hours)')
                ->defaultValue(10800)
            ->end()
            ->integerNode('static_html_stale_while_revalidate')
                ->info('stale-while-revalidate TTL in seconds, 0 to disable (default: 3600 = 1 hour)')
                ->defaultValue(3600)
            ->end()
            ->enumNode('cache')
                ->info('Page cache mode: "none" (default) or "static" (pre-render pages to public/cache/{host}/ served by Caddy/Apache without booting PHP)')
                ->values(['none', 'static'])
                ->defaultValue('none')
            ->end()
        ->end();

        return $treeBuilder;
    }
}
