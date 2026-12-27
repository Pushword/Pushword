<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\DependencyInjection;

use LogicException;
use PHPUnit\Framework\TestCase;
use Pushword\StaticGenerator\DependencyInjection\Compiler\PageResetterPass;
use stdClass;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class PageResetterPassTest extends TestCase
{
    public function testTheTwinResetsEverythingButDoctrine(): void
    {
        $services = ['doctrine' => new Reference('doctrine'), 'twig' => new Reference('twig')];
        $container = new ContainerBuilder();
        $container->register('services_resetter', stdClass::class)
            ->setArguments([new IteratorArgument($services), ['twig' => ['reset']]]);

        new PageResetterPass()->process($container);

        $twin = $container->getDefinition(PageResetterPass::SERVICE);
        self::assertTrue($twin->isPublic());
        self::assertEquals(new IteratorArgument(['twig' => new Reference('twig')]), $twin->getArgument(0));
        self::assertSame(['twig' => ['reset']], $twin->getArgument(1));
        self::assertEquals(new IteratorArgument($services), $container->getDefinition('services_resetter')->getArgument(0));
    }

    public function testAnUnexpectedResetterFailsTheBuild(): void
    {
        $container = new ContainerBuilder();
        $container->register('services_resetter', stdClass::class)->setArguments([[]]);

        $this->expectException(LogicException::class);
        new PageResetterPass()->process($container);
    }
}
