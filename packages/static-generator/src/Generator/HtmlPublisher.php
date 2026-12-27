<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Generator;

use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Hands rendered pages to the native worker, which minifies, writes and compresses
 * them on its own threads while PHP renders the next ones.
 *
 * Every page keeps its PHP fallback until the worker acknowledges it: a page the worker
 * refuses, or was holding when it died, is published by PHP.
 *
 * @phpstan-type PendingPage array{destination: string, bytes: int, fallback: Closure(): void}
 */
final class HtmlPublisher implements ResetInterface
{
    /** What PHP may hold for the worker before it waits. */
    private const int MAX_PENDING_BYTES = 32 * 1024 * 1024;

    private const int CHUNK_BYTES = 65536;

    /** Written by the worker next to its target, see `rust/src/publish.rs`. */
    private const string TEMPORARY_SUFFIX = '.pw-tmp';

    /** @var resource|null */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $received = '';

    private bool $failed = false;

    private int $lastId = 0;

    private int $pendingBytes = 0;

    /** @var array<int, PendingPage> */
    private array $pending = [];

    public function __construct(
        private readonly ?string $binary = null,
        private readonly float $timeout = 5.0,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param string                      $operation  what {@see HtmlMinification::nativeOperation()} selected, or `none`
     * @param ?string                     $previous   the same page in the previous export
     * @param array<CompressionAlgorithm> $algorithms
     * @param Closure(): void             $fallback   publishes the page in PHP
     *
     * @return bool false when PHP has to publish the page now
     */
    public function publish(
        string $html,
        string $operation,
        string $destination,
        ?string $previous,
        array $algorithms,
        int $brotliQuality,
        bool $reuseBrotli,
        Closure $fallback,
    ): bool {
        if (! $this->isAvailable()) {
            return false;
        }

        $id = ++$this->lastId;
        $job = json_encode([
            'id' => $id,
            'operation' => $operation,
            'destination' => $destination,
            'previous' => $previous,
            'algorithms' => array_values($algorithms),
            'brotli_quality' => $brotliQuality,
            'reuse_brotli' => $reuseBrotli,
        ], \JSON_THROW_ON_ERROR);
        $frame = pack('VV', \strlen($job), \strlen($html)).$job.$html;

        $this->pending[$id] = ['destination' => $destination, 'bytes' => \strlen($frame), 'fallback' => $fallback];
        $this->pendingBytes += \strlen($frame);
        $this->exchange($frame, self::MAX_PENDING_BYTES);

        return true;
    }

    /** Returns once every page handed over is published, by the worker or by PHP. */
    public function finish(): void
    {
        $this->exchange('', 0);
    }

    public function reset(): void
    {
        $this->finish();
        $this->stop();
        $this->failed = false;
    }

    public function __destruct()
    {
        $this->finish();
        $this->stop();
    }

    private function isAvailable(): bool
    {
        return null !== $this->binary && '' !== $this->binary && ! $this->failed
            && \function_exists('proc_open') && is_executable($this->binary);
    }

    /** Sends a frame, and reads acknowledgements until few enough bytes are pending. */
    private function exchange(string $frame, int $maxPendingBytes): void
    {
        $refused = [];

        try {
            $this->start($frame);
            $sent = 0;
            while ($sent < \strlen($frame) || $this->pendingBytes > $maxPendingBytes) {
                $read = [$this->pipes[1]];
                $write = $sent < \strlen($frame) ? [$this->pipes[0]] : null;
                $except = null;
                if (1 > (int) stream_select($read, $write, $except, 0, (int) ($this->timeout * 1_000_000))) {
                    throw new RuntimeException('Native publisher timed out');
                }

                if (\in_array($this->pipes[0], $write ?? [], true)) {
                    $written = @fwrite($this->pipes[0], substr($frame, $sent, self::CHUNK_BYTES));
                    if (false === $written) {
                        throw new RuntimeException('Native publisher stopped reading');
                    }

                    $sent += $written;
                }

                if (\in_array($this->pipes[1], $read, true)) {
                    $refused = [...$refused, ...$this->readAcknowledgements()];
                }
            }
        } catch (Throwable $throwable) {
            $this->stop(kill: true);
            // Avoid repeating the startup, the timeout and the warning for every page.
            $this->failed = true;
            $this->logger->warning('Native publisher failed; PHP publishes the pages.', ['exception' => $throwable]);
            $refused = [...$refused, ...array_values($this->pending)];
            $this->pending = [];
            $this->pendingBytes = 0;
        }

        foreach ($refused as $page) {
            foreach (CompressionAlgorithm::fileSuffixes() as $suffix) {
                new Filesystem()->remove($page['destination'].$suffix.self::TEMPORARY_SUFFIX);
            }

            $page['fallback']();
        }
    }

    private function start(string $frame): void
    {
        if (null !== $this->process || '' === $frame) {
            return;
        }

        $process = proc_open([(string) $this->binary, 'publish'], [['pipe', 'r'], ['pipe', 'w']], $pipes);
        if (! \is_resource($process)) {
            throw new RuntimeException('Native publisher unavailable');
        }

        $this->process = $process;
        $this->pipes = $pipes;
        stream_set_blocking($pipes[0], false);
        stream_set_blocking($pipes[1], false);
        stream_set_write_buffer($pipes[0], 0);
    }

    /**
     * @return list<PendingPage> the pages the worker could not publish
     */
    private function readAcknowledgements(): array
    {
        $chunk = fread($this->pipes[1], self::CHUNK_BYTES);
        if (false === $chunk || ('' === $chunk && feof($this->pipes[1]))) {
            throw new RuntimeException('Native publisher exited');
        }

        $this->received .= $chunk;
        $refused = [];
        while (\strlen($this->received) >= 8) {
            /** @var array{id: int, length: int} $header */
            $header = unpack('Vid/Vlength', $this->received);
            if (\strlen($this->received) < 8 + $header['length']) {
                break;
            }

            $error = substr($this->received, 8, $header['length']);
            $this->received = substr($this->received, 8 + $header['length']);
            $page = $this->pending[$header['id']] ?? throw new RuntimeException('Native publisher acknowledged an unknown page');
            unset($this->pending[$header['id']]);
            $this->pendingBytes -= $page['bytes'];
            if ('' !== $error) {
                $this->logger->warning('Native publisher refused a page; PHP publishes it.', ['destination' => $page['destination'], 'error' => $error]);
                $refused[] = $page;
            }
        }

        return $refused;
    }

    private function stop(bool $kill = false): void
    {
        if (null === $this->process) {
            return;
        }

        if ($kill) {
            proc_terminate($this->process, 9);
        }

        array_map(fclose(...), $this->pipes);
        proc_close($this->process);
        $this->process = null;
        $this->pipes = [];
        $this->received = '';
    }
}
