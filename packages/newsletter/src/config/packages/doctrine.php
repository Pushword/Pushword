<?php

declare(strict_types=1);

use Pushword\Newsletter\Doctrine\AutomationRevisionJsonType;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('doctrine', [
        'dbal' => ['types' => [AutomationRevisionJsonType::NAME => AutomationRevisionJsonType::class]],
        'orm' => [
            'mappings' => [
                'PushwordNewsletterBundle' => [
                    'type' => 'attribute',
                    'dir' => 'Entity',
                ],
            ],
        ],
    ]);
};
