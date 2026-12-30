<?php

declare(strict_types=1);

namespace Pushword\Newsletter;

use Override;
use Pushword\Newsletter\DependencyInjection\MailServerPass;
use Pushword\Newsletter\DependencyInjection\PushwordNewsletterExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

class PushwordNewsletterBundle extends Bundle
{
    #[Override]
    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new MailServerPass());
    }

    #[Override]
    public function getContainerExtension(): ?ExtensionInterface
    {
        $this->extension ??= new PushwordNewsletterExtension();

        return false === $this->extension ? null : $this->extension;
    }
}
