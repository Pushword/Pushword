<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\CampaignRecipient;
use Pushword\Newsletter\Entity\DeliveryMessage;
use Pushword\Newsletter\Enum\CampaignCounter;
use Pushword\Newsletter\Repository\CampaignRecipientRepository;
use Pushword\Newsletter\Repository\CampaignRepository;
use Pushword\Newsletter\Segment\SegmentResolver;
use Pushword\Newsletter\Sms\SmsCampaignSender;
use Pushword\Newsletter\Validation\CampaignPreflight;
use Pushword\Newsletter\Validation\CampaignValidationFailed;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Throwable;

/**
 * Materialises a campaign's recipients, then drains them at the configured
 * cadence.
 *
 * Pacing is derived from the last mail actually sent rather than from a sleep:
 * the tick can therefore return immediately, and a campaign resumes at the right
 * rate whether the previous run finished, crashed or was killed mid-drain.
 */
final readonly class CampaignSender
{
    public const string TICK_LOCK = 'pushword_newsletter_tick';

    public function __construct(
        private SegmentResolver $segmentResolver,
        private CampaignRecipientRepository $recipientRepository,
        private CampaignRepository $campaignRepository,
        private EntityManagerInterface $entityManager,
        private NewsletterMailer $mailer,
        private CampaignPreflight $preflight,
        private SmsCampaignSender $sms,
        private LockFactory $lockFactory,
        private MailServer $mailServer,
    ) {
    }

    /** Explicit send: a future date schedules delivery, otherwise it starts now. */
    public function send(Campaign $campaign): int
    {
        if ($campaign->scheduledAt instanceof DateTimeImmutable && $campaign->scheduledAt > new DateTimeImmutable()) {
            $this->schedule($campaign, $campaign->scheduledAt);

            return 0;
        }

        return $this->arm($campaign);
    }

    public function schedule(Campaign $campaign, DateTimeImmutable $when): void
    {
        $this->assertSendable($campaign, $when);
        $campaign->schedule($when);
        $this->entityManager->flush();
    }

    private function assertSendable(Campaign $campaign, ?DateTimeImmutable $when = null): void
    {
        if (! $campaign->isDraft() && ! $campaign->isScheduled()) {
            throw new LogicException('Only a draft or scheduled campaign can be armed.');
        }

        if ($when instanceof DateTimeImmutable) {
            $campaign->scheduledAt = $when;
        }

        $this->checkBeforeDelivery($campaign);
    }

    public function setPaused(Campaign $campaign, bool $paused, ?int $expectedVersion = null): void
    {
        // A tick can already hold a campaign and its pending recipients in memory.
        $lock = $this->lockFactory->createLock(self::TICK_LOCK);
        if (! $lock->acquire()) {
            throw new LogicException('newsletter.campaign.flash.deliveryBusy');
        }

        try {
            $this->entityManager->refresh($campaign);
            if (null !== $expectedVersion) {
                $this->entityManager->lock($campaign, LockMode::OPTIMISTIC, $expectedVersion);
            }

            if ($paused ? ! $campaign->isSending() : ! $campaign->isPaused()) {
                throw new LogicException('newsletter.campaign.flash.deliveryStatusChanged');
            }

            if (! $paused) {
                $this->checkBeforeDelivery($campaign);
            }

            $campaign->setPaused($paused);
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
    }

    private function checkBeforeDelivery(Campaign $campaign): void
    {
        try {
            $this->preflight->assertCanSend($campaign);
        } catch (CampaignValidationFailed $campaignValidationFailed) {
            $campaign->recordSendIssues($campaignValidationFailed->issues);
            if ($campaign->isScheduled()) {
                $campaign->revertToDraft();
            }

            $this->entityManager->flush();

            throw $campaignValidationFailed;
        }

        $campaign->recordSendIssues([]);
    }

    /**
     * Freeze the audience into recipient rows and open the send.
     *
     * @return int the number of recipients the campaign will reach
     */
    public function arm(Campaign $campaign): int
    {
        $this->assertSendable($campaign);
        $audience = $campaign->audience ?? throw new LogicException('Campaign has no audience.');

        $already = array_flip($this->recipientRepository->contactIds($campaign));
        $count = 0;

        // Only who can be reached: a contact the site knows by phone alone
        // consented, and is simply not a recipient of anything sent by mail.
        foreach ($this->segmentResolver->mailableContacts($audience, $campaign->segment) as $contact) {
            if (null !== $contact->id && isset($already[$contact->id])) {
                continue;
            }

            $this->entityManager->persist(new CampaignRecipient($campaign, $contact));
            ++$count;
        }

        $this->sms->queue($campaign);
        $campaign->markSending($count + \count($already));
        $this->entityManager->flush();

        return $campaign->recipientCount;
    }

    /**
     * Send what the cadence allows, up to `$budget` mails.
     *
     * @return int the number of mails handed to the transport
     */
    public function drain(Campaign $campaign, int $budget): int
    {
        if ($budget < 1 || ! $campaign->isSending()) {
            return 0;
        }

        $allowance = min($budget, $this->allowance($campaign));
        if ($allowance < 1) {
            return 0;
        }

        $recipients = $this->recipientRepository->findPending($campaign, $allowance);
        if ([] !== $recipients && ! $this->mailServer->isReady()) {
            return 0;
        }

        $sent = 0;
        foreach ($recipients as $recipient) {
            $contact = $recipient->contact;

            if ($recipient->message instanceof DeliveryMessage) {
                $this->settleInterrupted($campaign, $recipient, $recipient->message);

                continue;
            }

            // Consent — or the address itself — can change between arming and
            // sending; the ledger records that we chose not to send, which is
            // not a delivery failure.
            if (! $contact->isMailable()) {
                $recipient->markSkipped();

                continue;
            }

            // Saved with the message, before the mail leaves: a pass that dies
            // from here on leaves a trace instead of a recipient to mail again.
            $recipient->message = $this->mailer->prepareCampaign($campaign, $contact);

            try {
                $this->mailer->sendCampaign($campaign, $contact, $recipient->message);
            } catch (RateLimitExceededException) {
                $recipient->message = null;

                break;
            } catch (Throwable $throwable) {
                $recipient->message = null;
                $recipient->markFailed($throwable->getMessage());
                $this->record($campaign, CampaignCounter::Failed);
                if (! $this->mailServer->isReady()) {
                    break;
                }

                continue;
            }

            $recipient->markSent();
            $this->record($campaign, CampaignCounter::Sent);
            ++$sent;
        }

        $this->entityManager->flush();

        if (0 === $this->recipientRepository->countPending($campaign) && ! $this->sms->hasPending($campaign)) {
            $campaign->markSent();
            $this->entityManager->flush();
        }

        return $sent;
    }

    /** Saved at once: what is already delivered must not wait for the next mail to be written down. */
    private function record(Campaign $campaign, CampaignCounter $counter): void
    {
        $this->entityManager->wrapInTransaction(fn () => $this->campaignRepository->increment($campaign, $counter));
    }

    /**
     * A pass died between handing this mail over and writing the result. It is
     * never sent again: unless the transport is known to have taken it, nobody
     * can tell whether it left, and a missing mail is better than a second one.
     */
    private function settleInterrupted(Campaign $campaign, CampaignRecipient $recipient, DeliveryMessage $message): void
    {
        if ($message->acceptedAt instanceof DateTimeImmutable) {
            $recipient->markSent();
            $this->record($campaign, CampaignCounter::Sent);

            return;
        }

        $recipient->message = null;
        $recipient->markFailed($message->transportError ?? DeliveryMessage::INTERRUPTED);
        $this->record($campaign, CampaignCounter::Failed);
    }

    /**
     * How many mails the cadence permits right now. The first mail of a campaign
     * goes out alone: without a previous send there is no elapsed time to divide,
     * and one mail is what the cadence would have allowed anyway.
     */
    private function allowance(Campaign $campaign): int
    {
        $last = $this->recipientRepository->lastSentAt($campaign);

        if (! $last instanceof DateTimeImmutable) {
            return 1;
        }

        $elapsed = time() - $last->getTimestamp();

        return max(0, intdiv($elapsed, $campaign->getEffectiveRateSeconds()));
    }
}
