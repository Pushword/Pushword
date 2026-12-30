<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\ExceptionInterface;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * Whether the SMTP server takes mail right now — asked before a pass reserves or
 * hands over anything, so that a server being restarted delays the mails that are
 * due instead of failing them one by one.
 *
 * The question comes first because it has no safe answer afterwards: once a mail
 * was handed over, a broken connection does not tell whether the server kept it,
 * and trying again could deliver it twice.
 *
 * Only an SMTP transport can be asked. Any other one — an HTTP API, a failover of
 * several — counts as ready.
 */
final readonly class MailServer
{
    /** The tick holds a lock: a server that swallows packets must not hold it for PHP's default minute. */
    private const float TIMEOUT_SECONDS = 10;

    /** @param string|null $dsn the site's default mailer transport, see {@see \Pushword\Newsletter\DependencyInjection\MailServerPass} */
    public function __construct(
        private LoggerInterface $logger,
        private ?string $dsn = null,
    ) {
    }

    public function isReady(): bool
    {
        $transport = $this->transport();
        if (! $transport instanceof SmtpTransport) {
            return true;
        }

        try {
            $transport->start();
        } catch (ExceptionInterface $exception) {
            $this->logger->error('Newsletter sending is on hold: the SMTP server does not take mail.', ['error' => $exception->getMessage()]);

            return false;
        }

        $transport->stop();

        return true;
    }

    /** Built like the site's own, so that TLS and the credentials are tried too. */
    private function transport(): ?SmtpTransport
    {
        $factory = new EsmtpTransportFactory();

        try {
            $dsn = Dsn::fromString($this->dsn ?? '');
            $transport = $factory->supports($dsn) ? $factory->create($dsn) : null;
        } catch (ExceptionInterface) {
            return null;
        }

        if (! $transport instanceof SmtpTransport) {
            return null;
        }

        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout(min(self::TIMEOUT_SECONDS, $stream->getTimeout()));
        }

        return $transport;
    }
}
