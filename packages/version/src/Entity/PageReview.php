<?php

declare(strict_types=1);

namespace Pushword\Version\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\SharedTrait\IdTrait;
use Pushword\Core\Entity\User;

#[ORM\Entity]
#[ORM\Table(name: 'page_review')]
#[ORM\UniqueConstraint(name: 'page_review_assignment', columns: ['page_id', 'reviewer_id', 'revision'])]
class PageReview
{
    use IdTrait;

    public const string STATUS_PENDING = 'pending';

    public const string STATUS_REVIEWED = 'reviewed';

    public const string STATUS_CHANGES = 'changes';

    #[ORM\Column(length: 12)]
    public string $status = self::STATUS_PENDING;

    #[ORM\Column(type: Types::TEXT)]
    public string $response = '';

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $answeredAt = null;

    #[ORM\Column]
    public DateTimeImmutable $requestedAt;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public int $writeVersion = 1;

    /**
     * Snapshots are kept with the request so pruning or resetting version
     * history cannot replace the text a colleague was asked to read.
     *
     * @param array<string, string> $reference
     * @param array<string, string> $submitted
     */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Page $page,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(onDelete: 'SET NULL')]
        public ?User $reviewer,
        #[ORM\Column(length: 180)]
        public string $requestedBy,
        #[ORM\Column(length: 40)]
        public string $revision,
        #[ORM\Column(type: Types::JSON)]
        public array $reference,
        #[ORM\Column(type: Types::JSON)]
        public array $submitted,
        #[ORM\Column]
        public bool $referenceIsLive,
    ) {
        $this->requestedAt = new DateTimeImmutable();
    }

    /** @return array<string, string> */
    public static function snapshot(Page $page, ?string $editor = null): array
    {
        $snapshot = [
            'mainContent' => $page->mainContent,
            'h1' => $page->h1,
            'title' => $page->title,
            'slug' => $page->slug,
            'properties' => $page->getUnmanagedPropertiesAsYaml(),
        ];

        if (null !== $editor) {
            $snapshot['editor'] = $editor;
        }

        return $snapshot;
    }
}
