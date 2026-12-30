<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Pushword\Newsletter\Delivery\SendContext;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\AutomationDelivery;
use Pushword\Newsletter\Entity\AutomationStep;
use Pushword\Newsletter\Entity\DeliveryMessage;
use Pushword\Newsletter\Entity\Enrollment;
use Pushword\Newsletter\Entity\TriggerLog;
use Pushword\Newsletter\Enum\RecipientState;
use Pushword\Newsletter\Event\AutomationDeliveryResult;
use Pushword\Newsletter\Event\PrepareAutomationDelivery;
use Pushword\Newsletter\Repository\AutomationRepository;
use Pushword\Newsletter\Repository\CampaignRepository;
use Pushword\Newsletter\Repository\EnrollmentRepository;
use Pushword\Newsletter\Repository\TriggerLogRepository;
use Pushword\Newsletter\Segment\SegmentException;
use Pushword\Newsletter\Segment\SegmentResolver;
use Pushword\Newsletter\Trigger\BroadcastScheduler;
use Pushword\Newsletter\Trigger\PlaceholderRenderer;
use Pushword\Newsletter\Trigger\TriggerSource;
use Pushword\Newsletter\Trigger\TriggerSourceRegistry;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Runs every automation: asks each one's source what newly happened, starts the
 * sequence at it, and moves along the sequences already under way.
 *
 * Idempotent by construction. An occurrence is handled once because handling it
 * writes a {@see TriggerLog} row, and the source is asked to exclude what that
 * table already holds — so a tick that runs twice, or overlaps a previous one,
 * cannot start a second sequence for the same subject.
 */
