<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Newsletter\Delivery\SendContext;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\AutomationStep;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\Contact;
use Pushword\Newsletter\Entity\DeliveryMessage;
use Pushword\Newsletter\Entity\InboxMessage;
use Pushword\Newsletter\Event\CampaignIssue;
use Pushword\Newsletter\Utm\UtmTag;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * Builds and hands one mail to the transport.
 *
 * Every message a subscribed contact receives carries `List-Unsubscribe` and
 * RFC 8058 one-click, so unsubscribing never depends on the recipient finding
 * the link in the body — and inboxes stop treating the mail as unattributed bulk.
 *
 * Unless it is declared transactional, which drops the link and the headers
 * together: the three places the way out is offered are governed by one value,
 * the unsubscribe URL, and a null one silences all three. A mail keeping the
 * header and losing the link, or the reverse, is worse than either.
 */
final readonly class NewsletterMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private MailRenderer $renderer,
        private LinkGenerator $linkGenerator,
        private SiteRegistry $siteRegistry,
        private TranslatorInterface $translator,
        private BounceSignature $bounceSignature,
        private TransportInterface $transport,
        private EntityManagerInterface $entityManager,
        private SenderProfileRegistry $senderProfiles,
    ) {
    }

    /** The attempt to be, for a caller that has to hold on to it before the mail leaves. */
    public function prepareCampaign(Campaign $campaign, Contact $contact): DeliveryMessage
    {
        $audience = $campaign->audience ?? $contact->audience;

        return new DeliveryMessage(
            $contact,
            $this->isTrackingAllowed($audience, $contact),
            campaign: $campaign,
            automation: $campaign->automation,
            stepId: $campaign->automationStepId,
            occurrenceId: $campaign->triggerSubjectId,
            trackingScopes: $this->renderer->trackingScopes(),
        );
    }

    /** Recipients share the campaign content and selected sender identity. */
    public function sendCampaign(Campaign $campaign, Contact $contact, ?DeliveryMessage $message = null): DeliveryMessage
    {
        $content = $campaign->contentFor($contact->locale);

        return $this->send(
            $campaign->audience ?? $contact->audience,
            $contact,
            $content['subject'],
            $content['bodyMarkdown'],
            $content['preheader'],
            UtmTag::forCampaign($campaign),
            $campaign,
            $message ?? $this->prepareCampaign($campaign, $contact),
            $this->senderProfiles->resolve($campaign),
        );
    }

    /**
     * The subject and the body arrive already rendered: what a step quotes comes
     * from the occurrence that enrolled this contact, which the caller holds and
     * this does not. Drips use the transport synchronously, bypassing Messenger.
     *
     * @param list<string> $untrackedUrls
     */
    public function sendStep(AutomationStep $step, Contact $contact, string $subject, string $bodyMarkdown, ?SendContext $sendContext = null, ?string $locale = null, array $untrackedUrls = [], ?int $occurrenceId = null, ?DeliveryMessage $message = null): DeliveryMessage
    {
        $automation = $step->automation;
        $audience = $automation->audience ?? $contact->audience;

        return $this->send(
            $audience,
            $contact,
            $subject,
            $bodyMarkdown,
            null,
            $automation instanceof Automation ? UtmTag::forStep($automation, $step) : null,
            $step,
            $message ?? new DeliveryMessage(
                $contact,
                $this->isTrackingAllowed($audience, $contact),
                automation: $automation,
                stepId: $step->getUtmId(),
                position: $step->position,
                occurrenceId: $occurrenceId,
                trackingScopes: $this->renderer->trackingScopes(),
            ),
            $sendContext,
            $locale,
            $untrackedUrls,
        );
    }

    /**
     * The double opt-in mail. It carries no unsubscribe header on purpose: the
     * contact is not subscribed yet, and doing nothing is already the opt-out.
     *
     * When the audience tracks clicks, the confirmation is also where the
     * contact's own consent is asked: two links, confirm-and-accept-tracking
     * put forward, plain confirm beneath it. One mail, one click, both answers.
     */
    public function sendConfirmation(Contact $contact): void
    {
        $audience = $contact->audience;
        $confirmUrl = $this->linkGenerator->confirmUrl($contact);
        $confirmTrackingUrl = $audience->clickTracking
            ? $this->linkGenerator->confirmUrl($contact, withClickTracking: true)
            : null;
        $trans = fn (string $key): string => $this->translator->trans(
            'newsletter.confirm.'.$key,
            [
                '%audience%' => $audience->name,
                '%host%' => $this->siteRegistry->get($audience->mainHost)->getMainHost(),
            ],
            null,
            $contact->locale,
        );
        $subject = $trans('subject');

        $text = null === $confirmTrackingUrl
            ? $confirmUrl
            : $trans('trackingHint')."\n\n".$trans('buttonTracking').":\n".$confirmTrackingUrl."\n\n".$trans('buttonPlain').":\n".$confirmUrl;

        $email = $this->baseEmail($audience, $contact)
            ->subject($subject)
            ->text($trans('body')."\n\n".$text."\n\n".$trans('ignore')."\n")
            ->html($this->renderer->confirmationHtml($audience, $contact, $subject, $confirmUrl, $confirmTrackingUrl));

        // Report transport refusal before the subscription is persisted.
        $this->transport->send($email);
    }

    /**
     * Preview a body by mailing a copy that touches no contact and no counter.
     *
     * The locale is what the test contact carries, so a translation is proofread
     * the way its readers will receive it — the chassis around the body is
     * translated in it too. Empty means the audience host's own language.
     */
    public function sendTest(Audience $audience, string $subject, string $bodyMarkdown, ?string $preheader, string $address, ?UtmTag $utmTag, string $locale = '', bool $transactional = false, ?string $emailLayout = null, ?SendContext $sendContext = null, ?string $replyTo = null): void
    {
        $email = $this->proof($audience, $subject, $bodyMarkdown, $preheader, $address, $utmTag, $locale, $transactional, $emailLayout, $sendContext, $replyTo);

        $this->mailer->send($email->subject('[TEST] '.$email->getSubject()));
    }

    /**
     * The newsletter as its readers will get it, below a note its author approves
     * it from. Built and not sent: the caller has its images to check first.
     *
     * @param array{approvalUrl: ?string, recipients: int, issues: list<CampaignIssue>, imagesOffline: bool} $state
     */
    public function approvalEmail(Campaign $campaign, Audience $audience, InboxMessage $message, array $state): Email
    {
        $locale = $this->siteRegistry->get($audience->mainHost)->locale;
        $content = $campaign->contentFor($locale);
        $email = $this->proof($audience, $content['subject'], $content['bodyMarkdown'], $content['preheader'], $message->sender, UtmTag::forCampaign($campaign), $locale, $campaign->isTransactional(), $campaign->emailLayout, $this->senderProfiles->resolve($campaign), $campaign->replyTo);

        $trans = fn (string $key, array $parameters = []): string => $this->translator->trans($key, $parameters, null, $locale);
        $notices = array_map(static fn (CampaignIssue $issue): string => $trans($issue->message), $state['issues']);
        if ($state['imagesOffline']) {
            $notices[] = $trans('newsletter.approval.mail.imagesOffline');
        }

        if ([] !== $message->unreadableImages) {
            $notices[] = $trans('newsletter.approval.mail.unreadableImages', ['%names%' => implode(', ', $message->unreadableImages)]);
        }

        if ([] !== $message->leftOutAttachments) {
            $notices[] = $trans('newsletter.approval.mail.leftOutAttachments', ['%names%' => implode(', ', $message->leftOutAttachments)]);
        }

        $context = ['approvalUrl' => $state['approvalUrl'], 'recipients' => $state['recipients'], 'notices' => $notices, 'locale' => $locale];
        $note = $this->renderer->approvalNote($audience, 'html', $context);
        $html = (string) $email->getHtmlBody();
        $withNote = preg_replace_callback('/<body\b[^>]*>/i', static fn (array $match): string => $match[0].$note, $html, 1, $count);

        // An out-of-office reply to the preview would come back as a newsletter.
        $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');

        return $email
            ->subject('['.$trans('newsletter.approval.mail.tag').'] '.$email->getSubject())
            ->text($this->renderer->approvalNote($audience, 'txt', $context)."\n".$email->getTextBody())
            // A site's own design may be a fragment, and the button must not be lost with it.
            ->html(1 === $count && null !== $withNote ? $withNote : $note.$html);
    }

    /** What a reader would receive, addressed to somebody who is not one. */
    private function proof(Audience $audience, string $subject, string $bodyMarkdown, ?string $preheader, string $address, ?UtmTag $utmTag, string $locale, bool $transactional, ?string $emailLayout, ?SendContext $sendContext, ?string $replyTo): Email
    {
        $contact = new Contact($audience, $address);
        $contact->name = 'Test';
        $contact->customProperties = ['firstName' => 'Test'];
        $contact->locale = '' !== trim($locale) ? $locale : $this->siteRegistry->get($audience->mainHost)->locale;

        // A test recipient has no persisted token, so the unsubscribe link would
        // 404. Point it at the site instead — the point is to read the body. A
        // transactional mail has no foot to proofread in the first place.
        $unsubscribeUrl = $transactional || $audience->transactional
            ? null
            : $this->linkGenerator->base($audience).'/';

        return $this->baseEmail($audience, $contact, $sendContext, $replyTo)
            ->subject($this->renderer->subject($subject, $contact))
            ->text($this->renderer->text($audience, $contact, $bodyMarkdown, $unsubscribeUrl, sendContext: $sendContext, emailLayout: $emailLayout))
            ->html($this->renderer->html($audience, $contact, $subject, $bodyMarkdown, $preheader, $unsubscribeUrl, $utmTag, sendContext: $sendContext, emailLayout: $emailLayout));
    }

    private function isTrackingAllowed(Audience $audience, Contact $contact): bool
    {
        return $audience->clickTracking && $contact->hasClickTrackingConsent() && [] !== $this->renderer->trackingScopes();
    }

    /** @param list<string> $untrackedUrls */
    private function send(Audience $audience, Contact $contact, string $subject, string $bodyMarkdown, ?string $preheader, ?UtmTag $utmTag, Campaign|AutomationStep $trackedMail, DeliveryMessage $message, ?SendContext $sendContext = null, ?string $locale = null, array $untrackedUrls = []): DeliveryMessage
    {
        $this->entityManager->persist($message);
        // Persist the correlation reference before anything reaches the transport.
        $this->entityManager->flush();

        try {
            $this->sendMessage($audience, $contact, $subject, $bodyMarkdown, $preheader, $utmTag, $trackedMail, $message, $sendContext, $locale, $untrackedUrls);
        } catch (RateLimitExceededException $exception) {
            // The transport did not attempt delivery. Leave no failed message behind.
            $this->entityManager->remove($message);
            $this->entityManager->flush();

            throw $exception;
        } catch (Throwable $throwable) {
            $message->fail($throwable::class);
            $this->entityManager->flush();

            throw $throwable;
        }

        $this->entityManager->flush();

        return $message;
    }

    /** @param list<string> $untrackedUrls */
    private function sendMessage(Audience $audience, Contact $contact, string $subject, string $bodyMarkdown, ?string $preheader, ?UtmTag $utmTag, Campaign|AutomationStep $trackedMail, DeliveryMessage $message, ?SendContext $sendContext, ?string $locale, array $untrackedUrls): void
    {
        if (true === $trackedMail->automation?->omitPostalAddress) {
            if ($sendContext instanceof SendContext) {
                $sendContext = SendContext::fromArray(array_replace($sendContext->toArray(), ['postalAddress' => null]));
            } else {
                $audience = clone $audience;
                $audience->postalAddress = null;
            }
        }

        $unsubscribeUrl = $this->isTransactional($audience, $trackedMail)
            ? null
            : $this->linkGenerator->unsubscribeUrl($contact, $sendContext?->mainHost, $sendContext?->systemLinkBaseUrl, $message->reference);

        $email = $this->baseEmail($audience, $contact, $sendContext, $trackedMail instanceof Campaign ? $trackedMail->replyTo : null)
            ->subject($this->renderer->subject($subject, $contact))
            ->text($this->renderer->text($audience, $contact, $bodyMarkdown, $unsubscribeUrl, $sendContext, $trackedMail->emailLayout, $locale))
            ->html($this->renderer->html($audience, $contact, $subject, $bodyMarkdown, $preheader, $unsubscribeUrl, $utmTag, $trackedMail, $sendContext, $locale, $untrackedUrls, $trackedMail->emailLayout, $message->reference));

        $message->identify(trim($email->getHeaders()->get('Message-ID')?->getBodyAsString() ?? throw new LogicException('Missing message identity.'), '<> '));
        $email->getHeaders()->addTextHeader('X-Pushword-Newsletter-Message', $message->reference);

        if (null !== $unsubscribeUrl) {
            $headers = $email->getHeaders();
            $headers->addTextHeader('List-Unsubscribe', '<'.$unsubscribeUrl.'>');
            $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }

        $this->entityManager->flush();

        // Both kinds of send are synchronous: a queued command is not transport acceptance.
        $sent = $this->transport->send($email);
        if (! $sent instanceof SentMessage) {
            throw new LogicException('The newsletter transport rejected the message.');
        }

        $message->accept($sent->getMessageId());
    }

    /**
     * Whether this mail goes out with no way off the list. Asked of the audience
     * the caller resolved as well as of the mail, because the two differ in the
     * one case that matters: a mail carrying no audience of its own is sent under
     * the contact's, and that is then the audience whose rule applies.
     */
    private function isTransactional(Audience $audience, Campaign|AutomationStep $mail): bool
    {
        if ($audience->transactional) {
            return true;
        }

        return $mail instanceof Campaign
            ? $mail->isTransactional()
            : true === $mail->automation?->isTransactional();
    }

    private function baseEmail(Audience $audience, Contact $contact, ?SendContext $sendContext = null, ?string $replyTo = null): Email
    {
        // Whoever got here already asked `isMailable()`; saying which contact
        // slipped through beats a TypeError on a null address.
        $to = $contact->email ?? throw new LogicException('Contact #'.($contact->id ?? '?').' has no email address.');

        $email = new Email()
            ->from(new Address($sendContext->fromEmail ?? $audience->fromEmail, $sendContext->fromName ?? $audience->fromName))
            ->to(new Address($to, $contact->name));

        // Stamped here rather than per kind of mail, so that everything this
        // class hands to the transport comes back provable: a bounce on a
        // confirmation is as good a reason to drop an address as one on a
        // campaign. Symfony only generates a Message-ID when none is set.
        $email->getHeaders()->addIdHeader(
            'Message-ID',
            $this->bounceSignature->messageId($to, $sendContext->fromEmail ?? $audience->fromEmail),
        );

        $replyTo ??= $sendContext instanceof SendContext ? $sendContext->replyTo : $audience->replyTo;
        if (null !== $replyTo) {
            $email->replyTo($replyTo);
        }

        return $email;
    }
}
