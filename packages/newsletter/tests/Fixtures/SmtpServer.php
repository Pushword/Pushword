<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Fixtures;

use RuntimeException;
use Symfony\Component\Process\Process;

/** Runs `smtp-server.php` on a port that stays the same across restarts, like a real server's. */
final class SmtpServer
{
    public readonly int $port;

    private readonly string $log;

    private ?Process $process = null;

    public function __construct()
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('No free port.');
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'smtp-server');
    }

    public function dsn(string $credentials = ''): string
    {
        return 'smtp://'.$credentials.'127.0.0.1:'.$this->port;
    }

    public function start(string $mode = 'accept', int $count = 0): void
    {
        $this->stop();
        $this->process = new Process([\PHP_BINARY, '-n', __DIR__.'/smtp-server.php', (string) $this->port, $this->log, $mode, (string) $count]);
        $this->process->start();

        for ($try = 0; $try < 200; ++$try) {
            $probe = @stream_socket_client('tcp://127.0.0.1:'.$this->port, timeout: 1);
            if (false !== $probe) {
                fclose($probe);

                return;
            }

            usleep(10_000);
        }

        throw new RuntimeException('The SMTP server did not start: '.$this->process->getErrorOutput());
    }

    public function stop(): void
    {
        $this->process?->stop(0);
        $this->process = null;
    }

    /** @return list<string> the recipient of every mail the server kept, in order */
    public function delivered(): array
    {
        return file($this->log, \FILE_IGNORE_NEW_LINES) ?: [];
    }

    public function __destruct()
    {
        $this->stop();
        @unlink($this->log);
    }
}
