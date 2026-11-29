<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Scheduler\SchedulerBundle;

return static function (ContainerConfigurator $container): void {
    if (class_exists(SchedulerBundle::class)) {
        $container->extension('scheduler', ['use_messenger_routing' => false]);
    }
};
