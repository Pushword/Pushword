<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Command;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Enum\CampaignStatus;
use Pushword\Newsletter\Service\CampaignSender;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Pushword\Newsletter\Validation\CampaignValidationFailed;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

#[Group('integration')]
final class NewsletterTickCommandTest extends AbstractNewsletterTestCase
{
    use MailerAssertionsTrait;

    public function testAScheduledCampaignIsArmedAndDrained(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $campaign = $this->createCampaign($audience);
        $campaign->schedule(new DateTimeImmutable('-1 minute'));

        $this->entityManager->flush();

        $report = $this->tick();

        self::assertSame(1, $report['armed']);
        self::assertSame(1, $report['campaignMails']);
        self::assertEmailCount(1);
        self::assertSame(CampaignStatus::Sent, $this->reload($campaign)->status);
    }

    public function testFailedPreflightReturnsToDraftAndDoesNotStopOtherCampaigns(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $invalid = $this->createCampaign($audience);
        $invalid->bodyMarkdown = '[Broken]()';

        $date = new DateTimeImmutable('-1 minute');
        $invalid->schedule($date);
        $valid = $this->createCampaign($audience);
        $valid->schedule($date);

        $this->entityManager->flush();

        $report = $this->tick();
        self::assertSame(1, $report['blocked']);
        self::assertSame(1, $report['armed']);
        self::assertEmailCount(1);
        $invalid = $this->reload($invalid);
        self::assertTrue($invalid->isDraft());
        self::assertSame($date->getTimestamp(), $invalid->scheduledAt?->getTimestamp());
        self::assertSame('link.invalid', $invalid->sendIssues[0]['code']);
        self::assertSame(0, $invalid->recipientCount);
        self::assertSame(0, $this->tick()['blocked']);
    }

    public function testAFutureCampaignIsLeftAlone(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $campaign = $this->createCampaign($audience);
        $campaign->schedule(new DateTimeImmutable('+1 day'));

        $this->entityManager->flush();

        $report = $this->tick();

        self::assertSame(0, $report['armed']);
        self::assertEmailCount(0);
        self::assertSame(CampaignStatus::Scheduled, $this->reload($campaign)->status);
    }

    public function testAPartiallySentCampaignResumesItsOriginalQueueWithTheCorrectedEmail(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'first@example.tld');
        $this->createContact($audience, 'second@example.tld');
        $unsubscribed = $this->createContact($audience, 'unsubscribed@example.tld');
        $campaign = $this->createCampaign($audience, subject: 'Original subject');
        $campaign->schedule(new DateTimeImmutable('-1 day'));

        $this->entityManager->flush();

        self::assertSame(1, $this->tick()['campaignMails']);
        $slug = $campaign->slug;
        $sender = self::getContainer()->get(CampaignSender::class);
        $sender->setPaused($campaign, true);

        $unsubscribed->unsubscribe();
        $this->createContact($audience, 'late@example.tld');
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE newsletter_campaign_recipient SET sent_at = :sentAt WHERE campaign_id = :campaign AND sent_at IS NOT NULL',
            ['sentAt' => date('Y-m-d H:i:s', time() - 600), 'campaign' => $campaign->id],
        );

        $campaign->bodyMarkdown = '[Broken]()';
        $this->entityManager->flush();

        try {
            $sender->setPaused($campaign, false);
            self::fail('An invalid revision must not resume sending.');
        } catch (CampaignValidationFailed) {
            self::assertSame(CampaignStatus::Paused, $campaign->status);
            self::assertSame('link.invalid', $campaign->sendIssues[0]['code']);
        }

        self::assertSame(0, $sender->drain($campaign, 10));
        $report = $this->tick();
        self::assertSame(0, $report['armed']);
        self::assertSame(0, $report['campaignMails']);
        self::assertEmailCount(1);

        $campaign->subject = 'Corrected subject';
        $campaign->bodyMarkdown = 'Corrected copy.';

        $this->entityManager->flush();
        $sender->setPaused($campaign, false);
        self::assertSame([], $campaign->sendIssues);
        self::assertSame(1, $this->tick()['campaignMails']);
        self::assertEmailCount(2);
        $original = self::getMailerMessage(0);
        $corrected = self::getMailerMessage(1);
        self::assertInstanceOf(Email::class, $original);
        self::assertInstanceOf(Email::class, $corrected);
        self::assertSame('first@example.tld', $original->getTo()[0]->getAddress());
        self::assertSame('Original subject', $original->getSubject());
        self::assertSame('second@example.tld', $corrected->getTo()[0]->getAddress());
        self::assertSame('Corrected subject', $corrected->getSubject());
        self::assertStringContainsString('Corrected copy.', (string) $corrected->getHtmlBody());

        $campaign = $this->reload($campaign);
        self::assertSame(CampaignStatus::Sent, $campaign->status);
        self::assertSame($slug, $campaign->slug);
        self::assertSame(3, $campaign->recipientCount);
        self::assertSame(2, $campaign->sentCount);
    }

    public function testAnAutomationEnrollsAndSendsInOneRun(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'new@example.tld');
        $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Welcome']]);

        $report = $this->tick();

        self::assertSame(1, $report['enrolled']);
        self::assertSame(1, $report['dripMails']);
        self::assertEmailCount(1);
    }

    public function testTheBudgetBoundsWhatOneRunSends(): void
    {
        $audience = $this->createAudience(rateSeconds: 1);
        $this->createContact($audience, 'a@example.tld');
        $this->createContact($audience, 'b@example.tld');
        $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Welcome']]);

        $report = $this->tick(['--batch' => 1]);

        self::assertSame(2, $report['enrolled']);
        self::assertSame(1, $report['dripMails']);
        self::assertEmailCount(1);
    }

    public function testHumanOutput(): void
    {
        $tester = $this->runTick(['--format' => 'text']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('armed', $tester->getDisplay());
        self::assertStringContainsString('SMS delivery checks: 0 completed, 0 failed.', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, int>
     */
    private function tick(array $input = []): array
    {
        $tester = $this->runTick($input + ['--format' => 'agent']);
        $tester->assertCommandIsSuccessful();

        $decoded = json_decode(trim($tester->getDisplay()), true);
        self::assertIsArray($decoded);

        /** @var array<string, int> $decoded */
        return $decoded;
    }

    /** @param array<string, mixed> $input */
    private function runTick(array $input): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        $application = new Application($kernel);
        $command = $application->find('pw:newsletter:tick');

        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }

    private function reload(Campaign $campaign): Campaign
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->getRepository(Campaign::class)->find($campaign->id);
        self::assertInstanceOf(Campaign::class, $reloaded);

        return $reloaded;
    }
}
