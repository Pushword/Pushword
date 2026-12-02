<?php

declare(strict_types=1);

namespace Pushword\Core\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SensitiveParameter;

#[ORM\Entity]
#[ORM\Table(name: 'api_access_token')]
class ApiAccessToken
{
    public const string PREFIX = 'pw_api_';

    public const string READ = 'read';

    public const string DRAFT = 'draft';

    public const string PUBLISH = 'publish';

    public const string ADMIN = 'admin';

    public const string SECTION_PREFIX = 'section:';

    #[ORM\Id, ORM\Column(type: Types::INTEGER), ORM\GeneratedValue]
    public private(set) ?int $id = null;

    #[ORM\Column(length: 64, unique: true)]
    private string $secretHash;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?DateTimeImmutable $revokedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?DateTimeImmutable $lastUsedAt = null;

    /** @param list<string> $permissions */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public User $user,
        #[ORM\Column(length: 100)]
        public string $name,
        #[ORM\Column(length: 255, nullable: true)]
        public ?string $host,
        #[ORM\Column(type: Types::JSON)]
        public array $permissions,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $expiresAt,
        #[SensitiveParameter]
        string $secret,
    ) {
        $this->secretHash = hash('sha256', $secret);
    }

    public function allows(string $permission): bool
    {
        return \in_array($permission, $this->permissions, true);
    }

    public function hasFullAccess(): bool
    {
        return null === $this->host && $this->allows(self::ADMIN);
    }

    public function allowsSection(string $section): bool
    {
        return null === $this->host && ($this->hasFullAccess() || $this->allows(self::SECTION_PREFIX.$section));
    }
}
