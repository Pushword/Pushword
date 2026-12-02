<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Cache\CacheItemPoolInterface;
use Pushword\Core\DependencyInjection\PushwordCoreExtension;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class DoctrineQueryCacheTest extends KernelTestCase
{
    private const array DOCTRINE_QUERY_CACHE_CONFIG = [
        'orm' => ['query_cache_driver' => ['type' => 'pool', 'pool' => 'cache.pushword_doctrine_query']],
    ];

    private const array FRAMEWORK_QUERY_CACHE_CONFIG = [
        'cache' => ['pools' => ['cache.pushword_doctrine_query' => ['adapter' => 'cache.adapter.filesystem', 'default_lifetime' => 86400]]],
    ];

    #[Group('integration')]
    public function testQueryPlansPersistAcrossKernels(): void
    {
        self::bootKernel(['debug' => false]);
        $firstCache = $this->queryCache();
        self::assertInstanceOf(FilesystemAdapter::class, $firstCache);
        $key = 'pw_query_cache_test_'.bin2hex(random_bytes(6));
        $item = $firstCache->getItem($key);
        self::assertTrue($firstCache->save($item->set('compiled plan')));
        self::ensureKernelShutdown();

        self::bootKernel(['debug' => false]);
        $secondCache = $this->queryCache();

        try {
            self::assertSame('compiled plan', $secondCache->getItem($key)->get());
        } finally {
            $firstCache->deleteItem($key);
        }
    }

    #[Group('integration')]
    public function testReusingTheQueryPlanUsesCurrentRowsAndHost(): void
    {
        self::bootKernel(['debug' => false]);
        $container = self::getContainer();
        $em = $container->get('doctrine.orm.default_entity_manager');
        $repository = $container->get(PageRepository::class);
        $home = $repository->getPage('homepage', 'localhost.dev');
        self::assertInstanceOf(Page::class, $home);
        $otherHome = $repository->getPage('homepage', 'admin-block-editor.test');
        self::assertInstanceOf(Page::class, $otherHome);
        self::assertSame('admin-block-editor.test', $otherHome->host);
        self::assertNotSame($home->id, $otherHome->id);

        $metadata = $em->getClassMetadata(Page::class);
        $connection = $em->getConnection();
        $connection->beginTransaction();

        try {
            $connection->update($metadata->getTableName(), [$metadata->getColumnName('h1') => 'Updated query-plan title'], ['id' => $home->id]);
            $em->clear();
            self::assertSame('Updated query-plan title', $repository->getPage('homepage', 'localhost.dev')?->h1);
            self::assertSame($otherHome->h1, $repository->getPage('homepage', 'admin-block-editor.test')?->h1);
        } finally {
            $connection->rollBack();
            $em->clear();
        }
    }

    public function testDefaultsToTheDeploymentCacheWithoutAnExplicitDoctrineOverride(): void
    {
        $config = ['orm' => ['auto_mapping' => true]];
        $container = $this->prependCoreConfiguration($config, false);
        $doctrineConfigs = $container->getExtensionConfig('doctrine');
        self::assertSame(self::DOCTRINE_QUERY_CACHE_CONFIG, $doctrineConfigs[0]);
        self::assertSame($config, end($doctrineConfigs));
        self::assertContains(self::FRAMEWORK_QUERY_CACHE_CONFIG, $container->getExtensionConfig('framework'));
    }

    /** @param array<string, mixed> $orm */
    #[DataProvider('customDoctrineCacheConfigurations')]
    public function testExistingDoctrineCacheSettingsTakePrecedence(array $orm, bool $debug): void
    {
        $config = ['orm' => $orm];
        $container = $this->prependCoreConfiguration($config, $debug);
        $doctrineConfigs = $container->getExtensionConfig('doctrine');
        self::assertSame($config, end($doctrineConfigs));
        self::assertNotContains(self::DOCTRINE_QUERY_CACHE_CONFIG, $doctrineConfigs);
        self::assertNotContains(self::FRAMEWORK_QUERY_CACHE_CONFIG, $container->getExtensionConfig('framework'));
    }

    /** @return iterable<array{array<string, mixed>, bool}> */
    public static function customDoctrineCacheConfigurations(): iterable
    {
        yield [[], true];
        yield [['query_cache_driver' => null], false];
        yield [['query_cache_driver' => ['type' => 'pool']], false];
        yield [['query_cache_driver' => ['type' => 'pool', 'pool' => 'cache.custom']], false];
        yield [['default_entity_manager' => 'custom'], false];
        yield [['entity_managers' => ['custom' => ['query_cache_driver' => 'pool']]], false];
        yield [['entity_manager' => [['name' => 'custom']]], false];
    }

    /** @param array<string, mixed> $config */
    private function prependCoreConfiguration(array $config, bool $debug): ContainerBuilder
    {
        $container = new ContainerBuilder(new ParameterBag(['kernel.debug' => $debug]));
        foreach (self::createKernel()->registerBundles() as $bundle) {
            $extension = $bundle->getContainerExtension();
            if (null !== $extension) {
                $container->registerExtension($extension);
            }
        }

        $container->prependExtensionConfig('doctrine', $config);
        new PushwordCoreExtension()->prepend($container);

        return $container;
    }

    private function queryCache(): CacheItemPoolInterface
    {
        $cache = self::getContainer()->get('doctrine.orm.default_entity_manager')->getConfiguration()->getQueryCache();
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);

        return $cache;
    }
}
