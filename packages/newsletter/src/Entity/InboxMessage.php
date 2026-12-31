<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Pushword\Core\Entity\SharedTrait\IdInterface;
use Pushword\Core\Entity\SharedTrait\IdTrait;
use Pushword\Newsletter\Repository\InboxMessageRepository;

/**
 * One mail a newsletter was written from, and whether its author has been sent
 * the preview.
 *
 * It outlives its campaign on purpose: a draft its author deleted must not come
 * back because the mailbox still shows the mail as unread.
 */
#[ORM\Entity(repositoryClass: InboxMessageRepository::class)]
#[ORM\Table(name: 'newsletter_inbox_message')]
#[ORM\UniqueConstraint(name: 'unique_newsletter_inbox_message', columns: ['message_key'])]
class InboxMessage implements IdInterface
{
    use IdTrait;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public private(set) DateTimeImmutable $receivedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public private(set) ?DateTimeImmutable $previewedAt = null;

    /** Null until the mail has been converted, and again once the draft is deleted. */
    #[ORM\ManyToOne(targetEntity: Campaign::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public private(set) ?Campaign $campaign = null;

    /** @var list<string> the names of the images that could not be read */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    public private(set) array $unreadableImages = [];

    /** @var list<string> the names of the attachments a newsletter does not carry */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    public private(set) array $leftOutAttachments = [];

    public function __construct(
        #[ORM\Column(type: Types::STRING, length: 64)]
        public private(set) string $messageKey,
        /** The configured address, which the preview goes to. */
        #[ORM\Column(type: Types::STRING, length: 180)]
        public private(set) string $sender,
    ) {
        $this->receivedAt = new DateTimeImmutable();
    }

    /** Hashed because a `Message-ID` has no useful length limit, and per audience because one mail may be for two. */
    public static function key(Audience $audience, string $messageId): string
    {
        return hash('sha256', $audience->slug."\n".$messageId);
    }

    /**
     * @param list<string> $unreadableImages
     * @param list<string> $leftOutAttachments
     */
    public function becomes(Campaign $campaign, array $unreadableImages, array $leftOutAttachments): void
    {
        $this->campaign = $campaign;
        $this->unreadableImages = $unreadableImages;
        $this->leftOutAttachments = $leftOutAttachments;
    }

    public function markPreviewed(): void
    {
        $this->previewedAt = new DateTimeImmutable();
    }
}
