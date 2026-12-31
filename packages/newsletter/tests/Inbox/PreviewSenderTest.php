<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Inbox;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\InboxMessage;
use Pushword\Newsletter\Inbox\PreviewSender;
use Pushword\Newsletter\Repository\InboxMessageRepository;
use Pushword\Newsletter\Segment\SegmentResolver;
use Pushword\Newsletter\Service\ApprovalToken;
use Pushword\Newsletter\Service\LinkGenerator;
use Pushword\Newsletter\Service\MailServer;
use Pushword\Newsletter\Service\NewsletterMailer;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Pushword\Newsletter\Tests\Fixtures\SmtpServer;
use Pushword\Newsletter\Validation\CampaignPreflight;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;

#[Group('integration')]
final class PreviewSenderTest extends AbstractNewsletterTestCase
{
    /** @var list<Email> */
    private array $sent = [];

    /** @var list<string> */
    private array $requested = [];

    public function testTheAuthorReceivesTheNewsletterAndTheLinkThatSendsIt(): void
    {
        $campaign = $this->draft('Hello %firstName|there%');
        $this->createContact($this->audience($campaign), 'a@example.tld');
        $this->createContact($this->audience($campaign), 'b@example.tld');
        $this->createContact($this->audience($campaign), 'c@example.tld', subscribed: false);

        self::assertSame(['previews' => 1, 'waiting' => 0, 'undelivered' => 0], $this->previewSender()->sendDue());

        [$email] = $this->sent;
        self::assertSame(MailFixture::SENDER, $email->getTo()[0]->getAddress());
        self::assertSame('[To approve] News', $email->getSubject());
        self::assertSame('auto-generated', $email->getHeaders()->get('Auto-Submitted')?->getBodyAsString());

        foreach ([(string) $email->getHtmlBody(), (string) $email->getTextBody()] as $body) {
            self::assertStringContainsString('Hello Test', $body);
            self::assertStringContainsString('2 subscribers', $body);
            self::assertSame(1, preg_match('#https?://[^"\s]+/newsletter/approve/('.ApprovalToken::PATTERN.')#', $body, $link), $body);
            self::assertSame(
                ['campaign' => $campaign->id, 'version' => $campaign->version],
                self::getContainer()->get(ApprovalToken::class)->read($link[1]),
            );
        }

        self::assertMatchesRegularExpression('/<body[^>]*>\s*<table[^>]*background-color:#fff8e1/', (string) $email->getHtmlBody());

        // Once is enough: the next pass has nothing left to do.
        self::assertSame(['previews' => 0, 'waiting' => 0, 'undelivered' => 0], $this->previewSender()->sendDue());
        self::assertTrue($campaign->isDraft());
    }

    public function testANewsletterThatCannotBeSentSaysWhyAndCarriesNoLink(): void
    {
        $this->draft('', unreadableImages: ['a.heic'], leftOutAttachments: ['prices.pdf']);

        $this->previewSender()->sendDue();

        foreach ([(string) $this->sent[0]->getHtmlBody(), (string) $this->sent[0]->getTextBody()] as $body) {
            self::assertStringNotContainsString('/newsletter/approve/', $body);
            self::assertStringContainsString('It cannot be sent yet', $body);
            self::assertStringContainsString('Write the message.', $body);
            self::assertStringContainsString('a.heic', $body);
            self::assertStringContainsString('prices.pdf', $body);
        }
    }

    /** Anybody can write in the author's name: a mail is content, never a template. */
    public function testTwigWrittenInAMailIsNotExecuted(): void
    {
        $this->draft('{{ 7 * 191 }}', subject: '{{ 7 * 193 }}');

        $this->previewSender()->sendDue();

        self::assertStringContainsString('{{ 7 * 193 }}', (string) $this->sent[0]->getSubject());
        self::assertStringContainsString('{{ 7 * 191 }}', (string) $this->sent[0]->getHtmlBody());
        self::assertStringContainsString('{{ 7 * 191 }}', (string) $this->sent[0]->getTextBody());
    }

    /** A suggestion, such as a long subject, is said and does not stop anything. */
    public function testASuggestionDoesNotRemoveTheLink(): void
    {
        $this->draft('Hello', subject: str_repeat('long ', 20));

        $this->previewSender()->sendDue();

        self::assertStringContainsString('/newsletter/approve/', (string) $this->sent[0]->getHtmlBody());
        self::assertStringContainsString('exceeds 80 characters', (string) $this->sent[0]->getHtmlBody());
    }

    /** A static site puts a new photo online at its next build. */
    public function testThePreviewWaitsForItsImagesToBeOnline(): void
    {
        $campaign = $this->draft('![](/media/not-there-yet.jpg)');

        self::assertSame(['previews' => 0, 'waiting' => 1, 'undelivered' => 0], $this->previewSender(imageStatus: 404)->sendDue());
        self::assertSame([], $this->sent);
        self::assertStringEndsWith('/media/not-there-yet.jpg', $this->requested[0]);

        self::assertSame(1, $this->previewSender(imageStatus: 200)->sendDue()['previews']);
        self::assertStringNotContainsString('not online yet', (string) $this->sent[0]->getHtmlBody());
        self::assertTrue($campaign->isDraft());
    }

    public function testAnImageThatCannotBeAskedForIsNotOnlineYet(): void
    {
        $this->draft('![](/media/a.jpg)');

        self::assertSame(['previews' => 0, 'waiting' => 1, 'undelivered' => 0], $this->previewSender(imageStatus: null)->sendDue());
        self::assertSame([], $this->sent);
    }

