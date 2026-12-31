<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Inbox;

use InvalidArgumentException;
use Pushword\Newsletter\Bounce\BounceSource;
use Pushword\Newsletter\Bounce\ImapSource;
use Pushword\Newsletter\Bounce\MaildirSource;

/** The mailboxes `newsletter.inboxes` declares, keyed by the slug of the audience they write to. */
final readonly class InboxRegistry
{
    /** @param array<string, array{imap_dsn: ?string, maildir: ?string, senders: list<string>}> $inboxes */
    public function __construct(private array $inboxes = [])
    {
    }

    /**
     * Those with a mailbox to read: an empty DSN is how an environment, a
     * developer's machine for one, leaves the mail of production alone.
     *
     * @return list<string>
     */
    public function slugs(): array
    {
        return array_keys(array_filter(
            $this->inboxes,
            static fn (array $inbox): bool => '' !== trim($inbox['imap_dsn'] ?? '') || '' !== trim($inbox['maildir'] ?? ''),
        ));
    }

    /** @return list<string> */
    public function senders(string $slug): array
    {
        return $this->inboxes[$slug]['senders'];
    }

    /** @throws InvalidArgumentException when the configured mailbox cannot be opened */
    public function source(string $slug): BounceSource
    {
        $maildir = rtrim(trim($this->inboxes[$slug]['maildir'] ?? ''), '/');
        if ('' === $maildir) {
            return new ImapSource(trim($this->inboxes[$slug]['imap_dsn'] ?? ''), wholeMessages: true);
        }

        if (! is_dir($maildir)) {
            throw new InvalidArgumentException(\sprintf('No maildir at "%s".', $maildir));
        }

        return new MaildirSource($maildir, wholeMessages: true);
    }
}
