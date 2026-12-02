<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Cache;

use PHPUnit\Framework\TestCase;
use Pushword\Core\Cache\CompressedCacheMarshaller;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;

final class CompressedCacheMarshallerTest extends TestCase
{
    public function testCompressesLargeValuesAndReadsLegacyEntries(): void
    {
        $inner = new DefaultMarshaller();
        $marshaller = new CompressedCacheMarshaller($inner);
        $values = [
            'small' => str_repeat('x', 16372), // 16383 bytes with the serialization header
            'minimum' => str_repeat('x', 16373),
            'large' => [str_repeat('<p>Fragment</p>', 2000), '<h2>Title</h2>'],
        ];
        $failed = null;
        $uncompressed = array_map(serialize(...), $values);
        $entries = $marshaller->marshall($values, $failed);

        self::assertSame([], $failed);
        self::assertSame($uncompressed['small'], $entries['small']);
        self::assertLessThan(\strlen($uncompressed['minimum']) / 4, \strlen($entries['minimum']));
        self::assertLessThan(\strlen($uncompressed['large']) / 4, \strlen($entries['large']));
        self::assertSame($values['large'], $marshaller->unmarshall($entries['large']));
        self::assertSame($values['large'], $marshaller->unmarshall($uncompressed['large']));
    }

    public function testKeepsLargeValuesWhenCompressionWouldGrowThem(): void
    {
        $inner = new DefaultMarshaller();
        $marshaller = new CompressedCacheMarshaller($inner);
        $bytes = '';
        for ($i = 0; $i < 1024; ++$i) {
            $bytes .= hash('sha256', (string) $i, true);
        }

        $failed = null;
        self::assertSame($inner->marshall(['noise' => $bytes], $failed), $marshaller->marshall(['noise' => $bytes], $failed));
    }

    public function testRejectsTruncatedCompressedValues(): void
    {
        $marshaller = new CompressedCacheMarshaller(new DefaultMarshaller());
        $failed = null;
        $entry = $marshaller->marshall(['large' => str_repeat('<p>cached HTML</p>', 1500)], $failed)['large'];

        $this->expectException(CacheException::class);
        $marshaller->unmarshall(substr($entry, 0, 10));
    }
}
