<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Service\ApprovalToken;
use ReflectionProperty;

final class ApprovalTokenTest extends TestCase
{
    private const string SECRET = 'secret';

    public function testItNamesTheCampaignAndTheVersionItWasIssuedFor(): void
    {
        $token = $this->token();

        self::assertMatchesRegularExpression('/^'.ApprovalToken::PATTERN.'$/D', $token);
        self::assertSame(['campaign' => 12, 'version' => 1], new ApprovalToken(self::SECRET)->read($token));
    }

    public function testItIsWorthNothingUnderAnotherSecret(): void
    {
        self::assertNull(new ApprovalToken('other')->read($this->token()));
    }

    /** @return iterable<string, array{int, string}> */
    public static function forgeries(): iterable
    {
        yield 'another campaign' => [0, '13'];
        yield 'another version' => [1, '2'];
        yield 'a later expiry' => [2, '9999999999'];
        yield 'no signature' => [3, ''];
    }

    #[DataProvider('forgeries')]
    public function testChangingAnyPartBreaksIt(int $part, string $value): void
    {
        $parts = explode('.', $this->token());
        $parts[$part] = $value;

        self::assertNull(new ApprovalToken(self::SECRET)->read(implode('.', $parts)));
    }

    public function testItExpires(): void
    {
        self::assertNotNull(new ApprovalToken(self::SECRET)->read($this->signed(time() + 5)));
        self::assertNull(new ApprovalToken(self::SECRET)->read($this->signed(time() - 5)));
    }

    public function testItLastsAWeek(): void
    {
        self::assertEqualsWithDelta(time() + 7 * 86400, (int) explode('.', $this->token())[2], 5);
    }

    private function signed(int $expiry): string
    {
        $claim = '12.1.'.$expiry;

        return $claim.'.'.hash_hmac('sha256', 'newsletter-approval:'.$claim, self::SECRET);
    }

    private function token(): string
    {
        $campaign = new Campaign();
        new ReflectionProperty(Campaign::class, 'id')->setValue($campaign, 12);

        return new ApprovalToken(self::SECRET)->issue($campaign);
    }
}
