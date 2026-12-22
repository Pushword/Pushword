<?php

declare(strict_types=1);

namespace Pushword\Version;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Pushword\Version\Entity\ChangeLog;

/**
 * Reclaims what saving a page never can: retention runs on save, so the history of a
 * deleted page is never pruned, nor the snapshots older releases left uncompressed.
 *
 * A deletion the change journal can still restore brings the row back under its own
 * identifier, history included, so that history stays as long as the journal entry.
 */
final readonly class HistoryPruner
{
    /** The retention tier that keeps every version, see {@see Versionner::pruneOldVersions()}. */
    private const int KEEP_DAYS = 30;

    private const int CHUNK = 500;

    public function __construct(
        private Versionner $versionner,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @return array{entities: int, versions: int, logs: int} what was deleted */
    public function prune(): array
    {
        $before = new DateTimeImmutable('-'.self::KEEP_DAYS.' days');
        $deleted = ['entities' => 0, 'versions' => 0, 'logs' => 0];

        foreach (Versionner::versionableTypes() as $type => $class) {
            $live = array_fill_keys($this->liveIds($class), true);

            // An empty table next to a full history reads as a wrong or half-restored
            // database rather than as a site whose every page was deleted.
            if ([] === $live) {
                continue;
            }

            $kept = $live + $this->restorableIds($class);
            foreach ($this->versionner->getVersionedIds($type) as $id) {
                if (isset($live[$id])) {
                    $deleted['versions'] += $this->versionner->pruneOldVersions($type, $id);
                    $this->versionner->compressLegacyVersions($type, $id);
                } elseif (! isset($kept[$id]) && $this->isOlderThan($before, $type, $id)) {
                    ++$deleted['entities'];
                    $deleted['versions'] += \count($this->versionner->getVersions($type, $id));
                    $this->versionner->reset($type, $id);
                }
            }

            $deleted['logs'] += $this->pruneActivityLog($type, $kept, $before);
        }

        $this->reclaimSpace();

        return $deleted;
    }

    /**
     * @param class-string $class
     *
     * @return list<int>
     */
    private function liveIds(string $class): array
    {
        /** @var list<int> */
        return $this->entityManager->createQueryBuilder()
            ->select('e.id')
            ->from($class, 'e')
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * @param class-string $class
     *
     * @return array<int, true>
     */
    private function restorableIds(string $class): array
    {
        $ids = [];
        $deletions = $this->entityManager->getConnection()->iterateAssociative(
            'SELECT type, subject_id FROM change_log WHERE action = ?',
            [ChangeLog::DELETED],
        );
        foreach ($deletions as ['type' => $type, 'subject_id' => $id]) {
            if (\is_string($type) && is_a($type, $class, true) && is_numeric($id)) {
                $ids[(int) $id] = true;
            }
        }

        return $ids;
    }

    private function isOlderThan(DateTimeImmutable $before, string $type, int $id): bool
    {
        $latest = $this->versionner->getLatestVersion($type, $id);
        if (null === $latest) {
            return true;
        }

        $savedAt = $this->versionner->timestampOf($latest);

        return null !== $savedAt && $savedAt < $before->getTimestamp();
    }

    /** @param array<int, true> $kept */
    private function pruneActivityLog(string $type, array $kept, DateTimeImmutable $before): int
    {
        $connection = $this->entityManager->getConnection();
        /** @var list<int|string> $logged */
        $logged = $connection->fetchFirstColumn('SELECT DISTINCT entity_id FROM version_log WHERE type = ?', [$type]);
        $gone = array_filter(array_map(intval(...), $logged), static fn (int $id): bool => ! isset($kept[$id]));

        $deleted = 0;
        foreach (array_chunk($gone, self::CHUNK) as $ids) {
            $deleted += (int) $connection->executeStatement(
                'DELETE FROM version_log WHERE type = ? AND created_at < ? AND entity_id IN (?)',
                [$type, $before, $ids],
                [Types::STRING, Types::DATETIME_IMMUTABLE, ArrayParameterType::INTEGER],
            );
        }

        return $deleted;
    }

    /**
     * SQLite keeps freed pages in the file until told otherwise, and rewriting it locks
     * the site out: only worth it once a quarter of the file is empty.
     */
    private function reclaimSpace(): void
    {
        $connection = $this->entityManager->getConnection();
        if (! $connection->getDatabasePlatform() instanceof SQLitePlatform || $connection->isTransactionActive()) {
            return;
        }

        /** @var int|string $free */
        $free = $connection->fetchOne('PRAGMA freelist_count');
        /** @var int|string $total */
        $total = $connection->fetchOne('PRAGMA page_count');
        if (4 * (int) $free > (int) $total) {
            $connection->executeStatement('VACUUM');
        }
    }
}
