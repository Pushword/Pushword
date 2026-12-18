<?php

declare(strict_types=1);

namespace Pushword\Core\Service;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final class RevisionRetention
{
    private const int DAY = 86400;

    private static function cutoff(int $now): int
    {
        return $now - 30 * self::DAY;
    }

    /** A null bucket keeps the revision unconditionally. */
    public static function bucket(int $timestamp, int $now): ?string
    {
        if ($timestamp > self::cutoff($now)) {
            return null;
        }

        return $timestamp > $now - 90 * self::DAY
            ? 'd'.intdiv($timestamp, self::DAY)
            : 'w'.intdiv($timestamp, 7 * self::DAY);
    }

    /**
     * Run inside the archive write transaction. Only dates and version numbers
     * are read, newest first so ties keep the highest version.
     *
     * @param literal-string $table
     * @param literal-string $ownerColumn
     */
    public static function prune(Connection $connection, string $table, string $ownerColumn, int $ownerId): void
    {
        $now = time();
        /** @var iterable<int, string> $versions */
        $versions = $connection->iterateKeyValue(
            "SELECT version, saved_at FROM $table WHERE $ownerColumn = ? AND saved_at <= ? ORDER BY saved_at DESC, version DESC",
            [$ownerId, date('Y-m-d H:i:s', self::cutoff($now))],
        );

        $previous = null;
        $obsolete = [];
        foreach ($versions as $version => $date) {
            $bucket = self::bucket(new DateTimeImmutable($date)->getTimestamp(), $now);
            if (null !== $bucket && $bucket === $previous) {
                $obsolete[] = $version;
            }

            $previous = $bucket;
        }

        foreach (array_chunk($obsolete, 500) as $batch) {
            $connection->executeStatement(
                "DELETE FROM $table WHERE $ownerColumn = ? AND version IN (?)",
                [$ownerId, $batch],
                [ParameterType::INTEGER, ArrayParameterType::INTEGER],
            );
        }
    }
}
