<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Pushword\Newsletter\DependencyInjection\MailServerPass;
use Pushword\Newsletter\Service\MailServer;
use Pushword\Newsletter\Tests\Fixtures\SmtpServer;
use Stringable;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

#[Group('integration')]
final class MailServerTest extends TestCase
{
    /** @return iterable<string, array{?string}> */
    public static function transportsNobodyCanAsk(): iterable
    {
        yield 'no transport' => [null];
        yield 'null transport' => ['null://null'];
        yield 'sendmail' => ['sendmail://default'];
        yield 'an API' => ['brevo+api://key@default'];
        yield 'several servers' => ['failover(smtp://127.0.0.1:1 smtp://127.0.0.1:2)'];
    }

    #[DataProvider('transportsNobodyCanAsk')]
    public function testATransportThatCannotBeAskedNeverHoldsMailBack(?string $dsn): void
    {
        self::assertTrue(new MailServer($this->logger(), $dsn)->isReady());
    }

    public function testAnAnsweringServerIsReadyAndReceivesNothing(): void
    {
        $server = new SmtpServer();
        $server->start();

        self::assertTrue(new MailServer($this->logger(), $server->dsn())->isReady());
        self::assertSame([], $server->delivered());
    }

    /** @return iterable<string, array{?string, string}> */
    public static function serversThatTakeNoMail(): iterable
    {
        yield 'stopped' => [null, ''];
        yield 'greets with a temporary refusal' => ['busy', ''];
        yield 'refuses the credentials' => ['auth-refused', 'user:wrong@'];
    }

    #[DataProvider('serversThatTakeNoMail')]
    public function testAServerThatTakesNoMailIsNotReadyAndSaysSoInTheLog(?string $mode, string $credentials): void
    {
        $server = new SmtpServer();
        if (null !== $mode) {
            $server->start($mode);
        }

        $logger = $this->logger();
        self::assertFalse(new MailServer($logger, $server->dsn($credentials))->isReady());
        self::assertCount(1, $logger->errors);

        // Back up, the same question gets the other answer.
        $server->start();
        self::assertTrue(new MailServer($logger, $server->dsn())->isReady());
    }

    public function testTheSitesDefaultTransportIsTheOneAsked(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(MailServer::class, new Definition(MailServer::class));
        new MailServerPass()->process($container);
        self::assertSame([], $container->getDefinition(MailServer::class)->getArguments());

        $container->setDefinition('mailer.transports', new Definition(arguments: [['main' => 'smtp://one', 'other' => 'smtp://two']]));
        new MailServerPass()->process($container);
        self::assertSame(['$dsn' => 'smtp://one'], $container->getDefinition(MailServer::class)->getArguments());
    }

    /** @return AbstractLogger&object{errors: list<string>} */
    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $errors = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->errors[] = (string) $message;
            }
        };
    }
}
