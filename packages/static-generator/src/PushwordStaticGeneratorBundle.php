<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator;

use Override;
use Pushword\StaticGenerator\DependencyInjection\Compiler\PageResetterPass;
use Pushword\StaticGenerator\DependencyInjection\StaticGeneratorExtension;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

class PushwordStaticGeneratorBundle extends Bundle
{
    #[Override]
    public function getContainerExtension(): ?ExtensionInterface
    {
        $this->extension ??= new StaticGeneratorExtension();

        return false === $this->extension ? null : $this->extension;
    }

    #[Override]
    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new PageResetterPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, PageResetterPass::PRIORITY);
    }
}
