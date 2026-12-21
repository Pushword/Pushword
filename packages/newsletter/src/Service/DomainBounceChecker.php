<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Pushword\Newsletter\Entity\CampaignRecipient;
use Pushword\Newsletter\Entity\ContactEvent;
use Pushword\Newsletter\Entity\DeliveryMessage;
use Pushword\Newsletter\Enum\ContactStatus;
use Pushword\Newsletter\Enum\MailDomainStatus;
use Pushword\Newsletter\Enum\RecipientState;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

final readonly class DomainBounceChecker
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private BounceSignature $signature,
        private MailDomainResolver $resolver,
        private ContactManager $contacts,
    ) {
    }

    /** @return array{nonexistent: int, noRoute: int, routable: int, uncertain: int, marked: int} */
    public function check(bool $dryRun): array
    {
        $report = ['nonexistent' => 0, 'noRoute' => 0, 'routable' => 0, 'uncertain' => 0, 'marked' => 0];
        $domains = [];
        $due = $this->dueAttempts();
        /** @var list<array{id: int, email: string, messageId: string, error: string}> $attempts */
        $attempts = (clone $due)->select('m.id AS id, c.email AS email, m.messageId AS messageId, r.error AS error')->getQuery()->getResult();

        foreach ($attempts as $attempt) {
            $email = $attempt['email'];
            if (! $this->isDomainRefusal($email, $attempt['messageId'], $attempt['error'])) {
                continue;
            }

            $domain = substr(strrchr($email, '@') ?: '', 1);
            $status = $domains[$domain] ??= $this->resolver->check($domain);

            // Revalidate after network I/O, including changes made by another process.
            $message = (clone $due)->select('m', 'c')
                ->andWhere('m.id = :id AND c.email = :email')
                ->setParameter('id', $attempt['id'])
                ->setParameter('email', $email)
                ->getQuery()->setHint(Query::HINT_REFRESH, true)->getOneOrNullResult();
            if (! $message instanceof DeliveryMessage) {
                continue;
            }

            ++$report[$status->value];
            $bounce = MailDomainStatus::Nonexistent === $status || MailDomainStatus::NoRoute === $status;
            if ($bounce) {
                ++$report['marked'];
            }

            if ($dryRun || MailDomainStatus::Uncertain === $status) {
                continue;
            }

            $message->domainCheckedAt = new DateTimeImmutable();
            if ($bounce) {
                $this->contacts->markBounced($message->contact, 'smtp-domain', $message);
            }
        }

        if (! $dryRun) {
            $this->entityManager->flush();
        }

        return $report;
    }

    private function isDomainRefusal(string $email, string $messageId, string $error): bool
    {
        $recipient = preg_quote($email, '/');

        return $this->signature->proves($email, [$messageId])
            && 1 === preg_match('/\b450 4\.1\.2 (?:<'.$recipient.'>: )?(?:Recipient address rejected: |— )?Domain not found\b/i', $error);
    }

    private function dueAttempts(): QueryBuilder
    {
        // A failed send never returned a message to the recipient row. Match
        // the campaign and contact, and only act on their latest attempt.
        return $this->entityManager->createQueryBuilder()
            ->from(DeliveryMessage::class, 'm')
            ->join('m.contact', 'c')
            ->join(CampaignRecipient::class, 'r', 'ON', 'r.campaign = m.campaign AND r.contact = c')
            ->where('m.domainCheckedAt IS NULL AND m.acceptedAt IS NULL AND m.messageId IS NOT NULL')
            ->andWhere('m.attemptedAt <= :before AND m.transportError = :smtp')
            ->andWhere('r.state = :failed AND LOWER(r.error) LIKE :refusal')
            ->andWhere('c.status = :subscribed AND c.email IS NOT NULL')
            ->andWhere('NOT EXISTS (SELECT newer.id FROM '.DeliveryMessage::class.' newer WHERE newer.contact = c AND newer.id > m.id)')
            ->andWhere('NOT EXISTS (SELECT e.id FROM '.ContactEvent::class.' e WHERE e.contact = c AND e.occurredAt > m.attemptedAt)')
            ->setParameter('before', new DateTimeImmutable('-24 hours'))
            ->setParameter('smtp', UnexpectedResponseException::class)
            ->setParameter('failed', RecipientState::Failed)
            ->setParameter('refusal', '%450 4.1.2 %domain not found%')
            ->setParameter('subscribed', ContactStatus::Subscribed);
    }
}
