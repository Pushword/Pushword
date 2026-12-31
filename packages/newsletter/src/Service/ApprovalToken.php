<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use Pushword\Newsletter\Entity\Campaign;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The right to send one campaign, exactly as it was previewed.
 *
 *     <campaign>.<version>.<expiry>.<hmac>
 *
 * Whoever holds the link needs no account, so it is worth as little as possible
 * to anybody else: it names one campaign, it dies with the first edit because
 * that moves the version, and a campaign that left the draft state refuses it.
 */
final readonly class ApprovalToken
{
    public const string PATTERN = '\d{1,18}\.\d{1,9}\.\d{10}\.[0-9a-f]{64}';

    /** A preview left in an inbox for a week was not about to be approved. */
    private const int LIFETIME = 604800;

    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    public function issue(Campaign $campaign): string
    {
        $claim = ($campaign->id ?? 0).'.'.$campaign->version.'.'.(time() + self::LIFETIME);

        return $claim.'.'.$this->sign($claim);
    }

    /** @return array{campaign: int, version: int}|null null for a forged or expired token */
    public function read(string $token): ?array
    {
        if (1 !== preg_match('/^((\d+)\.(\d+)\.(\d+))\.([0-9a-f]+)$/D', $token, $matches)) {
            return null;
        }

        if (! hash_equals($this->sign($matches[1]), $matches[5]) || (int) $matches[4] < time()) {
            return null;
        }

        return ['campaign' => (int) $matches[2], 'version' => (int) $matches[3]];
    }

    /** The prefix keeps this apart from everything else signed with the same secret. */
    private function sign(string $claim): string
    {
        return hash_hmac('sha256', 'newsletter-approval:'.$claim, $this->secret);
    }
}
