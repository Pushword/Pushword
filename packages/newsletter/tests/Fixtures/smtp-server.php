<?php

declare(strict_types=1);

/*
 * A tiny SMTP server that fails the way real ones do.
 *
 * php smtp-server.php <port> <log> [mode] [count]
 *
 * accept        takes everything
 * busy          greets with 421
 * auth-refused  asks for credentials and refuses them
 * die-after     takes <count> mails, then disappears while reading the next one
 * lose-reply    takes the mail but hangs up before saying so
 *
 * Every mail the server keeps adds its recipient to <log>.
 */

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
[, $port, $log] = $arguments;
$mode = $arguments[3] ?? 'accept';
$left = (int) ($arguments[4] ?? 0);

$server = stream_socket_server('tcp://127.0.0.1:'.$port) ?: exit(1);
/** @var array<int, array{socket: resource, to: string, data: bool}> $clients */
$clients = [];

while (true) {
    $read = [$server, ...array_column($clients, 'socket')];
    $write = null;
    $except = null;
    stream_select($read, $write, $except, null);

    foreach ($read as $socket) {
        if ($socket === $server) {
            $client = stream_socket_accept($server);
            if (false !== $client) {
                $clients[(int) $client] = ['socket' => $client, 'to' => '', 'data' => false];
                fwrite($client, 'busy' === $mode ? "421 busy\r\n" : "220 test\r\n");
            }

            continue;
        }

        $id = (int) $socket;
        $line = fgets($socket);
        if (false === $line) {
            fclose($socket);
            unset($clients[$id]);

            continue;
        }

        if ($clients[$id]['data']) {
            if (".\r\n" !== $line) {
                continue;
            }

            $clients[$id]['data'] = false;
            if ('die-after' === $mode && 0 === $left--) {
                exit(0);
            }

            file_put_contents($log, $clients[$id]['to']."\n", \FILE_APPEND);
            if ('lose-reply' === $mode) {
                fclose($socket);
                unset($clients[$id]);

                continue;
            }

            fwrite($socket, "250 Ok\r\n");

            continue;
        }

        $verb = strtoupper(substr($line, 0, 4));
        if ('RCPT' === $verb) {
            $clients[$id]['to'] = preg_replace('/^.*<(.*)>.*$/s', '$1', $line) ?? '';
        }

        $clients[$id]['data'] = 'DATA' === $verb;
        fwrite($socket, match (true) {
            'DATA' === $verb => "354 go\r\n",
            'QUIT' === $verb => "221 bye\r\n",
            'AUTH' === $verb => "535 no\r\n",
            'EHLO' === $verb && 'auth-refused' === $mode => "250-test\r\n250 AUTH PLAIN\r\n",
            default => "250 Ok\r\n",
        });
    }
}
