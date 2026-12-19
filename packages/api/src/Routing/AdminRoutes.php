<?php

declare(strict_types=1);

namespace Pushword\Api\Routing;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/** Process the final collection, including EasyAdmin routes and optional extensions. */
final class AdminRoutes implements CompilerPassInterface
{
    public const string ORIGINAL = '_pushword_admin_route';

    public function process(ContainerBuilder $container): void
    {
        $loader = $container->getDefinition('routing.loader');
        $processors = $loader->getArgument(3);
        if (\is_array($processors)) {
            $loader->replaceArgument(3, [...$processors, new Definition(self::class)]);
        }
    }

    public function __invoke(RouteCollection $routes): void
    {
        if (! $routes->get('pushword_api_docs') instanceof Route) {
            return;
        }

        foreach ($routes->all() as $name => $route) {
            $path = $route->getPath();
            if ('/admin' !== $path && ! str_starts_with($path, '/admin/')) {
                continue;
            }

            $action = clone $route;
            $action->setPath('/api'.$path);
            $action->setDefault(self::ORIGINAL, $name);
            $routes->add('pushword_api_admin_'.$name, $action, $routes->getPriority($name) ?? 0);
        }
    }
}
