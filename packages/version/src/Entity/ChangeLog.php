<?php

declare(strict_types=1);

namespace Pushword\Version\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One change made by the team to anything but the content of a page or snippet,
 * which {@see VersionLog} follows. Written through DBAL by ChangeJournal.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'change_log')]
#[ORM\Index(name: 'idx_change_log_created', columns: ['created_at'])]
#[ORM\Index(name: 'idx_change_log_subject', columns: ['type', 'subject_id'])]
class ChangeLog
{
    public const string CREATED = 'created';

    public const string UPDATED = 'updated';

    public const string DELETED = 'deleted';

    public const string RESTORED = 'restored';

    public const int LABEL_MAX_LENGTH = 255;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    public ?int $id = null;

    /** Entity class, or a site-chosen name for a write made outside Doctrine. */
    #[ORM\Column(length: 180)]
    public string $type = '';

    #[ORM\Column(length: 64)]
    public string $subjectId = '';

    #[ORM\Column(length: 10)]
    public string $action = self::UPDATED;

    #[ORM\Column(length: self::LABEL_MAX_LENGTH, nullable: true)]
    public ?string $label = null;

    #[ORM\Column(length: 300)]
    public string $actor = '';

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    public ?int $apiTokenId = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $route = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $createdAt;

    /** @var resource|string|null zlib-compressed JSON, decoded on demand so lists stay cheap */
    #[ORM\Column(type: Types::BLOB, nullable: true)]
    public $payload;

    /** @param array<string, array{mixed, mixed}> $changes */
    public static function encode(array $changes): ?string
    {
        if ([] === $changes) {
            return null;
        }

        $json = json_encode($changes, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);

        return gzcompress($json, 6) ?: null;
    }

    /** @return array<string, array{mixed, mixed}> field => [before, after] */
    public function changes(): array
    {
        $payload = \is_resource($this->payload) ? stream_get_contents($this->payload, -1, 0) : $this->payload;
        if (! \is_string($payload) || '' === $payload) {
            return [];
        }

        /** @var array<string, array{mixed, mixed}> */
        return json_decode((string) gzuncompress($payload), true, flags: \JSON_THROW_ON_ERROR);
    }

    public function shortType(): string
    {
        return substr(strrchr('\\'.$this->type, '\\') ?: '', 1);
    }
}
