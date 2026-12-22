<?php

declare(strict_types=1);

namespace Pushword\Version\DependencyInjection;

use Pushword\Core\DependencyInjection\ExtensionTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\HttpKernel\DependencyInjection\ConfigurableExtension;

final class PushwordVersionExtension extends ConfigurableExtension implements PrependExtensionInterface
{
    use ExtensionTrait {
        loadInternal as private loadDefaults;
    }

    protected string $configFolder = __DIR__.'/../config';

    /** @param mixed[] $mergedConfig */
    protected function loadInternal(array $mergedConfig, ContainerBuilder $container): void
    {
        $this->loadDefaults($mergedConfig, $container);
        // The shared loader splits a map into one parameter per key; class names must stay together.
        $tracking = $mergedConfig['tracking'] ?? [];
        $container->setParameter('pw.pushword_version.tracking', \is_array($tracking) ? $tracking : []);
    }
}
