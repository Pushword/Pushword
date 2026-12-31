<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Command;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Newsletter\Command\NewsletterInboxCommand;
use Pushword\Newsletter\Inbox\InboxImporter;
use Pushword\Newsletter\Inbox\InboxRegistry;
use Pushword\Newsletter\Inbox\PreviewSender;
use Pushword\Newsletter\Repository\AudienceRepository;
use Pushword\Newsletter\Repository\CampaignRepository;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Pushword\Newsletter\Tests\Inbox\MailFixture;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

#[Group('integration')]
final class NewsletterInboxCommandTest extends AbstractNewsletterTestCase
{
    use MailerAssertionsTrait;

    private string $maildir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->maildir = sys_get_temp_dir().'/pw-inbox-'.bin2hex(random_bytes(6));
        mkdir($this->maildir.'/new', 0o755, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->maildir);
        parent::tearDown();
    }

    public function testAMailIsDraftedAndPreviewedInOnePass(): void
    {
        $audience = $this->createAudience();
        // Past the 64 KB a bounce is read to.
        file_put_contents($this->maildir.'/new/1.host', MailFixture::mail('<p>'.str_repeat('word ', 20000).'</p><p>The end</p>'));

        $tester = $this->read([$audience->slug => $this->inbox()]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(
            ['tool' => 'pw:newsletter:inbox', 'result' => 'done', 'scanned' => 1, 'drafts' => 1, 'ignored' => 0, 'failed' => 0, 'previews' => 1, 'waiting' => 0, 'undelivered' => 0, 'errors' => []],
            json_decode($tester->getDisplay(), true),
        );
        self::assertEmailCount(1);

        $campaign = self::getContainer()->get(CampaignRepository::class)->findOneBy(['audience' => $audience]);
        self::assertStringEndsWith('The end', $campaign->bodyMarkdown ?? '');
        self::assertSame([], glob($this->maildir.'/new/*') ?: []);
    }

    /** One mailbox out of reach must not keep the others from being read. */
    public function testAMailboxThatCannotBeReadIsReportedAndTheOthersAreRead(): void
    {
        $audience = $this->createAudience();
        file_put_contents($this->maildir.'/new/1.host', MailFixture::mail('<p>Hi</p>'));

        $tester = $this->read([
            'no-such-audience' => $this->inbox(),
            $this->createAudience()->slug => ['maildir' => $this->maildir.'-missing'] + $this->inbox(),
            $audience->slug => $this->inbox(),
        ], 'text');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('No audience has this slug.', $tester->getDisplay());
        self::assertStringContainsString('No maildir at', $tester->getDisplay());
        self::assertStringContainsString('1 message(s) read: 1 draft(s)', $tester->getDisplay());
    }

    public function testAnInboxWithoutAMailboxIsOff(): void
    {
        $tester = $this->read(['any' => ['maildir' => null, 'imap_dsn' => ' '] + $this->inbox()]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('"scanned":0', $tester->getDisplay());
    }

    public function testTwoPassesDoNotReadTheSameMailbox(): void
    {
        $lock = self::getContainer()->get(LockFactory::class)->createLock('pushword_newsletter_inbox');
        self::assertTrue($lock->acquire());

        try {
            self::assertStringContainsString('"locked":true', $this->read([])->getDisplay());
        } finally {
            $lock->release();
        }
    }

    /** @return array{imap_dsn: ?string, maildir: ?string, senders: list<string>} */
    private function inbox(): array
    {
        return ['imap_dsn' => null, 'maildir' => $this->maildir, 'senders' => [MailFixture::SENDER]];
    }

    /** @param array<string, array{imap_dsn: ?string, maildir: ?string, senders: list<string>}> $inboxes */
    private function read(array $inboxes, string $format = 'agent'): CommandTester
    {
        $container = self::getContainer();
        $command = new Command('pw:newsletter:inbox');
        $command->setCode(new NewsletterInboxCommand(
            new InboxRegistry($inboxes),
            $container->get(InboxImporter::class),
            $container->get(PreviewSender::class),
            $container->get(AudienceRepository::class),
            $container->get(LockFactory::class),
        ));

        $tester = new CommandTester($command);
        $tester->execute(['--format' => $format]);

        return $tester;
    }
}
