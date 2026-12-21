<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Enum\MailDomainStatus;
use Pushword\Newsletter\Service\MailDomainResolver;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MailDomainResolverTest extends TestCase
{
    public function testBothResolversMustFindNeitherMxNorAnyImplicitDestination(): void
    {
        $calls = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): JsonMockResponse {
            self::assertSame('GET', $method);
            self::assertSame(0, $options['max_redirects']);
            self::assertSame(3.0, $options['max_duration']);
            self::assertIsArray($options['headers']);
            self::assertContains('Accept: application/dns-json', $options['headers']);
            $calls[] = $url;

            return new JsonMockResponse(self::negative((int) substr(strrchr($url, '=') ?: '', 1)));
        });
        self::assertSame(MailDomainStatus::NoRoute, new MailDomainResolver($http)->check('missing.test'));
        self::assertSame([
            'https://dns.google/resolve?name=missing.test&type=15',
            'https://dns.google/resolve?name=missing.test&type=1',
            'https://dns.google/resolve?name=missing.test&type=28',
            'https://cloudflare-dns.com/dns-query?name=missing.test&type=15',
            'https://cloudflare-dns.com/dns-query?name=missing.test&type=1',
            'https://cloudflare-dns.com/dns-query?name=missing.test&type=28',
        ], $calls);
    }

    /** @param list<array<string, mixed>> $replies */
    #[DataProvider('answers')]
    public function testBothResolversMustAgree(array $replies, MailDomainStatus $expected): void
    {
        $responses = array_map(static fn (array $reply): JsonMockResponse => new JsonMockResponse($reply), $replies);
        // An exhausted MockHttpClient throws the same exception as a real network outage.
        $responses[] = static fn (): never => self::fail('Unexpected DNS lookup.');
        $http = new MockHttpClient($responses);
        self::assertSame($expected, new MailDomainResolver($http)->check('missing.test'));
        self::assertSame(\count($replies), $http->getRequestsCount());
    }

    /** @return iterable<string, array{list<array<string, mixed>>, MailDomainStatus}> */
    public static function answers(): iterable
    {
        $none = self::negative(15);
        $noA = self::negative(1);
        $nx = ['Status' => 3] + $none;
        $mx = ['Answer' => [['type' => 15, 'data' => '10 mail.test.']]] + $none;
        $null = ['Answer' => [['type' => 15, 'data' => '0 .']]] + $none;
        $ipv4 = ['Answer' => [['type' => 1, 'data' => '192.0.2.1']]] + $noA;
        $ipv6 = ['Answer' => [['type' => 28, 'data' => '2001:db8::1']]] + self::negative(28);
        yield 'NXDOMAIN' => [[$nx, ['Question' => [['name' => 'missing.test', 'type' => 15]]] + $nx], MailDomainStatus::Nonexistent];
        yield 'MX' => [[$mx, $mx], MailDomainStatus::Routable];
        yield 'IPv4 fallback' => [[$none, $ipv4, $none, $ipv4], MailDomainStatus::Routable];
        yield 'IPv6 fallback' => [[$none, $noA, $ipv6, $none, $noA, $ipv6], MailDomainStatus::Routable];
        yield 'explicit null MX' => [[$null, $null], MailDomainStatus::NoRoute];
        yield 'disagreement' => [[$nx, $mx], MailDomainStatus::Uncertain];
        yield 'different negative answers' => [[$nx, $none, $noA, self::negative(28)], MailDomainStatus::Uncertain];
        yield 'SERVFAIL' => [[['Status' => 2] + $none], MailDomainStatus::Uncertain];
        yield 'REFUSED on IPv6' => [[$none, $noA, ['Status' => 5] + self::negative(28)], MailDomainStatus::Uncertain];
        yield 'inconsistent fallback' => [[$none, ['Status' => 3] + $noA], MailDomainStatus::Uncertain];
        yield 'truncated' => [[['TC' => true] + $nx], MailDomainStatus::Uncertain];
        yield 'malformed question' => [[['Question' => ['bad']] + $nx], MailDomainStatus::Uncertain];
        yield 'wrong name' => [[['Question' => [['name' => 'other.test', 'type' => 15]]] + $nx], MailDomainStatus::Uncertain];
        yield 'wrong type' => [[$noA], MailDomainStatus::Uncertain];
        yield 'no authority' => [[['Authority' => null] + $nx], MailDomainStatus::Uncertain];
        yield 'referral' => [[['Authority' => [['type' => 2]]] + $nx], MailDomainStatus::Uncertain];
        yield 'alias alone' => [[['Answer' => [['type' => 5]]] + $none], MailDomainStatus::Uncertain];
        yield 'conflicting answer' => [[['Status' => 3] + $mx], MailDomainStatus::Uncertain];
        yield 'malformed answer' => [[['Answer' => 'invalid'] + $none], MailDomainStatus::Uncertain];
        yield 'missing fields' => [[[]], MailDomainStatus::Uncertain];
    }

    public function testUnusableRepliesNeverConfirmABounce(): void
    {
        foreach ([new MockResponse('invalid JSON'), new MockResponse('', ['error' => 'timeout']), new MockResponse('', ['http_code' => 503])] as $failure) {
            $http = new MockHttpClient([new JsonMockResponse(['Status' => 3] + self::negative(15)), $failure]);
            self::assertSame(MailDomainStatus::Uncertain, new MailDomainResolver($http)->check('missing.test'));
            self::assertSame(2, $http->getRequestsCount());
        }
    }

    public function testPrivateOrInvalidNamesAreNeverSentToAResolver(): void
    {
        $http = new MockHttpClient();
        $resolver = new MailDomainResolver($http);
        foreach (['', 'local', 'person@missing.test', 'invalid..test'] as $name) {
            self::assertSame(MailDomainStatus::Uncertain, $resolver->check($name));
        }

        self::assertSame(0, $http->getRequestsCount());
    }

    /** @return array<string, mixed> */
    private static function negative(int $type): array
    {
        return [
            'Status' => 0, 'TC' => false,
            'Question' => [['name' => 'missing.test.', 'type' => $type]],
            'Authority' => [['type' => 6]],
        ];
    }
}
