<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use Pushword\Newsletter\Enum\MailDomainStatus;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Query only the domain. A negative answer needs independent confirmation. */
final readonly class MailDomainResolver
{
    // DNS wire types differ from PHP's DNS_* lookup flags.
    private const int MX = 15;

    private const int A = 1;

    private const int AAAA = 28;

    private const int SOA = 6;

    public function __construct(private HttpClientInterface $httpClient)
    {
    }

    public function check(string $domain): MailDomainStatus
    {
        $domain = '' === $domain ? false : idn_to_ascii($domain);
        if (false === $domain || ! str_contains($domain, '.') || false === filter_var($domain, \FILTER_VALIDATE_DOMAIN, \FILTER_FLAG_HOSTNAME)) {
            return MailDomainStatus::Uncertain;
        }

        try {
            $first = $this->resolve('https://dns.google/resolve', $domain);
            if (MailDomainStatus::Uncertain === $first || $first !== $this->resolve('https://cloudflare-dns.com/dns-query', $domain)) {
                return MailDomainStatus::Uncertain;
            }

            return $first;
        } catch (ExceptionInterface) {
            return MailDomainStatus::Uncertain;
        }
    }

    private function resolve(string $resolver, string $domain): MailDomainStatus
    {
        // RFC 5321 §5.1: without MX the host itself can still receive mail.
        foreach ([self::MX, self::A, self::AAAA] as $type) {
            $reply = $this->httpClient->request('GET', $resolver, [
                'query' => ['name' => $domain, 'type' => $type],
                'headers' => ['Accept' => 'application/dns-json'],
                'max_redirects' => 0,
                'max_duration' => 3,
            ])->toArray();

            $questions = $reply['Question'] ?? null;
            $question = \is_array($questions) ? ($questions[0] ?? null) : null;
            $status = $reply['Status'] ?? null;
            if (false !== ($reply['TC'] ?? null) || ! \is_array($question)
                || ($question['type'] ?? null) !== $type
                || ! \in_array($question['name'] ?? null, [$domain, $domain.'.'], true)
                || ! \in_array($status, [0, 3], true)) {
                return MailDomainStatus::Uncertain;
            }

            $answers = $reply['Answer'] ?? [];
            if ([] !== $answers) {
                if (0 !== $status || ! \is_array($answers) || ! \in_array($type, array_column($answers, 'type'), true)) {
                    return MailDomainStatus::Uncertain;
                }

                if (self::MX === $type && ['0 .'] === array_column($answers, 'data')) {
                    return MailDomainStatus::NoRoute;
                }

                return MailDomainStatus::Routable;
            }

            // Require a negative answer backed by an SOA (RFC 2308), never a referral.
            $authority = $reply['Authority'] ?? null;
            if (! \is_array($authority) || ! \in_array(self::SOA, array_column($authority, 'type'), true)) {
                return MailDomainStatus::Uncertain;
            }

            if (3 === $status) {
                return self::MX === $type ? MailDomainStatus::Nonexistent : MailDomainStatus::Uncertain;
            }
        }

        return MailDomainStatus::NoRoute;
    }
}
