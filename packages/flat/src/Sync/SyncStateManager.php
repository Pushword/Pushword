<?php

declare(strict_types=1);

namespace Pushword\Flat\Sync;

use DateTimeInterface;

use function Safe\json_decode;
use function Safe\json_encode;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Manages sync state tracking for flat file synchronization.
 * Stores timestamps and conflict logs per host.
 */
final class SyncStateManager implements ResetInterface
{
    private const int MAX_CONFLICT_ENTRIES = 100;

    /** @var array<string, array<string, mixed>> */
    private array $stateCache = [];

    public function __construct(
        private readonly string $varDir,
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /** A worker outlives the syncs other processes record meanwhile. */
    public function reset(): void
    {
        $this->stateCache = [];
    }

    /**
     * Whether an entity appeared after the sync at $lastSyncTime. No file mirrors it yet, so
     * its missing file does not mean someone removed it: an import must keep it.
     */
    public static function isNewSince(int $lastSyncTime, ?DateTimeInterface $createdAt): bool
    {
        $creationTime = (int) $createdAt?->getTimestamp();

        // Later than now, the date is the one of the file the entity was imported from.
        return 0 < $lastSyncTime && $creationTime > $lastSyncTime && $creationTime <= time();
    }

    /**
     * When any of these hosts last synced what they all share: each of them dates
     * media.csv, so one host compared with its own time reads another's sync as an edit.
     *
     * @param array<string> $hosts
     */
    public function getLatestSyncTime(string $entityType, array $hosts): int
    {
        return max([0, ...array_map(fn (string $host): int => $this->getLastSyncTime($entityType, $host), array_values($hosts))]);
    }

    /**
     * Get the last sync time for a specific entity type and host.
     */
    public function getLastSyncTime(string $entityType, ?string $host = null): int
    {
        $state = $this->loadState($host);
        $value = $state[$entityType] ?? 0;

        return \is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Get the last sync direction (import/export).
     */
    public function getLastDirection(?string $host = null): ?string
    {
        $state = $this->loadState($host);
        $direction = $state['lastDirection'] ?? null;

        return \is_string($direction) ? $direction : null;
    }

    /**
     * Get the timestamp of the last sync operation.
     */
    public function getLastSyncAt(?string $host = null): int
    {
        $state = $this->loadState($host);
        $value = $state['lastSyncAt'] ?? 0;

        return \is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Record an import operation for a specific entity type.
     */
    public function recordImport(string $entityType, ?string $host = null): void
    {
        $this->recordSync($entityType, 'import', $host);
    }

    /**
     * Record an export operation for a specific entity type.
     */
    public function recordExport(string $entityType, ?string $host = null): void
    {
        $this->recordSync($entityType, 'export', $host);
    }

    /**
     * Record a conflict that occurred during sync.
     *
     * @param array{
     *     entityType: string,
     *     entityId: int|string|null,
     *     field?: string,
     *     flatValue?: string,
     *     dbValue?: string,
     *     winner: string,
     *     backupFile?: string
     * } $conflictData
     */
    public function recordConflict(array $conflictData, ?string $host = null): void
    {
        $conflicts = $this->loadConflicts($host);

        $conflicts[] = [
            'conflictId' => uniqid('conflict_', true),
            'conflictDate' => date('Y-m-d H:i:s'),
            ...$conflictData,
        ];

        // Keep only the last MAX_CONFLICT_ENTRIES entries
        if (\count($conflicts) > self::MAX_CONFLICT_ENTRIES) {
            $conflicts = \array_slice($conflicts, -self::MAX_CONFLICT_ENTRIES);
        }

        $this->saveConflicts($conflicts, $host);
    }

    /**
     * Get all recorded conflicts for a host.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getConflicts(?string $host = null): array
    {
        return $this->loadConflicts($host);
    }

    /**
     * Clear all recorded conflicts for a host.
     */
    public function clearConflicts(?string $host = null): void
    {
        $this->filesystem->remove($this->getConflictsFilePath($host));
    }

    /**
     * Reset all sync state for a host.
     */
    public function resetState(?string $host = null): void
    {
        $cacheKey = $host ?? '__default__';
        unset($this->stateCache[$cacheKey]);
        $this->filesystem->remove($this->getStateFilePath($host));
    }

    private function recordSync(string $entityType, string $direction, ?string $host): void
    {
        $state = $this->loadState($host);
        $now = time();

        $state[$entityType] = $now;
        $state['lastDirection'] = $direction;
        $state['lastSyncAt'] = $now;

        $this->saveState($state, $host);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadState(?string $host): array
    {
        $cacheKey = $host ?? '__default__';
        if (isset($this->stateCache[$cacheKey])) {
            return $this->stateCache[$cacheKey];
        }

        $filePath = $this->getStateFilePath($host);

        if (! $this->filesystem->exists($filePath)) {
            return $this->stateCache[$cacheKey] = [];
        }

        try {
            $content = $this->filesystem->readFile($filePath);
        } catch (IOException) {
            return $this->stateCache[$cacheKey] = [];
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($content, true);
        $this->stateCache[$cacheKey] = $decoded;

        return $decoded;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function saveState(array $state, ?string $host): void
    {
        $cacheKey = $host ?? '__default__';
        $this->stateCache[$cacheKey] = $state;
        $this->ensureDirectory();
        $filePath = $this->getStateFilePath($host);
        $this->filesystem->dumpFile($filePath, json_encode($state, \JSON_PRETTY_PRINT));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadConflicts(?string $host): array
    {
        $filePath = $this->getConflictsFilePath($host);

        if (! $this->filesystem->exists($filePath)) {
            return [];
        }

        try {
            $content = $this->filesystem->readFile($filePath);
        } catch (IOException) {
            return [];
        }

        /** @var array<int, array<string, mixed>> */
        return json_decode($content, true);
    }

    /**
     * @param array<int, array<string, mixed>> $conflicts
     */
    private function saveConflicts(array $conflicts, ?string $host): void
    {
        $this->ensureDirectory();
        $filePath = $this->getConflictsFilePath($host);
        $this->filesystem->dumpFile($filePath, json_encode($conflicts, \JSON_PRETTY_PRINT));
    }

    private function getStateFilePath(?string $host): string
    {
        $hostKey = $this->normalizeHost($host);

        return $this->varDir.'/flat-sync/'.$hostKey.'.json';
    }

    private function getConflictsFilePath(?string $host): string
    {
        $hostKey = $this->normalizeHost($host);

        return $this->varDir.'/flat-sync/'.$hostKey.'_conflicts.json';
    }

    private function normalizeHost(?string $host): string
    {
        if (null === $host || '' === $host) {
            return 'default';
        }

        // Replace special characters with underscores
        return preg_replace('/[^a-zA-Z0-9_-]/', '_', $host) ?? $host;
    }

    private function ensureDirectory(): void
    {
        $this->filesystem->mkdir($this->varDir.'/flat-sync');
    }
}
