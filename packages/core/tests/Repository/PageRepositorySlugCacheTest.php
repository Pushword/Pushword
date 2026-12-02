<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Repository;

use ArrayIterator;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Entity\Page;
use Pushword\Core\PropertySchema\PagePropertySchemaRegistry;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Template\TemplateResolver;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PageRepositorySlugCacheTest extends TestCase
{
    public function testWarmupKeepsDirectRedirectsAndResolvesTheFirstUnshadowedAlias(): void
    {
        $host = 'example.test';
        $metadata = new ClassMetadata(Page::class);
        $metadata->setPrimaryTable(['name' => 'page']);
        foreach (['slug', 'host', 'mainContent', 'redirectFrom'] as $field) {
            $metadata->mapField(['fieldName' => $field, 'type' => 'string']);
        }

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('iterateAssociative')->with(self::anything(), [$host])->willReturn(new ArrayIterator([
            ['slug' => 'first', 'redirect_from' => '{"alias":"308","legacy":"old-format","second":301}', 'redirect_content' => null],
            ['slug' => 'second', 'redirect_from' => '{"alias":302}', 'redirect_content' => null],
            ['slug' => 'moved', 'redirect_from' => null, 'redirect_content' => 'Location: /first 307'],
        ]));
        $manager = self::createStub(EntityManagerInterface::class);
        $manager->method('getClassMetadata')->willReturn($metadata);
        $manager->method('getConnection')->willReturn($connection);
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);
        $sites = new SiteRegistry([], new TemplateResolver(new Environment(new ArrayLoader()), new ArrayAdapter()), new ParameterBag());
        $repo = new PageRepository($registry, new PagePropertySchemaRegistry($sites, []));

        $repo->warmupSlugCacheLight($host);

        self::assertTrue($repo->hasSlug('first', $host));
        self::assertSame(['url' => '/first', 'code' => 307], $repo->getRedirectFor('moved', $host));
        self::assertSame(['url' => '/first', 'code' => 308], $repo->getRedirectFor('alias', $host));
        self::assertSame(['url' => '/first', 'code' => 301], $repo->getRedirectFor('legacy', $host));
        self::assertNull($repo->getRedirectFor('second', $host));
    }
}
