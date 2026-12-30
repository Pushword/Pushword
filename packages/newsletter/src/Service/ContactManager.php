<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\CampaignRecipient;
use Pushword\Newsletter\Entity\Contact;
use Pushword\Newsletter\Entity\ContactEvent;
use Pushword\Newsletter\Entity\DeliveryMessage;
use Pushword\Newsletter\Enum\CampaignCounter;
use Pushword\Newsletter\Enum\RecipientState;
use Pushword\Newsletter\Repository\AutomationDeliveryRepository;
use Pushword\Newsletter\Repository\CampaignRecipientRepository;
use Pushword\Newsletter\Repository\CampaignRepository;
use Pushword\Newsletter\Repository\ContactRepository;
use Pushword\Newsletter\Repository\EnrollmentRepository;

/**
 * The single place a contact's consent changes.
 *
 * Subscribing is idempotent: a second submission of an address already on the
 * list updates what it knows about the person and never re-opens a confirmation
 * they already answered. Leaving is terminal until the person opts in again.
 *
 * Because it is the single place, it is also where the history is written: every
 * method below that moves a subscription appends a {@see ContactEvent}, so the
 * dates on the contact stay the current state and the ledger keeps what they
 * overwrite. Each takes the provenance of *that* act — the page, the link, the
 * editor, the API, the bounce mailbox — rather than reusing the opt-in's, which
 * would date the evidence to the wrong moment.
 */
