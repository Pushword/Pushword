<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('rate_limiter', [
        'newsletter_subscribe' => [
            'policy' => 'sliding_window',
            'limit' => 10,
            'interval' => '1 hour',
            'lock_factory' => 'lock.factory',
        ],
        'newsletter_inbox' => [
            'policy' => 'sliding_window',
            'limit' => 10,
            'interval' => '1 hour',
            'lock_factory' => 'lock.factory',
        ],
    ]);
};