    /** A site's own design may be a fragment, and the button must not be lost with it. */
    public function testADesignWithoutABodyCarriesTheNoteAtTheTop(): void
    {
        $twig = self::getContainer()->get('twig');
        $twig->setLoader(new ChainLoader([
            new ArrayLoader(['@PushwordNewsletter/newsletter/email.html.twig' => '<p>A fragment</p>{{ body|raw }}<a href="{{ unsubscribeUrl }}">Unsubscribe</a>']),
            $twig->getLoader(),
        ]));
        $this->draft('Hello');

        $this->previewSender()->sendDue();

        $html = (string) $this->sent[0]->getHtmlBody();
        self::assertMatchesRegularExpression('/^\s*<table[^>]*background-color:#fff8e1/', $html);
        self::assertStringContainsString('/newsletter/approve/', $html);
        self::assertStringContainsString('A fragment', $html);
    }

    public function testItStopsWaitingAfterAQuarterOfAnHourAndSaysSo(): void
    {
        $campaign = $this->draft('![](/media/never-there.jpg)');
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE newsletter_inbox_message SET received_at = :date WHERE campaign_id = :id',
            ['date' => new DateTimeImmutable('-16 minutes')->format('Y-m-d H:i:s'), 'id' => $campaign->id],
        );
        $this->entityManager->clear();

        self::assertSame(1, $this->previewSender(imageStatus: 404)->sendDue()['previews']);
        self::assertStringContainsString('not online yet', (string) $this->sent[0]->getHtmlBody());
    }

    public function testAnImageOfAnotherSiteIsNotAskedFor(): void
    {
        $this->draft('![](https://elsewhere.example/a.jpg)');

        self::assertSame(1, $this->previewSender(imageStatus: 404)->sendDue()['previews']);
        self::assertSame([], $this->requested);
    }

    public function testNothingIsLostWhileTheMailServerIsDown(): void
    {
        $this->draft('Hello');
        $stopped = new MailServer(new NullLogger(), new SmtpServer()->dsn());

        self::assertSame(['previews' => 0, 'waiting' => 1, 'undelivered' => 0], $this->previewSender(mailServer: $stopped)->sendDue());
        self::assertSame(1, $this->previewSender()->sendDue()['previews']);
    }

    /** Refused by a server that takes mail, a preview is not handed over again every minute. */
    public function testARefusedPreviewIsGivenUp(): void
    {
        $this->draft('Hello');

        self::assertSame(['previews' => 0, 'waiting' => 0, 'undelivered' => 1], $this->previewSender(refuses: true)->sendDue());
        self::assertSame(['previews' => 0, 'waiting' => 0, 'undelivered' => 0], $this->previewSender()->sendDue());
    }

    public function testACampaignSentFromTheAdminNeedsNoPreview(): void
    {
        $campaign = $this->draft('Hello');
        $campaign->markSending(0);
        $this->entityManager->flush();

        self::assertSame(['previews' => 0, 'waiting' => 0, 'undelivered' => 0], $this->previewSender()->sendDue());
        self::assertSame([], $this->sent);
        self::assertSame([], self::getContainer()->get(InboxMessageRepository::class)->findAwaitingPreview(), 'or it would be asked about for ever');
    }

    /**
     * @param list<string> $unreadableImages
     * @param list<string> $leftOutAttachments
     */
    private function draft(string $body, string $subject = 'News', array $unreadableImages = [], array $leftOutAttachments = []): Campaign
    {
        $campaign = $this->createCampaign($this->createAudience(), subject: $subject);
        $campaign->bodyMarkdown = $body;

        $message = new InboxMessage(bin2hex(random_bytes(32)), MailFixture::SENDER);
        $message->becomes($campaign, $unreadableImages, $leftOutAttachments);
        $this->entityManager->persist($message);
        $this->entityManager->flush();

        return $campaign;
    }

    private function audience(Campaign $campaign): Audience
    {
        return $campaign->audience ?? self::fail('The campaign has no audience.');
    }

    private function previewSender(?int $imageStatus = 200, ?MailServer $mailServer = null, bool $refuses = false): PreviewSender
    {
        $container = self::getContainer();
        $transport = self::createStub(TransportInterface::class);
        $transport->method('send')->willReturnCallback(function (RawMessage $email, ?Envelope $envelope = null) use ($refuses): ?SentMessage {
            if ($refuses) {
                throw new TransportException('554 refused');
            }

            self::assertInstanceOf(Email::class, $email);
            $this->sent[] = $email;

            return null;
        });

        return new PreviewSender(
            $container->get(InboxMessageRepository::class),
            $container->get(CampaignPreflight::class),
            $container->get(SegmentResolver::class),
            $container->get(ApprovalToken::class),
            $container->get(LinkGenerator::class),
            $container->get(NewsletterMailer::class),
            $mailServer ?? new MailServer(new NullLogger()),
            $transport,
            $container->get(SiteRegistry::class),
            new MockHttpClient(function (string $method, string $url) use ($imageStatus): MockResponse {
                $this->requested[] = $url;

                return new MockResponse('', null === $imageStatus ? ['error' => 'Connection timed out'] : ['http_code' => $imageStatus]);
            }),
            $this->entityManager,
            new NullLogger(),
        );
    }
}
