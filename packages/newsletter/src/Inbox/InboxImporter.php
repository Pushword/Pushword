<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Inbox;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Pushword\Newsletter\Bounce\BounceSource;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\InboxMessage;
use Pushword\Newsletter\Repository\InboxMessageRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Throwable;

/**
 * Turns the unread mail of an audience's inbox into draft campaigns.
 *
 * A sender's address proves nothing, since anybody can write it. So nothing here
 * sends the newsletter: the draft waits for a link that {@see PreviewSender}
 * mails to the configured address, and to no address found in the mail.
 */
final readonly class InboxImporter
{
    public function __construct(
        private BodyConverter $converter,
        private ImagePublisher $imagePublisher,
        private InboxMessageRepository $messageRepository,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        #[Autowire(service: 'limiter.newsletter_inbox')]
        private RateLimiterFactoryInterface $limiter,
    ) {
    }

    /**
     * @param list<string> $senders the addresses allowed to write to this audience
     *
     * @return array{scanned: int, drafts: int, ignored: int, failed: int}
     */
    public function import(BounceSource $source, Audience $audience, array $senders): array
    {
        $senders = array_map(static fn (string $sender): string => mb_strtolower(trim($sender)), $senders);
        $report = ['scanned' => 0, 'drafts' => 0, 'ignored' => 0, 'failed' => 0];

        foreach ($source->messages() as $key => $raw) {
            ++$report['scanned'];

            try {
                $mail = IncomingMail::fromRaw($raw);
            } catch (Throwable $throwable) {
                $this->logger->error('A mail sent to a newsletter could not be read.', ['audience' => $audience->slug, 'error' => $throwable->getMessage()]);
                $source->markRead($key);
                ++$report['failed'];

                continue;
            }

            if ($mail->isAutomatic || ! \in_array($mail->sender, $senders, true)) {
                $source->markRead($key);
                ++$report['ignored'];

                continue;
            }

            $messageKey = InboxMessage::key($audience, $mail->id);
            $known = $this->messageRepository->findOneBy(['messageKey' => $messageKey]);
            if ($known instanceof InboxMessage) {
                $source->markRead($key);
                ++$report[$this->wasInterrupted($known, $mail) ? 'failed' : 'ignored'];

                continue;
            }

            // Somebody writing in the author's name can fill neither their inbox nor
            // the media library. What is left unread is taken up by a later pass.
            if (! $this->limiter->create($audience->slug)->consume()->isAccepted()) {
                $this->logger->warning('Too many mails sent to a newsletter: the rest waits.', ['audience' => $audience->slug]);
                --$report['scanned'];

                break;
            }

            $this->draft($mail, $audience, $messageKey);
            $source->markRead($key);
            ++$report['drafts'];
        }

        return $report;
    }

    private function draft(IncomingMail $mail, Audience $audience, string $messageKey): void
    {
        // Written down first: a mail that kills the pass is not tried for ever.
        $message = new InboxMessage($messageKey, $mail->sender);
        $this->entityManager->persist($message);
        $this->entityManager->flush();

        $subject = mb_substr($mail->subject, 0, 255);
        $unreadable = [];

        $campaign = new Campaign();
        $campaign->audience = $audience;
        $campaign->subject = $subject;
        $campaign->bodyMarkdown = $this->converter->convert($mail, function (IncomingImage $image) use ($subject, &$unreadable): ?string {
            $url = $this->imagePublisher->publish($image, $subject);
            if (null === $url) {
                $unreadable[] = $image->name;
            }

            return $url;
        });

        $this->entityManager->persist($campaign);
        $message->becomes($campaign, $unreadable, $mail->otherAttachments);
        $this->entityManager->flush();
    }

    /** A pass died on this mail, which then left neither a draft nor a preview behind. */
    private function wasInterrupted(InboxMessage $message, IncomingMail $mail): bool
    {
        if ($message->campaign instanceof Campaign || $message->previewedAt instanceof DateTimeImmutable) {
            return false;
        }

        $this->logger->error('A mail sent to a newsletter interrupted the previous pass and was given up.', ['subject' => $mail->subject]);

        return true;
    }
}
