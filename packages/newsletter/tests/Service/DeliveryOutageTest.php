<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Service;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Pushword\Newsletter\Entity\AutomationDelivery;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\CampaignRecipient;
use Pushword\Newsletter\Entity\DeliveryMessage;
use Pushword\Newsletter\Entity\Enrollment;
use Pushword\Newsletter\Enum\CampaignCounter;
use Pushword\Newsletter\Enum\CampaignStatus;
use Pushword\Newsletter\Enum\RecipientState;
use Pushword\Newsletter\Event\PrepareAutomationDelivery;
use Pushword\Newsletter\Repository\CampaignRepository;
use Pushword\Newsletter\Service\AutomationRunner;
use Pushword\Newsletter\Service\CampaignSender;
use Pushword\Newsletter\Service\MailServer;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Pushword\Newsletter\Tests\Fixtures\SmtpServer;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/** Against a real SMTP conversation: what leaves, what stays due, and that nothing leaves twice. */
#[Group('integration')]
final class DeliveryOutageTest extends AbstractNewsletterTestCase
{
    private SmtpServer $server;

    /** @var (Closure(int): void)|null called with how many mails have left, right after each one */
    private ?Closure $afterSend = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = new SmtpServer();
        self::getContainer()->set(TransportInterface::class, $this->transport());
        self::getContainer()->set(MailServer::class, new MailServer(new NullLogger(), $this->server->dsn()));
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        parent::tearDown();
    }

    public function testACampaignWaitsForAStoppedServer(): void
    {
        $campaign = $this->armedCampaign(3);

        self::assertSame(0, $this->pass($campaign));
        self::assertSame(['pending' => 3], $this->states($campaign));

        // The first mail of a campaign always goes out alone.
        $this->server->start();
        self::assertSame([1, 2], [$this->pass($campaign), $this->pass($campaign)]);

        self::assertSame(['c0@example.tld', 'c1@example.tld', 'c2@example.tld'], $this->server->delivered());
        self::assertSame([3, 0, CampaignStatus::Sent], [$campaign->sentCount, $campaign->failedCount, $campaign->status]);
    }

    /** Only the mail in flight is lost: whether the server kept it is unknowable. */
    public function testAServerLostDuringTheMailCostsThatMailAndNoOther(): void
    {
        $campaign = $this->armedCampaign(5);
        $this->server->start('die-after', 2);
        $this->pass($campaign);
        self::assertSame(1, $this->pass($campaign));
        self::assertSame(['failed' => 1, 'pending' => 2, 'sent' => 2], $this->states($campaign));

        $this->server->start();
        $this->pass($campaign);
        self::assertSame(['failed' => 1, 'sent' => 4], $this->states($campaign));
        self::assertSame(['c0@example.tld', 'c1@example.tld', 'c3@example.tld', 'c4@example.tld'], $this->server->delivered());
        self::assertSame(CampaignStatus::Sent, $campaign->status);
    }

    public function testAMailKeptByAServerThatHungUpIsNotSentAgain(): void
    {
        $campaign = $this->armedCampaign(1);
        $this->server->start('lose-reply');
        $this->pass($campaign);
        $this->server->start();
        $this->pass($campaign);

        self::assertSame(['c0@example.tld'], $this->server->delivered());
        self::assertSame(['failed' => 1], $this->states($campaign));
    }

    /** A subscriber may reserve its subject for good while preparing: it must not be asked to for nothing. */
    public function testADueStepIsNotEvenPreparedWhileTheServerIsStopped(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'late@example.tld');
        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'First'], ['delay' => 0, 'subject' => 'Second']]);
        $prepared = 0;
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(PrepareAutomationDelivery::class, static function () use (&$prepared): void {
            ++$prepared;
        });
        $runner = self::getContainer()->get(AutomationRunner::class);
        $runner->triggerOne($automation, new DateTimeImmutable());
        $enrollment = $this->entityManager->getRepository(Enrollment::class)->findOneBy(['automation' => $automation]);
        self::assertInstanceOf(Enrollment::class, $enrollment);

        self::assertSame(0, $runner->advance(10));
        self::assertFalse($runner->advanceOne($enrollment));
        self::assertSame([0, 0, true], [$prepared, $enrollment->position, $enrollment->isActive()]);

        $this->server->start();
        self::assertSame(1, $runner->advance(10));
        self::assertSame(1, $runner->advance(10));
        self::assertSame(['late@example.tld', 'late@example.tld'], $this->server->delivered());
        self::assertSame(2, $prepared);
    }

    public function testAnAutomationPassStopsAtTheMailThatFoundTheServerGone(): void
    {
        $audience = $this->createAudience();
        foreach (['a', 'b', 'c'] as $name) {
            $this->createContact($audience, $name.'@example.tld');
        }

        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Only']]);
        $runner = self::getContainer()->get(AutomationRunner::class);
        $runner->triggerOne($automation, new DateTimeImmutable());

        $this->server->start('die-after', 1);
        self::assertSame(1, $runner->advance(10));
        $this->server->start();
        self::assertSame(1, $runner->advance(10));

        self::assertSame(['a@example.tld', 'c@example.tld'], $this->server->delivered());
        self::assertSame(1, $this->entityManager->getRepository(AutomationDelivery::class)->count(['automation' => $automation, 'state' => RecipientState::Failed]));
    }

    /** @return iterable<string, array{bool, string}> */
    public static function interruptions(): iterable
    {
        yield 'the server had taken it' => [true, 'sent'];
        yield 'nobody knows' => [false, 'failed'];
    }

    #[DataProvider('interruptions')]
    public function testACampaignMailWhosePassDiedIsSettledWithoutBeingSentAgain(bool $accepted, string $state): void
    {
        $campaign = $this->armedCampaign(1);
        $recipient = $this->entityManager->getRepository(CampaignRecipient::class)->findOneBy(['campaign' => $campaign]);
        self::assertInstanceOf(CampaignRecipient::class, $recipient);
        $recipient->message = $this->interruptedAttempt(new DeliveryMessage($recipient->contact, false, $campaign), $accepted);
        $this->entityManager->flush();

        $this->server->start();
        $this->pass($campaign);

        self::assertSame([], $this->server->delivered());
        self::assertSame([$state => 1], $this->states($campaign));
        self::assertSame([(int) $accepted, (int) ! $accepted, CampaignStatus::Sent], [$campaign->sentCount, $campaign->failedCount, $campaign->status]);
    }

    #[DataProvider('interruptions')]
    public function testAStepWhosePassDiedIsSettledAndTheSequenceMovesOn(bool $accepted, string $state): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'reader@example.tld');
        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'First'], ['delay' => 0, 'subject' => 'Second']]);
        $runner = self::getContainer()->get(AutomationRunner::class);
        self::assertSame(1, $runner->triggerOne($automation, new DateTimeImmutable())['enrolled']);
        $this->interruptedAttempt(new DeliveryMessage($contact, false, automation: $automation, position: 0, occurrenceId: (int) $contact->id), $accepted);
        $this->entityManager->flush();

        $this->server->start();
        $runner->advance(10);
        self::assertSame([], $this->server->delivered());
        self::assertSame(1, $runner->advance(10));
        self::assertSame(['reader@example.tld'], $this->server->delivered());

        $states = array_map(
            static fn (AutomationDelivery $delivery): string => $delivery->state->value,
            $this->entityManager->getRepository(AutomationDelivery::class)->findBy(['automation' => $automation], ['position' => 'ASC']),
        );
        self::assertSame([$state, 'sent'], $states);
    }

    /** An enrollment deleted and made again starts over: the old attempt says nothing about the new one. */
    public function testAnAttemptOlderThanTheEnrollmentDoesNotHoldTheStepBack(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'again@example.tld');
        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Only']]);
        $runner = self::getContainer()->get(AutomationRunner::class);
        $runner->triggerOne($automation, new DateTimeImmutable());
        $old = $this->interruptedAttempt(new DeliveryMessage($contact, false, automation: $automation, position: 0, occurrenceId: (int) $contact->id), false);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE newsletter_delivery_message SET attempted_at = ? WHERE id = ?',
            [new DateTimeImmutable('-1 day')->format('Y-m-d H:i:s'), $old->id],
        );
        $this->entityManager->refresh($old);

        $this->server->start();
        self::assertSame(1, $runner->advance(10));
        self::assertSame(['again@example.tld'], $this->server->delivered());
    }

    /** What an unsubscribe or a click does from a web request while the tick is between two mails. */
    public function testAReadersClickDuringTheSendNeitherStopsItNorIsLost(): void
    {
        $campaign = $this->armedCampaign(6);
        $web = new EntityManager($this->entityManager->getConnection(), $this->entityManager->getConfiguration());
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($web);
        $campaigns = new CampaignRepository($registry);

        $this->server->start();
        $this->afterSend = static function (int $sent) use ($web, $campaigns, $campaign): void {
            if (3 === $sent) {
                $copy = $web->find(Campaign::class, $campaign->id);
                self::assertInstanceOf(Campaign::class, $copy);
                $web->wrapInTransaction(static fn () => $campaigns->increment($copy, CampaignCounter::Clicked));
                $web->wrapInTransaction(static fn () => $campaigns->increment($copy, CampaignCounter::Unsubscribed));
            }
        };

        $version = $campaign->version;
        $this->pass($campaign);
        $this->pass($campaign);

        self::assertSame(['sent' => 6], $this->states($campaign));
        self::assertCount(6, array_unique($this->server->delivered()));
        self::assertCount(6, $this->server->delivered());

        $this->entityManager->refresh($campaign);
        self::assertSame([6, 1, 1], [$campaign->sentCount, $campaign->clickCount, $campaign->unsubCount]);
        // The one write left to the entity is the campaign's own end.
        self::assertSame($version + 1, $campaign->version);
    }

    private function transport(): TransportInterface
    {
        $notify = fn (int $sent): mixed => $this->afterSend instanceof Closure ? ($this->afterSend)($sent) : null;

        return new class(new Transports(['main' => Transport::fromDsn($this->server->dsn())]), $notify) implements TransportInterface {
            private int $sent = 0;

            /** @param Closure(int): mixed $notify */
            public function __construct(private readonly Transports $inner, private readonly Closure $notify)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $sent = $this->inner->send($message, $envelope);
                ($this->notify)(++$this->sent);

                return $sent;
            }

            public function close(): void
            {
                $this->inner->close();
            }

            public function __toString(): string
            {
                return (string) $this->inner;
            }
        };
    }

    private function armedCampaign(int $contacts): Campaign
    {
        $audience = $this->createAudience(rateSeconds: 1);
        for ($i = 0; $i < $contacts; ++$i) {
            $this->createContact($audience, 'c'.$i.'@example.tld');
        }

        $campaign = $this->createCampaign($audience);
        self::getContainer()->get(CampaignSender::class)->arm($campaign);

        return $campaign;
    }

    /** A tick an hour after the previous one: the cadence is not what is being tested. */
    private function pass(Campaign $campaign): int
    {
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE newsletter_campaign_recipient SET sent_at = ? WHERE state = 'sent'",
            [new DateTimeImmutable('-1 hour')->format('Y-m-d H:i:s')],
        );

        return self::getContainer()->get(CampaignSender::class)->drain($campaign, 50);
    }

    private function interruptedAttempt(DeliveryMessage $message, bool $accepted): DeliveryMessage
    {
        if ($accepted) {
            $message->accept('queued-as-1');
        }

        $this->entityManager->persist($message);

        return $message;
    }

    /** @return array<string, int> */
    private function states(Campaign $campaign): array
    {
        /** @var array<string, int> $states */
        $states = $this->entityManager->getConnection()->fetchAllKeyValue(
            'SELECT state, COUNT(*) FROM newsletter_campaign_recipient WHERE campaign_id = ? GROUP BY state ORDER BY state',
            [$campaign->id],
        );

        return $states;
    }
}
