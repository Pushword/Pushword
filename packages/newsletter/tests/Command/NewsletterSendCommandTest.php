<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Command;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Newsletter\Enum\CampaignStatus;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('integration')]
final class NewsletterSendCommandTest extends AbstractNewsletterTestCase
{
    use MailerAssertionsTrait;

    /** Arming returns at once whatever the audience size; the tick delivers. */
    public function testArmingQueuesWithoutSending(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $campaign = $this->createCampaign($audience);

        $tester = $this->runSend(['campaign' => $campaign->id, '--format' => 'agent']);

        $tester->assertCommandIsSuccessful();

        $decoded = json_decode(trim($tester->getDisplay()), true);
        self::assertIsArray($decoded);
        self::assertSame(1, $decoded['recipients']);
        self::assertEmailCount(0);
        self::assertSame(CampaignStatus::Sending, $campaign->status);
    }

    public function testSendSchedulesAFutureDateWithoutFreezingRecipients(): void
    {
        $campaign = $this->createCampaign($this->createAudience());
        $campaign->scheduledAt = new DateTimeImmutable('+1 day');

        $tester = $this->runSend(['campaign' => $campaign->id, '--format' => 'agent']);
        $tester->assertCommandIsSuccessful();

        $decoded = json_decode(trim($tester->getDisplay()), true);
        self::assertIsArray($decoded);
        self::assertSame('scheduled', $decoded['status']);
        self::assertSame(0, $decoded['recipients']);
        self::assertSame(CampaignStatus::Scheduled, $campaign->status);
        self::assertEmailCount(0);
    }

    public function testPreflightCannotBeBypassedThroughTheCommand(): void
    {
        $campaign = $this->createCampaign($this->createAudience());
        $campaign->bodyMarkdown = '[Book]()';

        $this->entityManager->flush();
        $tester = $this->runSend(['campaign' => $campaign->id, '--format' => 'agent']);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $report = json_decode(trim($tester->getDisplay()), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertSame('blocked', $report['result']);
        self::assertIsArray($report['issues']);
        self::assertIsArray($report['issues'][0]);
        self::assertSame('link.invalid', $report['issues'][0]['code']);
        self::assertSame(CampaignStatus::Draft, $campaign->status);
        self::assertSame(0, $campaign->recipientCount);
        self::assertEmailCount(0);
    }

    public function testHumanOutput(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $campaign = $this->createCampaign($audience);

        $tester = $this->runSend(['campaign' => $campaign->id, '--format' => 'text']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('recipient(s) queued', $tester->getDisplay());
    }

    public function testAnUnknownCampaignFails(): void
    {
        $tester = $this->runSend(['campaign' => 999999, '--format' => 'text']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    public function testACampaignAlreadySentCannotBeArmedAgain(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $campaign = $this->createCampaign($audience);
        $this->runSend(['campaign' => $campaign->id, '--format' => 'text']);

        $tester = $this->runSend(['campaign' => $campaign->id, '--format' => 'text']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('sending', $tester->getDisplay());
    }

    #[TestWith([false, 'already sent', CampaignStatus::Sending])]
    #[TestWith([true, 'delivery paused', CampaignStatus::Paused])]
    public function testAgentOutputReportsWhyDeliveryCannotBeArmedAgain(bool $paused, string $error, CampaignStatus $status): void
    {
        $campaign = $this->createCampaign($this->createAudience());
        $campaign->markSending(1)->setPaused($paused);
        $this->entityManager->flush();

        $tester = $this->runSend(['campaign' => $campaign->id, '--format' => 'agent']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $report = json_decode(trim($tester->getDisplay()), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([
            'tool' => 'pw:newsletter:send',
            'result' => 'failed',
            'error' => $error,
            'status' => $status->value,
        ], $report);
        self::assertSame(1, $campaign->recipientCount);
    }

    /** @param array<string, mixed> $input */
    private function runSend(array $input): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        $application = new Application($kernel);
        $command = $application->find('pw:newsletter:send');

        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }
}
