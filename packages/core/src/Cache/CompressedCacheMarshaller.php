<?php

declare(strict_types=1);

namespace Pushword\Core\Cache;

use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;

/** Compresses large render cache values while keeping existing entries readable. */
final readonly class CompressedCacheMarshaller implements MarshallerInterface
{
    private const int MIN_SIZE = 16384;

    private const string PREFIX = "\xFFPWZLIB\0";

    public function __construct(private MarshallerInterface $inner)
    {
    }

    /**
     * @param array<mixed>  $values
     * @param ?array<mixed> $failed
     *
     * @return array<string>
     */
    public function marshall(array $values, ?array &$failed): array
    {
        $entries = [];
        foreach ($this->inner->marshall($values, $failed) as $id => $value) {
            if (! \is_string($value)) {
                $failed[] = $id;

                continue;
            }

            $entries[$id] = $this->compress($value);
        }

        return $entries;
    }

    public function unmarshall(string $value): mixed
    {
        if (str_starts_with($value, self::PREFIX)) {
            $value = \function_exists('gzinflate') ? @gzinflate(substr($value, \strlen(self::PREFIX))) : false;
            if (false === $value) {
                throw new CacheException('Unable to decode a compressed render cache entry.');
            }
        }

        return $this->inner->unmarshall($value);
    }

    private function compress(string $value): string
    {
        $size = \strlen($value);
        if ($size < self::MIN_SIZE || ! \function_exists('gzdeflate')) {
            return $value;
        }

        $compressed = gzdeflate($value, 1);

        return false !== $compressed && \strlen($compressed) + \strlen(self::PREFIX) < $size
            ? self::PREFIX.$compressed
            : $value;
    }
}
