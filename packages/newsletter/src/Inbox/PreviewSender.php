<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Inbox;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\InboxMessage;
use Pushword\Newsletter\Event\CampaignIssue;
use Pushword\Newsletter\Repository\InboxMessageRepository;
use Pushword\Newsletter\Segment\SegmentResolver;
use Pushword\Newsletter\Service\ApprovalToken;
use Pushword\Newsletter\Service\LinkGenerator;
use Pushword\Newsletter\Service\MailServer;
use Pushword\Newsletter\Service\NewsletterMailer;
use Pushword\Newsletter\Validation\CampaignPreflight;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Sends the author of each draft written by mail the newsletter as its readers
 * will get it, with the link that sends it.
 *
 * Apart from the import because the two do not succeed together: the mail server
 * may be down, and a static site puts a new photo online at its next build. The
 * draft waits here for both, and the next pass asks again.
 */
final readonly class PreviewSender
{
    /** Past this, a preview with a missing photo says more than no preview at all. */
    private const string IMAGE_PATIENCE = '-15 minutes';

    public function __construct(
        private InboxMessageRepository $messageRepository,
        private CampaignPreflight $preflight,
        private SegmentResolver $segmentResolver,
        private ApprovalToken $approvalToken,
        private LinkGenerator $linkGenerator,
        private NewsletterMailer $mailer,
        private MailServer $mailServer,
        private TransportInterface $transport,
        private SiteRegistry $siteRegistry,
        private HttpClientInterface $httpClient,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    /** @return array{previews: int, waiting: int, undelivered: int} */
    public function sendDue(): array
    {
        $messages = $this->messageRepository->findAwaitingPreview();
        if ([] !== $messages && ! $this->mailServer->isReady()) {
            return ['previews' => 0, 'waiting' => \count($messages), 'undelivered' => 0];
        }

        $report = ['previews' => 0, 'waiting' => 0, 'undelivered' => 0];
        foreach ($messages as $message) {
            $campaign = $message->campaign;
            $audience = $campaign?->audience;

            // An editor may have sent it from the admin in the meantime.
            if ($campaign instanceof Campaign && $campaign->isDraft() && $audience instanceof Audience) {
                ++$report[$this->send($message, $campaign, $audience)];
            } else {
                $message->markPreviewed();
            }

            $this->entityManager->flush();
        }

        return $report;
    }

    /** @return 'previews'|'waiting'|'undelivered' */
    private function send(InboxMessage $message, Campaign $campaign, Audience $audience): string
    {
        $issues = $this->preflight->check($campaign);
        $isBlocked = array_any($issues, static fn (CampaignIssue $issue): bool => 'error' === $issue->severity);

        try {
            $preview = fn (bool $imagesOffline): Email => $this->mailer->approvalEmail($campaign, $audience, $message, [
                'approvalUrl' => $isBlocked ? null : $this->linkGenerator->approvalUrl($audience, $this->approvalToken->issue($campaign)),
                'recipients' => $this->segmentResolver->countMailable($audience, $campaign->segment),
                'issues' => $issues,
                'imagesOffline' => $imagesOffline,
            ]);

            $email = $preview(false);
            if (! $this->areImagesOnline((string) $email->getHtmlBody(), $audience)) {
                if ($message->receivedAt > new DateTimeImmutable(self::IMAGE_PATIENCE)) {
                    return 'waiting';
                }

                $email = $preview(true);
            }

            $this->transport->send($email);
        } catch (Throwable $throwable) {
            // The server takes mail and refused this one, or the design is broken:
            // trying again every minute would not help. The draft is in the admin.
            $this->logger->error('The preview of a newsletter written by email could not be sent.', ['campaign' => $campaign->id, 'error' => $throwable->getMessage()]);
            $message->markPreviewed();

            return 'undelivered';
        }

        $message->markPreviewed();

        return 'previews';
    }

    private function areImagesOnline(string $html, Audience $audience): bool
    {
        $base = rtrim($this->siteRegistry->get($audience->mainHost)->baseUrl, '/').'/';

        return array_all(
            new Crawler($html)->filter('img')->each(static fn (Crawler $image): string => $image->attr('src') ?? ''),
            fn (string $url): bool => ! str_starts_with($url, $base) || $this->isOnline($url),
        );
    }

    private function isOnline(string $url): bool
    {
        try {
            return 200 === $this->httpClient->request('HEAD', $url, ['timeout' => 5, 'max_duration' => 5])->getStatusCode();
        } catch (ExceptionInterface) {
            return false;
        }
    }
}
