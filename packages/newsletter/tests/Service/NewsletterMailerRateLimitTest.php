<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Service;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Newsletter\Entity\DeliveryMessage;
use Pushword\Newsletter\Service\NewsletterMailer;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

#[Group('integration')]
final class NewsletterMailerRateLimitTest extends AbstractNewsletterTestCase
{
    public function testADeferredSendLeavesNoPersistedDeliveryWhenItReturns(): void
    {
        $limiter = new RateLimiterFactory(['id' => 'smtp', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage());
        $limiter->create()->consume();
        $transport = new NullTransport()->setRateLimiterFactory($limiter);
        self::getContainer()->set(TransportInterface::class, new Transports(['default' => $transport]));

        $audience = $this->createAudience();
        $campaign = $this->createCampaign($audience);
        $contact = $this->createContact($audience, 'paced@example.tld');

        $this->expectException(RateLimitExceededException::class);

        try {
            self::getContainer()->get(NewsletterMailer::class)->sendCampaign($campaign, $contact);
        } finally {
            self::assertSame(0, $this->entityManager->getRepository(DeliveryMessage::class)->count(['campaign' => $campaign]));
        }
    }
}
