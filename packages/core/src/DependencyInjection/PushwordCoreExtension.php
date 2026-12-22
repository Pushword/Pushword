<?php

declare(strict_types=1);

namespace Pushword\Core\DependencyInjection;

use LogicException;
use Override;
use Pushword\Core\Cache\CompressedCacheMarshaller;
use Pushword\Core\Entity\User;
use Pushword\Core\Repository\DQL\BinaryTextFunction;
use Pushword\Core\Repository\DQL\JsonArrayHasFunction;
use Pushword\Core\Repository\DQL\JsonExtractFunction;
use Pushword\Core\Repository\DQL\JsonNumberFunction;
use Pushword\Core\Repository\DQL\JsonScalarFunction;
use Pushword\Core\Repository\DQL\JsonTextFunction;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\DependencyInjection\ConfigurableExtension;

final class PushwordCoreExtension extends ConfigurableExtension implements PrependExtensionInterface
{
    use ExtensionTrait;

    private const int MARKDOWN_CACHE_LIFETIME = 2592000;

    private string $configFolder = __DIR__.'/../Resources/config';

    /**
     * @param array<mixed> $mergedConfig
     */
    protected function loadInternal(array $mergedConfig, ContainerBuilder $container): void
    {
        $this->setPathParameters($container);

        $configuration = $this->getConfiguration($mergedConfig, $container) ?? throw new LogicException(); // @phpstan-ignore-line

        new PushwordConfigFactory($container, $mergedConfig, $configuration)
            ->loadConfigToParams()
            ->loadApps();

        $this->loadService($container);
    }

    private function setPathParameters(ContainerBuilder $containerBuilder): void
    {
        if (file_exists($containerBuilder->getParameter('kernel.project_dir').'/vendor/pushword/pushword/packages/core')) {
            $containerBuilder->setParameter('pw.package_dir', '%kernel.project_dir%/vendor/pushword/pushword/packages');
            $containerBuilder->setParameter('vendor_dir', '%kernel.project_dir%/vendor');

            return;
        }

        if (file_exists($containerBuilder->getParameter('kernel.project_dir').'/vendor/pushword')) {
            // false !== strpos(__DIR__, '/vendor/')) {
            $containerBuilder->setParameter('pw.package_dir', '%kernel.project_dir%/vendor/pushword');
            $containerBuilder->setParameter('vendor_dir', '%kernel.project_dir%/vendor');

            return;
        }

        $projectDir = $containerBuilder->getParameter('kernel.project_dir');
        $containerBuilder->setParameter('vendor_dir', \dirname($projectDir, 2).'/vendor');
        $containerBuilder->setParameter('pw.package_dir', \dirname($projectDir));
    }

    #[Override]
    public function prepend(ContainerBuilder $container): void
    {
        $this->prependPackagesConfig($container);

        $this->registerResolveTargetEntities($container);
        $this->registerDqlFunctions($container);
        $this->registerMediaCachePool($container);
        $this->registerMarkdownCachePool($container);
        $this->registerDoctrineQueryCache($container);
    }

    private function registerMediaCachePool(ContainerBuilder $container): void
    {
        // Filename indexes and their invalidation counter must be shared by web
        // workers and CLI, even when cache.app uses a process-local adapter.
        $container->prependExtensionConfig('framework', [
            'cache' => [
                'pools' => [
                    'cache.pushword_media' => [
                        'adapter' => 'cache.adapter.filesystem',
                    ],
                ],
            ],
        ]);
    }

