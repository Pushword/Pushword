<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Doctrine;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Doctrine\AutomationRevisionJsonType;

final class AutomationRevisionJsonTypeTest extends TestCase
{
    public function testLargeSnapshotsUseLevelOneCompressionAndStillFitAJsonColumn(): void
    {
        $type = new AutomationRevisionJsonType();
        $platform = new SQLitePlatform();
        $snapshot = [['bodyMarkdown' => str_repeat("Café / welcome\n", 200), 'rule' => ['value' => 1.0]]];
        $json = json_encode($snapshot, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
        $stored = $type->convertToDatabaseValue($snapshot, $platform);
        self::assertLessThan(\strlen($json), \strlen($stored));
        $compressed = gzcompress($json, 1);
        self::assertIsString($compressed);
        self::assertSame(json_encode(base64_encode($compressed), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), $stored);
        self::assertSame($snapshot, $type->convertToPHPValue($stored, $platform));
        self::assertSame($snapshot, $type->convertToPHPValue($json, $platform));
    }

    public function testSmallSnapshotsStayUncompressed(): void
    {
        $type = new AutomationRevisionJsonType();
        $platform = new SQLitePlatform();
        self::assertSame('[]', $type->convertToDatabaseValue([], $platform));
        self::assertSame([], $type->convertToPHPValue('[]', $platform));
        // The encoded and plain forms are both 22 bytes.
        self::assertSame('["aaaaaaaaaaaaaaaaaa"]', $type->convertToDatabaseValue([str_repeat('a', 18)], $platform));
        self::assertSame([null, null], [$type->convertToDatabaseValue(null, $platform), $type->convertToPHPValue(null, $platform)]);
    }

    #[TestWith(['"not base64!"'])]
    #[TestWith(['"YWJj"'])]
    public function testCorruptedSnapshotsAreRejected(string $stored): void
    {
        $this->expectException(ValueNotConvertible::class);

        new AutomationRevisionJsonType()->convertToPHPValue($stored, new SQLitePlatform());
    }
}
