<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\DependencyInjection\Compiler;

use LogicException;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A twin of `services_resetter` that leaves Doctrine alone, for the pages of one batch.
 *
 * Menus and lists load the same pages for every page of a site: dropping the entities
 * in between made a build hydrate them again each time.
 */
final class PageResetterPass implements CompilerPassInterface
{
    public const string SERVICE = 'pushword.static.page_resetter';

    /** After Symfony's ResettableServicePass, which fills the original at -32. */
    public const int PRIORITY = -64;

    public function process(ContainerBuilder $container): void
    {
        $resetter = clone $container->findDefinition('services_resetter');
        $services = $resetter->getArgument(0);
        if (! $services instanceof IteratorArgument) {
            throw new LogicException('services_resetter no longer lists its services first.');
        }

        $container->setDefinition(self::SERVICE, $resetter)
            ->setArgument(0, new IteratorArgument(array_diff_key($services->getValues(), ['doctrine' => true])))
            ->setPublic(true);
    }
}