    /**
     * Dedicated filesystem pool for cached markdown→HTML fragments. Uses
     * filesystem (not cache.app, which is often APCu) so the cache persists
     * across CLI invocations — e.g. pw:page-scan — as well as web requests.
     * Fragments expire after 30 days and the pool opportunistically prunes itself
     * once a day, driven by normal reads and writes. They are keyed on a version
     * token that changes when the rendering inputs change.
     *
     * The backing directory lives NEXT TO kernel.cache_dir, not inside it:
     * cache:clear (and so every deploy) wipes the cache dir, and these
     * deterministic content-keyed fragments are exactly the cache that should
     * survive it. Renderer changes invalidate via MarkdownParser::CACHE_VERSION
     * and SplitContent::TOC_CACHE_VERSION; `cache:pool:clear
     * cache.pushword_markdown` still empties it by hand.
     */
    private function registerMarkdownCachePool(ContainerBuilder $container): void
    {
        // Mirrors the framework's abstract cache.adapter.filesystem definition,
        // directory aside. CachePoolPass seeds the namespace argument per pool.
        $container->register('pushword.cache.adapter.persistent_filesystem', FilesystemAdapter::class)
            ->setAbstract(true)
            ->setArguments([
                '',
                self::MARKDOWN_CACHE_LIFETIME,
                '%kernel.cache_dir%/../pushword-pools',
                new Reference(CompressedCacheMarshaller::class),
            ])
            ->addMethodCall('setLogger', [new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)])
            ->addTag('cache.pool', ['clearer' => 'cache.default_clearer', 'reset' => 'reset']);

        $container->prependExtensionConfig('framework', [
            'cache' => [
                'pools' => [
                    'cache.pushword_markdown' => [
                        'adapter' => 'pushword.cache.adapter.persistent_filesystem',
                        'default_lifetime' => self::MARKDOWN_CACHE_LIFETIME,
                    ],
                ],
            ],
        ]);
    }

    private function registerDoctrineQueryCache(ContainerBuilder $container): void
    {
        if ($container->getParameter('kernel.debug')) {
            return;
        }

        foreach ($container->getExtensionConfig('doctrine') as $config) {
            $orm = \is_array($config) ? $config['orm'] ?? null : null;
            if (\is_array($orm) && (\array_key_exists('query_cache_driver', $orm)
                || isset($orm['entity_managers']) || isset($orm['entity_manager'])
                || isset($orm['default_entity_manager']))) {
                return;
            }
        }

        // Doctrine's default query cache is request-local. Persist the compiled
        // DQL plans across requests and let runtime-generated query shapes expire.
        $pool = 'cache.pushword_doctrine_query';
        $container->prependExtensionConfig('framework', [
            'cache' => ['pools' => [$pool => ['adapter' => 'cache.adapter.filesystem', 'default_lifetime' => 86400]]],
        ]);
        $container->prependExtensionConfig('doctrine', [
            'orm' => ['query_cache_driver' => ['type' => 'pool', 'pool' => $pool]],
        ]);
    }

    private function registerDqlFunctions(ContainerBuilder $container): void
    {
        $container->prependExtensionConfig('doctrine', [
            'orm' => [
                'dql' => [
                    'string_functions' => [
                        'BINARY_TEXT' => BinaryTextFunction::class,
                        'JSON_EXTRACT' => JsonExtractFunction::class,
                        'JSON_SCALAR' => JsonScalarFunction::class,
                        'JSON_TEXT' => JsonTextFunction::class,
                    ],
                    'numeric_functions' => [
                        'JSON_ARRAY_HAS' => JsonArrayHasFunction::class,
                        'JSON_NUMBER' => JsonNumberFunction::class,
                    ],
                ],
            ],
        ]);
    }

    private function registerResolveTargetEntities(ContainerBuilder $container): void
    {
        $configs = $container->getExtensionConfig('pushword');
        $config = new Processor()->processConfiguration(new Configuration(), $configs);

        $resolveTargets = [];
        if (User::class !== $config['entity_user']) {
            $resolveTargets[User::class] = $config['entity_user'];
        }

        if ([] !== $resolveTargets) {
            $container->prependExtensionConfig('doctrine', [
                'orm' => [
                    'resolve_target_entities' => $resolveTargets,
                ],
            ]);
        }
    }

    #[Override]
    public function getAlias(): string
    {
        return 'pushword';
    }
}
