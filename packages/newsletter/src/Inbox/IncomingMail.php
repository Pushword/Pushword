<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Inbox;

use finfo;
use Webklex\PHPIMAP\Address;
use Webklex\PHPIMAP\Attachment;
use Webklex\PHPIMAP\Message;

/** What a newsletter is made from, read out of one raw message. */
final readonly class IncomingMail
{
    /**
     * Mail a machine sent: an out-of-office reply, a mailing list, or a newsletter
     * of this very site coming back. None of it is something somebody wrote to be sent.
     */
    private const string AUTOMATIC = '/^(?:Auto-Submitted:\s*(?!no\b)\S|X-Auto(?:reply|respond):|List-(?:Id|Unsubscribe):|Precedence:\s*(?:bulk|junk|list|auto_reply)\b)/mi';

    /**
     * Read from the bytes: the declared type is the sender's word, and an SVG
     * reaching the image driver could make it open other files.
     *
     * @var list<string>
     */
    private const array IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/heic', 'image/heif'];

    /**
     * @param list<IncomingImage> $images
     * @param list<string>        $otherAttachments the names of what cannot be shown in a newsletter
     */
    private function __construct(
        public string $id,
        public string $sender,
        public string $subject,
        public string $html,
        public string $text,
        public bool $isAutomatic,
        public array $images,
        public array $otherAttachments,
    ) {
    }

    public static function fromRaw(string $raw): self
    {
        $message = Message::fromString($raw);
        $sender = $message->getFrom()->first();

        $images = [];
        $otherAttachments = [];
        foreach ($message->getAttachments() as $attachment) {
            if (! $attachment instanceof Attachment) {
                continue;
            }

            $name = self::decode($attachment->getName());
            $bytes = $attachment->getContent();
            $type = new finfo(\FILEINFO_MIME_TYPE)->buffer($bytes);

            if (\in_array($type, self::IMAGE_TYPES, true)) {
                $images[] = new IncomingImage($attachment->getId(), $name, $bytes);
            } else {
                $otherAttachments[] = $name;
            }
        }

        $id = trim((string) $message->getMessageId());

        return new self(
            '' !== $id ? $id : hash('sha256', $raw),
            $sender instanceof Address ? mb_strtolower(trim($sender->mail)) : '',
            trim(self::decode((string) $message->getSubject())),
            $message->getHTMLBody(),
            $message->getTextBody(),
            1 === preg_match(self::AUTOMATIC, $message->getHeader()->raw ?? ''),
            $images,
            $otherAttachments,
        );
    }

    /** The library leaves encoded words as they are where `ext-imap` is missing. */
    private static function decode(string $value): string
    {
        if (! str_contains($value, '=?')) {
            return $value;
        }

        $decoded = iconv_mime_decode($value, \ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return false !== $decoded ? $decoded : $value;
    }
}
