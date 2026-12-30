<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Service;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\AutomationDelivery;
use Pushword\Newsletter\Entity\Enrollment;
use Pushword\Newsletter\Enum\EnrollmentStatus;
use Pushword\Newsletter\Enum\RecipientState;
use Pushword\Newsletter\Service\AutomationRunner;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

#[Group('integration')]
final class AutomationRunnerTest extends AbstractNewsletterTestCase
{
    use MailerAssertionsTrait;

    /** @var list<array{delay: int, subject: string}> */
    private const array TWO_STEPS = [
        ['delay' => 0, 'subject' => 'Welcome'],
        ['delay' => 4320, 'subject' => 'Three days later'],
    ];

    private function runner(): AutomationRunner
    {
        return self::getContainer()->get(AutomationRunner::class);
    }

    /** The occurrences a contact source produces are enrollments, and only those. */
    private function enroll(Automation $automation): int
    {
        return $this->runner()->triggerOne($automation, new DateTimeImmutable())['enrolled'];
    }

    public function testEnrollmentIsIdempotent(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);

        self::assertSame(1, $this->enroll($automation));
        self::assertSame(0, $this->enroll($automation), 'a second tick must not start a second sequence');
        self::assertCount(1, $this->enrollments($automation));
    }

    public function testOnlySubscribedContactsAreEnrolled(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'in@example.tld');
        $this->createContact($audience, 'pending@example.tld', subscribed: false);

        self::assertSame(1, $this->enroll($this->createAutomation($audience, self::TWO_STEPS)));
    }

    /**
     * A drip leads to a mail, so a contact with no address is not enrolled in
     * one. Without this the sequence would enroll them and fail at every step,
     * writing a delivery row each time for a mail that could never be built.
     */
    public function testAContactWithNoAddressIsNeverEnrolled(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'in@example.tld');
        $this->createPhoneContact($audience, '+33612345678');

        self::assertSame(1, $this->enroll($this->createAutomation($audience, self::TWO_STEPS)));
    }

    public function testTriggerWhenNarrowsTheEnrollment(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'trek@example.tld', ['Hiking']);
        $this->createContact($audience, 'other@example.tld');

        $automation = $this->createAutomation($audience, self::TWO_STEPS, [
            ['field' => 'tag', 'op' => 'has', 'value' => 'Hiking'],
        ]);

        self::assertSame(1, $this->enroll($automation));
        self::assertSame('trek@example.tld', $this->enrollments($automation)[0]->contact->email);
    }

    /** The guard against mailing an entire existing base the day an automation is switched on. */
    public function testContactsRegisteredBeforeActiveFromAreNeverEnrolled(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'old@example.tld', registeredAt: new DateTimeImmutable('-30 days'));
        $this->createContact($audience, 'fresh@example.tld');

        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $automation->activeFrom = new DateTimeImmutable('-1 day');

        $this->entityManager->flush();

        self::assertSame(1, $this->enroll($automation));
        self::assertSame('fresh@example.tld', $this->enrollments($automation)[0]->contact->email);
    }

    /** Paused enrollments stay due, and are the oldest of all: they must not use up every pass. */
    public function testAPausedAutomationDoesNotHoldTheOthersBackAndResumesWhereItWas(): void
    {
        $audience = $this->createAudience();
        foreach (['a', 'b', 'c'] as $name) {
            $this->createContact($audience, $name.'@example.tld', registeredAt: new DateTimeImmutable('-1 hour'));
        }

        $paused = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Paused']]);
        $running = $this->createAutomation($audience, [['delay' => 30, 'subject' => 'Running']]);
        $paused->activeFrom = new DateTimeImmutable('-1 day');
        $running->activeFrom = $paused->activeFrom;
        self::assertSame([3, 3], [$this->enroll($paused), $this->enroll($running)]);
        $paused->enabled = false;
        $this->entityManager->flush();

        self::assertSame(3, $this->runner()->advance(3));
        self::assertSame(0, $this->runner()->advance(3));
        self::assertSame(['Running'], array_unique(array_map(
            static fn (RawMessage $message): string => $message instanceof Email ? (string) $message->getSubject() : '',
            self::getMailerMessages(),
        )));

        $paused->enabled = true;
        $this->entityManager->flush();
        self::assertSame(3, $this->runner()->advance(3));
    }

    public function testADisabledAutomationEnrollsNobody(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $automation->enabled = false;

        $this->entityManager->flush();

        self::assertSame(0, $this->enroll($automation));
    }

    public function testAnAutomationWithoutStepsEnrollsNobody(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');

        self::assertSame(0, $this->enroll($this->createAutomation($audience, [])));
    }

    public function testTheFirstStepGoesOutAndTheSecondIsScheduled(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $this->enroll($automation);

        self::assertSame(1, $this->runner()->advance(10));

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('Welcome', $email->getSubject());
        self::assertStringContainsString('List-Unsubscribe', $email->getHeaders()->toString());

        $enrollment = $this->enrollments($automation)[0];
        self::assertSame(1, $enrollment->position);
        self::assertSame(EnrollmentStatus::Active, $enrollment->status);
        self::assertGreaterThan(new DateTimeImmutable('+2 days'), $enrollment->nextRunAt);
    }

    /** A drip reads the claim off the automation its step belongs to. */
    public function testATransactionalAutomationDripsWithNoWayOffTheList(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $automation->transactional = true;

        $this->entityManager->flush();
        $this->enroll($automation);

        self::assertSame(1, $this->runner()->advance(10));

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringNotContainsString('List-Unsubscribe', $email->getHeaders()->toString());
        self::assertStringNotContainsString('/newsletter/unsubscribe/', (string) $email->getHtmlBody());
    }

    public function testAnAutomationCanHideItsPostalAddressAfterEnrollment(): void
    {
        $audience = $this->createAudience();
        $audience->postalAddress = '1 Test Street';
        $this->createContact($audience, 'reader@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $other = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Another email']]);
        $this->enroll($automation);
        $this->enroll($other);

        $enrollment = $this->enrollments($automation)[0];
        self::assertSame('1 Test Street', $enrollment->getSendContext()?->postalAddress);
        $automation->omitPostalAddress = true;
        $this->entityManager->flush();

        self::assertTrue($this->runner()->advanceOne($enrollment));
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringNotContainsString('1 Test Street', (string) $email->getHtmlBody());
        self::assertStringNotContainsString('1 Test Street', (string) $email->getTextBody());
        self::assertStringContainsString('/newsletter/unsubscribe/', (string) $email->getHtmlBody());
        self::assertStringContainsString('/newsletter/unsubscribe/', (string) $email->getTextBody());
        self::assertTrue($email->getHeaders()->has('List-Unsubscribe-Post'));

        self::assertTrue($this->runner()->advanceOne($this->enrollments($other)[0]));
        $otherEmail = self::getMailerMessage(1);
        self::assertInstanceOf(Email::class, $otherEmail);
        self::assertStringContainsString('1 Test Street', (string) $otherEmail->getHtmlBody());
        self::assertStringContainsString('1 Test Street', (string) $otherEmail->getTextBody());
    }

    /**
     * The occurrence lends its values to the steps, and they are frozen on the
     * enrollment: the last mail of a sequence quotes what the first one did.
     */
    public function testAStepQuotesWhatTheOccurrenceLent(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'new@example.tld');
        $contact->name = 'Robin';

        $this->entityManager->flush();

        $automation = $this->createAutomation($audience, [
            ['delay' => 0, 'subject' => 'Welcome {{ contact.name }}'],
            ['delay' => 4320, 'subject' => 'Still here, {{ contact.name }}?'],
        ]);
        $this->enroll($automation);
        $this->runner()->advance(10);

        self::assertSame('Welcome Robin', $this->lastMailSubject());

        // Renaming afterwards must not rewrite the sequence half-way through.
        $contact->name = 'Someone Else';
        $this->entityManager->flush();
        $this->makeDue($automation);
        $this->runner()->advance(10);

        self::assertSame('Still here, Robin?', $this->lastMailSubject());
    }

    /** A name nobody lent stays where it is, so a typo shows up instead of vanishing. */
    public function testAnUnknownPlaceholderIsLeftInTheSubject(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');
        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Hello {{ contact.firstName }}']]);

        $this->enroll($automation);
        $this->runner()->advance(10);

        self::assertSame('Hello {{ contact.firstName }}', $this->lastMailSubject());
    }

    public function testTheSecondRunSendsNothingUntilTheDelayHasElapsed(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $this->enroll($automation);
        $this->runner()->advance(10);

        self::assertSame(0, $this->runner()->advance(10));
    }

    public function testTheSequenceEndsAfterTheLastStep(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $this->enroll($automation);
        $this->runner()->advance(10);

        $this->makeDue($automation);

        self::assertSame(1, $this->runner()->advance(10));

        self::assertSame('Three days later', $this->lastMailSubject());
        self::assertSame(EnrollmentStatus::Done, $this->enrollments($automation)[0]->status);
    }

    public function testAStopConditionEndsTheSequence(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'buyer@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS, stopWhen: [
            ['field' => 'prop.lastBoughtProduct', 'op' => 'isSet'],
        ]);
        $this->enroll($automation);

        $contact->setCustomProperty('lastBoughtProduct', 'tmb');
        $this->entityManager->flush();

        self::assertSame(0, $this->runner()->advance(10));
        self::assertEmailCount(0);
        self::assertSame(EnrollmentStatus::Stopped, $this->enrollments($automation)[0]->status);
    }

    public function testUnsubscribingEndsTheSequence(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'leaving@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $this->enroll($automation);

        $contact->unsubscribe();
        $this->entityManager->flush();

        self::assertSame(0, $this->runner()->advance(10));
        self::assertEmailCount(0);
        self::assertSame(EnrollmentStatus::Stopped, $this->enrollments($automation)[0]->status);
    }

    /** Losing the address mid-sequence ends it the same way leaving does. */
    public function testLosingTheAddressEndsTheSequence(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'moving@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $this->enroll($automation);

        $contact->phone = '+33612345678';
        $contact->email = null;

        $this->entityManager->flush();

        self::assertSame(0, $this->runner()->advance(10));
        self::assertEmailCount(0);
        self::assertSame(EnrollmentStatus::Stopped, $this->enrollments($automation)[0]->status);
    }

    /** Disabling pauses: the enrollment keeps its place instead of being cancelled. */
    public function testADisabledAutomationHoldsItsEnrollments(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $this->enroll($automation);

        $automation->enabled = false;
        $this->entityManager->flush();

        self::assertSame(0, $this->runner()->advance(10));
        self::assertEmailCount(0);

        $enrollment = $this->enrollments($automation)[0];
        self::assertSame(EnrollmentStatus::Active, $enrollment->status);
        self::assertSame(0, $enrollment->position);
    }

    public function testEnrollmentIsScopedToTheAudience(): void
    {
        $audience = $this->createAudience();
        $other = $this->createAudience();
        $this->createContact($audience, 'mine@example.tld');
        $this->createContact($other, 'theirs@example.tld');

        self::assertSame(1, $this->enroll($this->createAutomation($audience, self::TWO_STEPS)));
    }

    /**
     * The ledger a sequence leaves behind: what went out, to whom, under which
     * subject — the step's own subject line can be edited afterwards.
     */
    public function testASentStepIsRecorded(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'new@example.tld');
        $contact->name = 'Robin';

        $this->entityManager->flush();

        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Welcome {{ contact.name }}']]);
        $this->enroll($automation);
        $this->runner()->advance(10);

        $deliveries = $this->deliveries($automation);
        self::assertCount(1, $deliveries);
        self::assertSame(RecipientState::Sent, $deliveries[0]->state);
        self::assertSame(0, $deliveries[0]->position, 'the row belongs to the step attempted, not to the next one');
        self::assertSame('Welcome Robin', $deliveries[0]->subject);
        self::assertSame($contact->id, $deliveries[0]->contact->id);
        self::assertNull($deliveries[0]->error);
    }

    /** Every step of a sequence leaves its own row, numbered as it was sent. */
    public function testEachStepLeavesItsOwnRow(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $this->enroll($automation);
        $this->runner()->advance(10);

        $this->makeDue($automation);
        $this->runner()->advance(10);

        self::assertSame([0, 1], array_map(
            static fn (AutomationDelivery $delivery): int => $delivery->position,
            $this->deliveries($automation),
        ));
    }

    /**
     * The sequence steps over a refused mail so one permanent failure cannot
     * block it forever — which makes this row the only lasting trace of it.
     */
    public function testARefusedStepIsRecordedAndTheSequenceMovesOn(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        // An unusable sender identity, frozen at enrollment: the mail cannot be built.
        $audience->fromEmail = 'not a valid address';
        $this->entityManager->flush();
        $this->enroll($automation);

        self::assertSame(0, $this->runner()->advance(10));

        $deliveries = $this->deliveries($automation);
        self::assertCount(1, $deliveries);
        self::assertSame(RecipientState::Failed, $deliveries[0]->state);
        self::assertNotNull($deliveries[0]->error);
        self::assertSame('Welcome', $deliveries[0]->subject);
        self::assertSame(1, $this->enrollments($automation)[0]->position);
    }

    /**
     * A placeholder can push a subject past the column it is recorded in — the
     * step's own is capped at 255, what it expands to is not. SQLite would keep
     * the overflow and MariaDB would refuse the row, losing the record of a mail
     * that did go out.
     */
    public function testASubjectTooLongForTheLedgerIsCutToFit(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'new@example.tld');
        $contact->name = str_repeat('a', 100);

        $this->entityManager->flush();

        $automation = $this->createAutomation($audience, [
            ['delay' => 0, 'subject' => str_repeat('b', 200).' {{ contact.name }}'],
        ]);
        $this->enroll($automation);
        $this->runner()->advance(10);

        self::assertSame(255, mb_strlen($this->deliveries($automation)[0]->subject));
    }

    /** A step nobody was sent — stopped, unsubscribed, paused — is not a delivery. */
    public function testAStoppedSequenceRecordsNothing(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'leaving@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $this->enroll($automation);

        $contact->unsubscribe();
        $this->entityManager->flush();

        $this->runner()->advance(10);

        self::assertSame([], $this->deliveries($automation));
    }

    public function testAdvanceOneSendsOnlyTheTargetAndFlushesItsProgress(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'first@example.tld');
        $this->createContact($audience, 'other@example.tld');
        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Welcome']]);
        $this->enroll($automation);
        [$target, $other] = $this->enrollments($automation);

        self::assertTrue($this->runner()->advanceOne($target));
        self::assertEmailCount(1);
        self::assertSame(EnrollmentStatus::Active, $other->status);
        self::assertSame(0, $other->position);
        self::assertSame('done', $this->entityManager->getConnection()->fetchOne(
            'SELECT status FROM newsletter_enrollment WHERE id = ?',
            [$target->id]
        ));
        self::assertFalse($this->runner()->advanceOne($target));
        self::assertEmailCount(1);
    }

    public function testAdvanceOneWaitsForTheDueDateAndAcceptsTheExactBoundary(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $automation = $this->createAutomation($audience, [['delay' => 60, 'subject' => 'Welcome']]);
        $this->enroll($automation);
        $target = $this->enrollments($automation)[0];
        self::assertFalse($this->runner()->advanceOne($target, $target->nextRunAt->modify('-1 second')));
        self::assertEmailCount(0);
        self::assertTrue($this->runner()->advanceOne($target, $target->nextRunAt));
        self::assertEmailCount(1);
    }

    public function testASaturatedMailTransportDefersTheSameStep(): void
    {
        $limiter = new RateLimiterFactory(['id' => 'smtp', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage());
        $limiter->create()->consume();
        $transport = new NullTransport()->setRateLimiterFactory($limiter);
        self::getContainer()->set(TransportInterface::class, new Transports(['default' => $transport]));

        $audience = $this->createAudience();
        $this->createContact($audience, 'paced@example.tld');
        $automation = $this->createAutomation($audience, self::TWO_STEPS);
        $this->enroll($automation);
        $enrollment = $this->enrollments($automation)[0];
        $originalDueAt = $enrollment->nextRunAt;

        self::assertFalse($this->runner()->advanceOne($enrollment, $originalDueAt));
        self::assertSame(0, $enrollment->position);
        self::assertGreaterThan($originalDueAt, $enrollment->nextRunAt);
        self::assertSame([], $this->deliveries($automation));

        $limiter->create()->reset();
        self::assertTrue($this->runner()->advanceOne($enrollment, $enrollment->nextRunAt));
        self::assertSame(1, $enrollment->position);
    }

    public function testAdvanceOneAppliesMailabilityAndDoesNotRestartAStoppedRun(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'reader@example.tld');
        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Welcome']]);
        $this->enroll($automation);
        $target = $this->enrollments($automation)[0];
        $contact->unsubscribe();
        $this->entityManager->flush();
        self::assertFalse($this->runner()->advanceOne($target));
        self::assertSame('contact_not_mailable', $target->stopReason);
        $contact->optIn(false);
        $this->entityManager->flush();
        self::assertFalse($this->runner()->advanceOne($target));
        self::assertEmailCount(0);
    }

    /** @return list<AutomationDelivery> */
    private function deliveries(Automation $automation): array
    {
        /** @var list<AutomationDelivery> $deliveries */
        $deliveries = $this->entityManager->getRepository(AutomationDelivery::class)
            ->findBy(['automation' => $automation], ['id' => 'ASC']);

        return $deliveries;
    }

    /** Messages accumulate across service calls in one test; the drip's latest is the last one. */
    private function lastMailSubject(): string
    {
        $messages = self::getMailerMessages();
        $last = end($messages);
        self::assertInstanceOf(Email::class, $last);

        return (string) $last->getSubject();
    }

    /** @return list<Enrollment> */
    private function enrollments(Automation $automation): array
    {
        /** @var list<Enrollment> $enrollments */
        $enrollments = $this->entityManager->getRepository(Enrollment::class)
            ->findBy(['automation' => $automation], ['id' => 'ASC']);

        return $enrollments;
    }

    /** Bring every active enrollment of an automation forward without waiting for the delay. */
    private function makeDue(Automation $automation): void
    {
        foreach ($this->enrollments($automation) as $enrollment) {
            $this->entityManager->detach($enrollment);
        }

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE newsletter_enrollment SET next_run_at = :when WHERE automation_id = :automation',
            ['when' => date('Y-m-d H:i:s', time() - 60), 'automation' => $automation->id],
        );
    }

    protected function tearDown(): void
    {
        // Contacts are purged by the base class; make sure nothing stays attached.
        $this->entityManager->clear();
        parent::tearDown();
    }
}
