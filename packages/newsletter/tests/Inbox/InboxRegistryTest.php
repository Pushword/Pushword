<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Inbox;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Bounce\ImapSource;
use Pushword\Newsletter\Bounce\MaildirSource;
use Pushword\Newsletter\Inbox\InboxRegistry;

final class InboxRegistryTest extends TestCase
{
    public function testOnlyTheInboxesWithAMailboxAreRead(): void
    {
        $registry = new InboxRegistry([
            'imap' => $this->inbox(imapDsn: 'imaps://user:pass@mail.example.tld'),
            'maildir' => $this->inbox(maildir: '/var/mail/list'),
            'unset' => $this->inbox(),
            'blank' => $this->inbox(imapDsn: ' ', maildir: ''),
        ]);

        self::assertSame(['imap', 'maildir'], $registry->slugs());
        self::assertSame([MailFixture::SENDER], $registry->senders('imap'));
    }

    public function testAMaildirWinsOverADsn(): void
    {
        $registry = new InboxRegistry([
            'imap' => $this->inbox(imapDsn: 'imaps://user:pass@mail.example.tld', maildir: ' '),
            'both' => $this->inbox(imapDsn: 'imaps://user:pass@mail.example.tld', maildir: sys_get_temp_dir().'/'),
        ]);

        self::assertInstanceOf(ImapSource::class, $registry->source('imap'));
        self::assertInstanceOf(MaildirSource::class, $registry->source('both'));
    }

    public function testAMaildirThatIsNotThereIsAnError(): void
    {
        $registry = new InboxRegistry(['list' => $this->inbox(maildir: __DIR__.'/no-such-maildir')]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('No maildir at');

        $registry->source('list');
    }

    /** @return array{imap_dsn: ?string, maildir: ?string, senders: list<string>} */
    private function inbox(?string $imapDsn = null, ?string $maildir = null): array
    {
        return ['imap_dsn' => $imapDsn, 'maildir' => $maildir, 'senders' => [MailFixture::SENDER]];
    }
}
