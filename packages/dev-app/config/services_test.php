<?php

declare(strict_types=1);

use Pushword\Core\Tests\Media\Policy\MediaPolicyFixture;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\EventDispatcher\ScopedEventDispatcher;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;

return static function (ContainerConfigurator $container): void {
    // Override per-app flat_content_dir for pushword.piedweb.com so tests
    // write to the tmp directory instead of the real packages/docs/content.
    $container->parameters()->set('pw.piedweb.flat_content_dir', '%env(PUSHWORD_TEST_FLAT_CONTENT_DIR)%');

    // The removal half of an app's media rules; the validation half is mapped in
    // packages/test/framework.yaml.
    $container->services()->set(MediaPolicyFixture::class)->autoconfigure();

    $container->services()->set('test.scoped_event_dispatcher', ScopedEventDispatcher::class)
        ->decorate('event_dispatcher', priority: -10)
        ->args([service('.inner')]);

    // Keep mail assertions scoped to the current request. Symfony 8.2 otherwise
    // retains earlier requests through the kernel.test_state tag.
    $container->services()->set('mailer.message_logger_listener', MessageLoggerListener::class)
        ->tag('kernel.event_subscriber')
        ->tag('kernel.reset', ['method' => 'reset']);
};
