<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\JsonType;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Revisions were JSON arrays or objects. A JSON string holds a compressed snapshot in the same column. */
#[Exclude]
final class AutomationRevisionJsonType extends JsonType
{
    public const string NAME = 'newsletter_automation_revision_json';

    #[Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        $json = parent::convertToDatabaseValue($value, $platform);
        if (null === $json) {
            return null;
        }

        $compressed = gzcompress($json, 1);
        if (false === $compressed) {
            return $json;
        }

        $encoded = json_encode(base64_encode($compressed), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);

        return \strlen($encoded) < \strlen($json) ? $encoded : $json;
    }

    #[Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): mixed
    {
        $decoded = parent::convertToPHPValue($value, $platform);
        if (! \is_string($decoded)) {
            return $decoded;
        }

        $compressed = base64_decode($decoded, true);
        $json = false === $compressed ? false : @gzuncompress($compressed);
        if (false === $json) {
            throw ValueNotConvertible::new($value, self::NAME, 'Invalid compressed automation revision.');
        }

        return parent::convertToPHPValue($json, $platform);
    }
}