final readonly class AutomationRunner
{
    public function __construct(
        private TriggerSourceRegistry $sources,
        private AutomationRepository $automationRepository,
        private TriggerLogRepository $logRepository,
        private EnrollmentRepository $enrollmentRepository,
        private CampaignRepository $campaignRepository,
        private SegmentResolver $segmentResolver,
        private BroadcastScheduler $broadcastScheduler,
        private PlaceholderRenderer $renderer,
        private EntityManagerInterface $entityManager,
        private NewsletterMailer $mailer,
        private LoggerInterface $logger,
        private EventDispatcherInterface $eventDispatcher,
        private MailServer $mailServer,
    ) {
    }

    /**
     * Start every sequence that newly has something to start it.
     *
     * @return array{enrolled: int, scheduled: int}
     */
    public function trigger(DateTimeImmutable $now): array
    {
        $enrolled = 0;
        $scheduled = 0;

        foreach ($this->automationRepository->findEnabled() as $automation) {
            $report = $this->triggerOne($automation, $now);
            $enrolled += $report['enrolled'];
            $scheduled += $report['scheduled'];
        }

        return ['enrolled' => $enrolled, 'scheduled' => $scheduled];
    }

    /** @return array{enrolled: int, scheduled: int} */
    public function triggerOne(Automation $automation, DateTimeImmutable $now): array
    {
        $none = ['enrolled' => 0, 'scheduled' => 0];
        $source = $this->sources->for($automation);

        // An automation with no steps is being written, not switched on. Handling
        // its occurrences would mark them done and mail nothing, so the steps
        // added an hour later would have nothing left to react to.
        if (! $automation->enabled || ! $source instanceof TriggerSource || ! $automation->audience instanceof Audience || 0 === $automation->countSteps()) {
            return $none;
        }

        try {
            $occurrences = $source->occurrences($automation, $now);
        } catch (SegmentException $segmentException) {
            // A rule nobody can fix from here — hand-edited, or left behind by a
            // grammar change. The automation stays quiet rather than failing the
            // whole tick, and says so once per run.
            $this->logger->error('Newsletter automation has an unreadable trigger rule.', [
                'automation' => $automation->id,
                'source' => $automation->source,
                'error' => $segmentException->getMessage(),
            ]);

            return $none;
        }

        $enrolled = 0;
        $scheduled = 0;

        foreach ($occurrences as $occurrence) {
            if (null !== $occurrence->contact) {
                $this->entityManager->persist(new Enrollment(
                    $occurrence->contact,
                    $automation,
                    $occurrence->occurredAt->modify('+'.$automation->delayToStep(0).' minutes'),
                    $occurrence->subjectId,
                    $occurrence->placeholders,
                    $occurrence->locale ?? $occurrence->contact->locale,
                    $occurrence->sendContext ?? SendContext::fromAudience($automation->audience),
                ));
                ++$enrolled;
            } else {
                $scheduled += \count($this->broadcastScheduler->schedule($automation, $occurrence));
            }

            $this->entityManager->persist(new TriggerLog($automation, $occurrence->subjectId));
        }

        if ($enrolled > 0 || $scheduled > 0) {
            $this->entityManager->flush();
        }

        return ['enrolled' => $enrolled, 'scheduled' => $scheduled];
    }

    /**
     * Drop the campaigns whose subject stopped deserving them during the delay —
     * a page unpublished the evening it was announced.
     *
     * Only campaigns that have not been armed are considered: past that point the
     * recipients are frozen and some of the mails are already out.
     *
     * @return int the number of campaigns cancelled
     */
    public function cancelStale(): int
    {
        $cancelled = 0;

        foreach ($this->campaignRepository->findPendingTriggered() as $campaign) {
            $automation = $campaign->automation;
            $subjectId = $campaign->triggerSubjectId;
            if (null === $automation) {
                continue;
            }

            if (null === $subjectId) {
                continue;
            }

            if ($this->stillDeserved($automation, $subjectId)) {
                continue;
            }

            $this->entityManager->remove($campaign);
            ++$cancelled;

            // The marker goes with it, but only while nothing has gone out yet:
            // should the page be published again, that publication deserves the
            // mail this one was about to get. Once a step has been armed the
            // subject has been announced, and re-announcing it is not a fix.
            $log = $this->logRepository->findFor($automation, $subjectId);

            if ($log instanceof TriggerLog && ! $this->campaignRepository->hasArmed($automation, $subjectId)) {
                $this->entityManager->remove($log);
            }
        }

        if ($cancelled > 0) {
            $this->entityManager->flush();
        }

        return $cancelled;
    }

    /**
     * An automation whose source is gone answers yes: a bundle being uninstalled
     * is not a reason to cancel the mails its automations already scheduled.
     */
    private function stillDeserved(Automation $automation, int $subjectId): bool
    {
        return $this->sources->for($automation)?->stillMatches($subjectId) ?? true;
    }

    /**
     * Send the drip steps that are due, up to `$budget` mails.
     *
     * @return int the number of mails handed to the transport
     */
    public function advance(int $budget): int
    {
        if ($budget < 1) {
            return 0;
        }

        $now = new DateTimeImmutable();
        $enrollments = $this->enrollmentRepository->findDue($now, $budget);

        // Asked before the first one: a subscriber to PrepareAutomationDelivery
        // may reserve its subject for good, and a server that is down must not
        // cost anybody the only mail that reservation allows.
        if ([] !== $enrollments && ! $this->mailServer->isReady()) {
            return 0;
        }

        $sent = 0;

        foreach ($enrollments as $enrollment) {
            $state = $this->send($enrollment, $now);

            // Written one by one: what is delivered must not wait for the rest of the pass.
            $this->entityManager->flush();

            if (RecipientState::Sent === $state) {
                ++$sent;
            }

            if (RecipientState::Failed === $state && ! $this->mailServer->isReady()) {
                break;
            }
        }

        return $sent;
    }

    /** Deliver only this active, due enrollment, using the same guards as a tick. */
    public function advanceOne(Enrollment $enrollment, ?DateTimeImmutable $now = null): bool
    {
        $now ??= new DateTimeImmutable();
        if (! $enrollment->isActive() || $enrollment->nextRunAt > $now || ! $this->mailServer->isReady()) {
            return false;
        }

        $state = $this->send($enrollment, $now);
        $this->entityManager->flush();

        return RecipientState::Sent === $state;
    }

    /** @return RecipientState|null what the transport answered, null when nothing was handed to it */
    private function send(Enrollment $enrollment, DateTimeImmutable $now): ?RecipientState
    {
        $automation = $enrollment->automation;
        $contact = $enrollment->contact;

        // A disabled automation is paused, not cancelled: its enrollments wait.
        if (! $automation->enabled) {
            return null;
        }

        if (! $contact->isMailable()) {
            $enrollment->stop('contact_not_mailable');

            return null;
        }

        $stopWhen = $automation->stopWhen;
        if ([] !== $stopWhen && $this->segmentResolver->matches($contact, $stopWhen)) {
            $enrollment->stop('stop_condition_matched');

            return null;
        }

        $step = $automation->getStep($enrollment->position);
        if (! $step instanceof AutomationStep) {
            $enrollment->finish();

            return null;
        }

        // Late values are body-only: the ledger records the frozen subject and
        // must never retain an authentication URL supplied during preparation.
        $subject = $this->renderer->renderSubject($step->subject, $enrollment->placeholders);

        $interrupted = $this->interrupted($enrollment);
        if ($interrupted instanceof DeliveryMessage) {
            $failure = $interrupted->acceptedAt instanceof DateTimeImmutable
                ? null
                : $interrupted->transportError ?? DeliveryMessage::INTERRUPTED;

            return $this->conclude($enrollment, $now, $subject, $interrupted, $failure);
        }

        $error = null;
        $message = null;

        try {
            $source = $this->sources->for($automation);
            if (! $source instanceof TriggerSource) {
                $enrollment->stop('source_unavailable');

                return null;
            }

            if (! $source->stillMatches($enrollment->subjectId)) {
                $enrollment->stop('subject_no_longer_matches');

                return null;
            }

            $preparation = new PrepareAutomationDelivery($enrollment, $step);
            $this->eventDispatcher->dispatch($preparation);
            if (null !== $preparation->vetoReason) {
                $enrollment->stop($preparation->vetoReason);

                return null;
            }

            $message = new DeliveryMessage(
                $contact,
                ($automation->audience ?? $contact->audience)->clickTracking && $contact->hasClickTrackingConsent(),
                automation: $automation,
                stepId: $step->getUtmId(),
                position: $step->position,
                occurrenceId: $enrollment->subjectId
            );
            $this->mailer->sendStep(
                $step,
                $contact,
                $subject,
                $this->renderer->render($step->bodyMarkdown, array_replace($enrollment->placeholders, $preparation->placeholders)),
                $enrollment->getSendContext(),
                $enrollment->locale,
                $preparation->untrackedUrls,
                $enrollment->subjectId,
                $message,
            );
        } catch (RateLimitExceededException $exception) {
            $enrollment->deferUntil($exception->getRetryAfter());

            return null;
        } catch (Throwable $throwable) {
            // Exceptions may contain the rendered mail or a sensitive URL. Keep
            // only the type; the application owns any private diagnostic detail.
            $error = $throwable::class;
            $this->logger->error('Newsletter step could not be delivered.', [
                'automation' => $automation->id,
                'step' => $step->position,
                'contact' => $contact->id,
                'error' => $error,
            ]);
        }

        return $this->conclude($enrollment, $now, $subject, $message, $error);
    }

    /**
     * The attempt a dead pass left behind for this very step. An enrollment moves
     * on once its result is written, so finding one means that never happened —
     * and that the mail may already be in the inbox.
     */
    private function interrupted(Enrollment $enrollment): ?DeliveryMessage
    {
        $message = $this->entityManager->getRepository(DeliveryMessage::class)->findOneBy([
            'contact' => $enrollment->contact,
            'automation' => $enrollment->automation,
            'occurrenceId' => $enrollment->subjectId,
            'position' => $enrollment->position,
        ], ['id' => 'DESC']);

        // An older one belongs to an enrollment since deleted, and this one starts over.
        return $message instanceof DeliveryMessage && $message->attemptedAt >= $enrollment->enrolledAt ? $message : null;
    }

    /** Write down how the step ended, then move to the next one: a refusal does not hold a sequence back. */
    private function conclude(Enrollment $enrollment, DateTimeImmutable $now, string $subject, ?DeliveryMessage $message, ?string $error): RecipientState
    {
        $delivery = null === $error
            ? AutomationDelivery::sent($enrollment, $subject)
            : AutomationDelivery::failed($enrollment, $subject, $error);
        $delivery->message = $message;

        $this->entityManager->persist($delivery);

        // A failing observer cannot turn an accepted transport submission into
        // a failed send or cause it to be resubmitted on the next tick.
        try {
            $this->eventDispatcher->dispatch(new AutomationDeliveryResult($enrollment, $delivery));
        } catch (Throwable $throwable) {
            $enrollment->stop('result_notification_failed');
            $this->logger->error('Newsletter delivery result could not be recorded by an observer.', [
                'automation' => $enrollment->automation->id,
                'error' => $throwable::class,
            ]);

            return $delivery->state;
        }

        $next = $enrollment->automation->getStep($enrollment->position + 1);
        $enrollment->advance($now->modify('+'.($next->delayMinutes ?? 0).' minutes'));

        return $delivery->state;
    }
}
