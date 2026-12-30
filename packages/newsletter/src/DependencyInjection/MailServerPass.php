<?php

declare(strict_types=1);

namespace Pushword\Newsletter\DependencyInjection;

use Pushword\Newsletter\Service\MailServer;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** Hands {@see MailServer} the transport the framework sends newsletters with: the first one configured. */
final class MailServerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (! $container->hasDefinition('mailer.transports')) {
            return;
        }

        $transports = $container->getDefinition('mailer.transports')->getArgument(0);

        if (\is_array($transports) && [] !== $transports) {
            $container->getDefinition(MailServer::class)->setArgument('$dsn', reset($transports));
        }
    }
}
