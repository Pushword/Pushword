<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Service\SafeRemoteFileFetcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class SafeRemoteFileFetcherTest extends TestCase
{
    public function testFetchesAFileFromAPublicAddress(): void
    {
        $response = new MockResponse('image-bytes', [
            'http_code' => 200,
            'primary_ip' => '93.184.216.34',
        ]);
        $client = new MockHttpClient($response);

        self::assertSame('image-bytes', new SafeRemoteFileFetcher($client)->fetch('https://93.184.216.34/image.png'));
        self::assertFalse($response->getRequestOptions()['buffer']);
    }

    public function testRejectsLocalFileUrls(): void
    {
        $fetcher = new SafeRemoteFileFetcher(new MockHttpClient());

        $this->expectException(InvalidArgumentException::class);
        $fetcher->fetch('file:///etc/passwd');
    }

    public function testRejectsAnUnfollowedRedirect(): void
    {
        $client = new MockHttpClient(new MockResponse('', [
            'http_code' => 302,
            'primary_ip' => '93.184.216.34',
            'response_headers' => ['Location: http://93.184.216.34/image.png'],
        ]));
        $fetcher = new SafeRemoteFileFetcher($client);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The remote server did not return a file.');

        try {
            $fetcher->fetch('https://93.184.216.34/image.png');
        } finally {
            self::assertSame(1, $client->getRequestsCount());
        }
    }

    public function testRejectsPrivateNetworkAddresses(): void
    {
        $fetcher = new SafeRemoteFileFetcher(new MockHttpClient());

        $this->expectException(TransportExceptionInterface::class);
        $fetcher->fetch('http://127.0.0.1/admin');
    }
}
