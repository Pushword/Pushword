<?php

declare(strict_types=1);

namespace Pushword\Api;

use Override;
use Pushword\Api\Routing\AdminRoutes;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

class PushwordApiBundle extends Bundle
{
    #[Override]
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new AdminRoutes());
    }
}
