#!/usr/bin/env php
<?php

declare(strict_types=1);

/** Publishes documents as `<pid>:<html>` next to the job that asked for them. */
function readPart(int $length): string
{
    $part = '';
    while (strlen($part) < $length) {
        $chunk = fread(\STDIN, max(1, $length - strlen($part)));
        if (false === $chunk || '' === $chunk) {
            exit;
        }

        $part .= $chunk;
    }

    return $part;
}

$mode = file_get_contents(__FILE__.'.mode');
while (true) {
    $lengths = unpack('Vjob/Vdocument', readPart(8));
    if (! is_array($lengths) || ! is_int($lengths['job']) || ! is_int($lengths['document'])) {
        exit(2);
    }

    $json = readPart($lengths['job']);
    $html = readPart($lengths['document']);
    $job = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
    if (! is_array($job) || ! is_int($job['id'] ?? null) || ! is_string($job['destination'] ?? null)) {
        exit(2);
    }

    if (str_contains($html, 'fatal')) {
        file_put_contents($job['destination'].'.br.pw-tmp', 'half written');
        exit(7);
    }

    if ('timeout' === $mode) {
        usleep(1000000);
    }

    if ('half' === $mode) {
        // The page is right, its compressed files are missing.
        require_once getcwd().'/vendor/autoload.php';
        file_put_contents($job['destination'], Pushword\StaticGenerator\Generator\HtmlMinifier::compress($html));
    }

    $error = 'half' === $mode || str_contains($html, 'refused') ? 'disk full' : '';
    if ('' === $error) {
        file_put_contents($job['destination'], getmypid().':'.$html);
        file_put_contents($job['destination'].'.job', $json);
    }

    // In two parts: PHP must not take a frame for complete before it is.
    $frame = pack('VV', 'unknown' === $mode ? 99 : $job['id'], strlen($error)).$error;
    fwrite(\STDOUT, substr($frame, 0, 9));
    fflush(\STDOUT);
    usleep(1000);
    fwrite(\STDOUT, substr($frame, 9));
    fflush(\STDOUT);
}
