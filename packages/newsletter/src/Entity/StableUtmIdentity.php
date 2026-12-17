<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use ReflectionClass;
use Symfony\Component\Uid\Uuid;

trait StableUtmIdentity
{
    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    private ?string $utmId = null;

    public function getUtmId(): string
    {
        if (null !== $this->utmId) {
            return $this->utmId;
        }

        // Reading a tracking ID during delivery must not advance an editor's version.
        if (null !== $this->id) {
            return self::utmIdFor($this->id);
        }

        return $this->utmId = self::utmIdFor(Uuid::v7()->toRfc4122());
    }

    private static function utmIdFor(int|string $id): string
    {
        return strtolower(new ReflectionClass(self::class)->getShortName()).'-'.$id;
    }
}