final readonly class ContactManager
{
    public function __construct(
        private ContactRepository $contactRepository,
        private CampaignRecipientRepository $recipientRepository,
        private AutomationDeliveryRepository $deliveryRepository,
        private EnrollmentRepository $enrollmentRepository,
        private CampaignRepository $campaignRepository,
        private EntityManagerInterface $entityManager,
        private NewsletterMailer $mailer,
        private SiteRegistry $siteRegistry,
    ) {
    }

    /**
     * @param string[] $interests values already filtered against the audience vocabulary
     *
     * @throws InvalidArgumentException when neither an address nor a number is given
     */
    public function subscribe(
        Audience $audience,
        ?string $email = null,
        ?string $name = null,
        ?string $locale = null,
        array $interests = [],
        ?string $source = null,
        ?string $optinHost = null,
        ?string $optinIp = null,
        ?bool $requireDoubleOptIn = null,
        ?string $phone = null,
    ): Contact {
        $contact = $this->prepareContact($audience, $email, $phone, $name, $locale);
        $requireDoubleOptIn ??= $audience->requireDoubleOptIn;

        foreach ($interests as $interest) {
            $contact->addTag($interest);
        }

        // Provenance is written on the first opt-in and on any re-opt-in, never
        // on a repeat submission by someone already subscribed: the evidence
        // must point at the moment consent was actually given. Which is also why
        // a repeat submission appends no row — nothing about the consent moved.
        $reopening = ! $contact->isSubscribed();
        if ($reopening) {
            $contact->source = $source;
            $contact->optinHost = $optinHost;
            $contact->optinIp = $optinIp;
            $contact->optIn($requireDoubleOptIn);
            $this->entityManager->persist(ContactEvent::optIn($contact, $source, $optinHost, $optinIp));
        }

        // Send before flushing: a transport refusing the address (a typo most
        // often) must not leave a pending contact no confirmation ever reached.
        if ($reopening && $contact->isPending()) {
            $this->mailer->sendConfirmation($contact);
        }

        $this->entityManager->flush();

        return $contact;
    }

    /** Import identity data without changing an existing contact's consent or sending mail. */
    public function importProspect(
        Audience $audience,
        ?string $email = null,
        ?string $name = null,
        ?string $locale = null,
        ?string $source = null,
        ?string $phone = null,
    ): Contact {
        $contact = $this->prepareContact($audience, $email, $phone, $name, $locale);
        if (null === $contact->id) {
            $contact->source = $source;
        }

        $this->entityManager->flush();

        return $contact;
    }

    private function prepareContact(Audience $audience, ?string $email, ?string $phone, ?string $name, ?string $locale): Contact
    {
        $email = null !== $email && '' !== trim($email) ? $email : null;
        $phone = Contact::normalizePhone($phone);

        if (null === $email && null === $phone) {
            throw new InvalidArgumentException('A contact needs an email address or a phone number.');
        }

        // The address identifies the person when there is one: somebody already
        // on the list who now gives their number gains it, rather than a row.
        $contact = null !== $email
            ? $this->contactRepository->findOneByEmail($audience, $email)
            : $this->contactRepository->findOneByPhone($audience, $phone);

        // Wherever the number is about to land — on a row being created as much
        // as on one already there — it has to be free. A new row skipping the
        // check reaches the unique index instead, and a driver exception is not
        // an answer a caller can act on.
        if (null !== $phone && (! $contact instanceof Contact || $phone !== $contact->phone)) {
            $this->assertPhoneIsFree($audience, $phone, $contact);
        }

        if (! $contact instanceof Contact) {
            $contact = new Contact($audience, $email, $phone);
            $this->entityManager->persist($contact);
        } elseif (null !== $phone && $phone !== $contact->phone) {
            // The consent named the number it was given for.
            $contact->smsConsentAt = null;
            $contact->phone = $phone;
        }

        if (null !== $name && '' !== trim($name)) {
            $contact->name = $name;
        }

        if (null !== $locale && '' !== trim($locale)) {
            $contact->locale = $locale;
        }

        // Nothing said which language this person reads — an API import rarely
        // knows. The audience's host answers it, the way a page takes its locale
        // from the host it belongs to.
        if ('' === $contact->locale) {
            $contact->locale = $this->siteRegistry->get($audience->mainHost)->locale;
        }

        return $contact;
    }

    /**
     * Carry a live subscription onto a second list, when an audience is split in
     * two.
     *
     * Two planes, and confusing them is how a partition destroys evidence. The
     * **state** is the origin's: the date the consent was given, where it came
     * from, the click-tracking consent that went with it. The partition divides
     * that consent, it does not renew it, and stamping today's date on the new
     * row would erase the only date worth producing. The **ledger** gets a line
     * dated today, naming the list it came from — because the act performed
     * today is the making of a row, and nobody consented to anything.
     *
     * `$target` is an audience somebody already created: its name, its host, its
     * sender, its double opt-in rule and its vocabulary are a dozen editorial
     * decisions, taken once on a screen and not improvised inside a loop.
     *
     * Idempotent, because a switch-over is re-run — interrupted, resumed, aimed
     * at a subset. A row already on the second list comes back untouched
     * *whatever its status*: somebody who left the second list has left it, and
     * a second pass must not raise them from it.
     *
     * A long run owes one thing back: it resolves its subscribed set up front,
     * so somebody leaving while it is still going will throw on their turn. That
     * is the right outcome — no row should be made for them — so re-check
     * {@see Contact::isSubscribed()} just before the call and count the skips.
     *
     * @throws InvalidArgumentException when the subscription is not a live one, or when the
     *                                  target is the list the contact is already on
     */
    public function splitFrom(Contact $origin, Audience $target): Contact
    {
        if (! $origin->isSubscribed()) {
            throw new InvalidArgumentException(\sprintf('Contact #%s is %s: only a live subscription can be carried to another list.', $origin->id ?? '?', $origin->getStatusLabel()));
        }

        if ($origin->audience->id === $target->id) {
            throw new InvalidArgumentException('A contact cannot be split onto the list it is already on.');
        }

        $existing = null !== $origin->email
            ? $this->contactRepository->findOneByEmail($target, $origin->email)
            : $this->contactRepository->findOneByPhone($target, (string) $origin->phone);

        if ($existing instanceof Contact) {
            return $existing;
        }

        $contact = Contact::splitFrom($origin, $target);

        // What the second list has a word for, and nothing else: a tag says what
        // somebody is on *this* list for, and the origin's vocabulary is its own.
        foreach ($target->filterInterests($origin->getTagList()) as $interest) {
            $contact->addTag($interest);
        }

        $this->entityManager->persist($contact);
        $this->entityManager->persist(ContactEvent::split($contact, $origin->audience->slug));
        $this->entityManager->flush();

        return $contact;
    }

    /**
     * A number already held by somebody else in the audience is refused, not
     * moved and not taken over.
     *
     * The two rows may well be one person — that is exactly why the site is
     * adding the number. Joining them means deciding which consent record
     * survives, which token the live unsubscribe links keep working with, and
     * what happens to two ledgers of campaigns and enrollments. It is an
     * operation somebody performs deliberately — {@see ContactMerger}, which the
     * admin and the API both offer once this refusal has been read — and never
     * the side effect of a write that meant to fill in a field.
     *
     * @throws PhoneTakenException
     */
    private function assertPhoneIsFree(Audience $audience, string $phone, ?Contact $contact): void
    {
        $holder = $this->contactRepository->findOneByPhone($audience, $phone);

        if ($holder instanceof Contact && $holder->id !== $contact?->id) {
            throw new PhoneTakenException(\sprintf('Phone %s already belongs to contact #%s in this audience.', $phone, $holder->id ?? '?'));
        }
    }

    /**
     * The click-tracking consent rides along when the person chose the
     * confirmation link that says so. Written even for a contact no longer
     * pending — clicking that link expresses it either way — and never
     * overwriting an earlier date: the first consent is the one that dates it.
     */
    public function confirm(Contact $contact, bool $clickTrackingConsent = false, ?string $source = null, ?string $host = null, ?string $ip = null): void
    {
        if ($clickTrackingConsent) {
            $contact->clickTrackingConsentAt ??= new DateTimeImmutable();
        }

        if ($contact->isPending()) {
            $contact->confirm();
            $this->entityManager->persist(ContactEvent::confirmed($contact, $source, $host, $ip));
        }

        $this->entityManager->flush();
    }

    public function unsubscribe(Contact $contact, ?string $source = null, ?DeliveryMessage $message = null): void
    {
        $this->assertMessageBelongsTo($contact, $message);
        if ($contact->unsubscribedAt instanceof DateTimeImmutable) {
            return;
        }

        $contact->unsubscribe();
        $event = ContactEvent::unsubscribed($contact, $source);
        $event->message = $message;

        $this->entityManager->persist($event);
        $this->stopEnrollments($contact);
        $this->entityManager->wrapInTransaction(fn () => $this->attributeToMail('unsub', $message));
    }

    /**
     * Take an opt-out back, from the person's own unsubscribe link.
     *
     * No confirmation mail stands in the way: the token reached them by mail and
     * nowhere else, so the mailbox is already proven — making them prove it again
     * to undo a click they just made would be theatre. It is also what lets the
     * opt-out itself cost one click.
     *
     * A bounced address is not revived this way. The mail server refused it; a
     * click says nothing about that.
     */
    public function resubscribe(Contact $contact, ?string $source = null, ?string $host = null, ?string $ip = null): void
    {
        if (! $contact->unsubscribedAt instanceof DateTimeImmutable || $contact->bouncedAt instanceof DateTimeImmutable) {
            return;
        }

        $contact->optIn(false);
        $this->entityManager->persist(ContactEvent::resubscribed($contact, $source, $host, $ip));

        $this->entityManager->flush();
    }

    /** A permanent delivery failure: the address leaves every future segment. */
    public function markBounced(Contact $contact, ?string $source = null, ?DeliveryMessage $message = null): void
    {
        $this->assertMessageBelongsTo($contact, $message);
        if ($contact->bouncedAt instanceof DateTimeImmutable) {
            if ($message instanceof DeliveryMessage) {
                $this->entityManager->wrapInTransaction(fn () => $this->attributeToMail('bounce', $message));
            }

            return;
        }

        $contact->markBounced();
        $event = ContactEvent::bounced($contact, $source);
        $event->message = $message;

        $this->entityManager->persist($event);
        $this->stopEnrollments($contact);
        $this->entityManager->wrapInTransaction(fn () => $this->attributeToMail('bounce', $message));
    }

    /** Attribute only when the event identifies an actual send. */
    private function attributeToMail(string $kind, ?DeliveryMessage $message): void
    {
        if (! $message instanceof DeliveryMessage) {
            return;
        }

        $delivery = $message->campaign instanceof Campaign
            ? $this->recipientRepository->findOneBy(['message' => $message])
            : $this->deliveryRepository->findOneBy(['message' => $message]);

        if (null === $delivery) {
            return;
        }

        $isBounce = 'bounce' === $kind;
        if ($isBounce && RecipientState::Bounced === $delivery->state) {
            return;
        }

        // Both ledgers mark their own row; only one of them has a campaign whose
        // counters the event also belongs in.
        if ($isBounce) {
            $delivery->markBounced();
        }

        if (! $delivery instanceof CampaignRecipient) {
            return;
        }

        $this->campaignRepository->increment($delivery->campaign, $isBounce ? CampaignCounter::Bounced : CampaignCounter::Unsubscribed);
    }

    private function assertMessageBelongsTo(Contact $contact, ?DeliveryMessage $message): void
    {
        if ($message instanceof DeliveryMessage && $message->contact !== $contact) {
            throw new InvalidArgumentException('The message belongs to another contact.');
        }
    }

    private function stopEnrollments(Contact $contact): void
    {
        foreach ($this->enrollmentRepository->findActiveFor($contact) as $enrollment) {
            $enrollment->stop();
        }
    }
}
