<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Cache;

use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Cache\SelfCleaningCachePool;
use RuntimeException;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Filesystem\Filesystem;

final class SelfCleaningCachePoolTest extends TestCase
{
    private string $maintenanceDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->maintenanceDir = sys_get_temp_dir().'/pw-markdown-maintenance-'.uniqid();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->maintenanceDir);

        parent::tearDown();
    }

    public function testFirstAccessClearsLegacyImmortalEntriesOnlyOnce(): void
    {
        $inner = $this->recordingPool();
        $item = $inner->getItem('legacy');
        $item->set('immortal');

        $inner->save($item);

        $pool = $this->pool($inner);

        self::assertFalse($pool->getItem('legacy')->isHit());
        self::assertSame(1, $inner->clearCalls);

        $this->pool($inner)->getItem('another-process');
        self::assertSame(1, $inner->clearCalls);
    }

    public function testDailyMaintenanceDropsExpiredEntriesOnceWithoutOpeningThePool(): void
    {
        $marker = $this->dueMarker();
        $inner = $this->recordingPool();
        $pool = $this->pool($inner);
        $expired = $this->maintenanceDir.'/pools/current/A/B/expired';
        $this->entry($expired, -7200);

        $pool->getItem('first');

        self::assertFileDoesNotExist($expired);
        self::assertSame('1', file_get_contents($marker));
        self::assertGreaterThan(time() - 60, filemtime($marker));

        $this->entry($expired, -7200);
        $pool->getItem('second');
        $this->pool($inner)->getItem('another-process');

        self::assertFileExists($expired);
        self::assertSame(0, $inner->clearCalls);
        self::assertSame(0, $inner->pruneCalls);
    }

    public function testInterruptedMaintenanceWaitsForTheNextDay(): void
    {
        $marker = $this->dueMarker();
        new Filesystem()->mkdir($this->maintenanceDir.'/pools/current');
        // Reading the date of a dangling link throws, and stops the sweep there.
        symlink($this->maintenanceDir.'/missing', $this->maintenanceDir.'/pools/current/dangling');

        $this->pool($this->recordingPool())->getItem('any');

        clearstatcache();
        self::assertGreaterThan(time() - 60, filemtime($marker));
    }

    /** The sweep reads the date of a file instead of the expiry written in it. */
    public function testSymfonyDatesAnEntryWithItsExpiry(): void
    {
        $adapter = new FilesystemAdapter('current', 0, $this->maintenanceDir.'/pools');
        $expiry = time() + 7200;
        $adapter->save($adapter->getItem('entry')->set('value')->expiresAt(new DateTimeImmutable('@'.$expiry)));

        $files = glob($this->maintenanceDir.'/pools/current/*/*/*');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        self::assertEqualsWithDelta($expiry, filemtime($files[0]), 1);
    }

    public function testDailyMaintenanceDropsExpiredEntriesOfAbandonedNamespaces(): void
    {
        $filesystem = new Filesystem();
        $marker = $this->maintenanceDir.'/.maintenance/prod/markdown-maintenance';
        $otherMarker = $this->maintenanceDir.'/.maintenance/dev/markdown-maintenance';
        $expired = $this->maintenanceDir.'/abandoned/A/B/expired';
        $valid = $this->maintenanceDir.'/other-env/A/B/valid';
        $beingWritten = $this->maintenanceDir.'/other-env/temporary';
        foreach ([$marker => -86401, $otherMarker => -86401, $expired => -7200, $valid => 86400, $beingWritten => -5] as $file => $age) {
            $filesystem->dumpFile($file, '1');
            touch($file, time() + $age);
        }

        new SelfCleaningCachePool($this->recordingPool(), \dirname($marker), $this->maintenanceDir)->getItem('any');

        self::assertDirectoryDoesNotExist($this->maintenanceDir.'/abandoned');
        self::assertFileExists($valid);
        self::assertFileExists($beingWritten);
        self::assertFileExists($otherMarker);
    }

    public function testRecentMarkerFromAnOlderMaintenanceVersionClearsLegacyEntries(): void
    {
        new Filesystem()->dumpFile($this->maintenanceDir.'/markdown-maintenance', '0');
        $inner = $this->recordingPool();
        $item = $inner->getItem('legacy');
        $item->set('immortal');

        $inner->save($item);

        $pool = $this->pool($inner);

        self::assertFalse($pool->getItem('legacy')->isHit());
        self::assertSame(1, $inner->clearCalls);
    }

    public function testFailedClearIsRetriedByTheNextProcess(): void
    {
        $inner = self::createStub(AdapterInterface::class);
        $inner->method('clear')->willReturn(false);

        $this->pool($inner)->hasItem('any');

        self::assertFileDoesNotExist($this->maintenanceDir.'/markdown-maintenance');
    }

    public function testMaintenanceFailureDoesNotBreakCacheAccess(): void
    {
        $inner = $this->recordingPool(throwOnClear: true);
        $item = $inner->getItem('available');
        $item->set('value');

        $inner->save($item);

        $pool = $this->pool($inner);

        self::assertSame('value', $pool->getItem('available')->get());
    }

    /** @param Closure(SelfCleaningCachePool): mixed $access */
    #[DataProvider('provideCacheAccesses')]
    public function testEveryCacheAccessRunsDueMaintenance(Closure $access): void
    {
        $this->dueMarker();
        $expired = $this->maintenanceDir.'/pools/current/A/B/expired';
        $this->entry($expired, -7200);

        $access($this->pool($this->recordingPool()));

        self::assertFileDoesNotExist($expired);
    }

    /** @return iterable<string, array{Closure(SelfCleaningCachePool): mixed}> */
    public static function provideCacheAccesses(): iterable
    {
        yield 'getItems' => [static fn (SelfCleaningCachePool $pool): iterable => $pool->getItems(['key'])];
        yield 'hasItem' => [static fn (SelfCleaningCachePool $pool): bool => $pool->hasItem('key')];
        yield 'save' => [static fn (SelfCleaningCachePool $pool): bool => $pool->save(new ArrayAdapter()->getItem('key'))];
        yield 'saveDeferred' => [static fn (SelfCleaningCachePool $pool): bool => $pool->saveDeferred(new ArrayAdapter()->getItem('key'))];
        yield 'commit' => [static fn (SelfCleaningCachePool $pool): bool => $pool->commit()];
    }

    public function testMaintenanceIsLeftToTheProcessHoldingTheLock(): void
    {
        $marker = $this->dueMarker();
        $expired = $this->maintenanceDir.'/pools/current/A/B/expired';
        $this->entry($expired, -7200);
        $lock = fopen($this->maintenanceDir.'/markdown-maintenance.lock', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, \LOCK_EX));

        $this->pool($this->recordingPool())->getItem('any');
        fclose($lock);

        clearstatcache();
        self::assertFileExists($expired);
        self::assertLessThan(time() - 86000, filemtime($marker));
    }

    public function testPruneIsDelegatedOnlyToAPruneablePool(): void
    {
        $inner = $this->recordingPool();

        self::assertTrue($this->pool($inner)->prune());
        self::assertSame(1, $inner->pruneCalls);
        self::assertFalse($this->pool(new ArrayAdapter())->prune());
    }

    public function testResetIsDelegatedToTheDecoratedPool(): void
    {
        $inner = $this->recordingPool();

        $this->pool($inner)->reset();

        self::assertSame(1, $inner->resetCalls);
    }

    private function pool(AdapterInterface $inner): SelfCleaningCachePool
    {
        return new SelfCleaningCachePool($inner, $this->maintenanceDir, $this->maintenanceDir.'/pools');
    }

    private function dueMarker(): string
    {
        $marker = $this->maintenanceDir.'/markdown-maintenance';
        $this->entry($marker, -86401);

        return $marker;
    }

    private function entry(string $file, int $age): void
    {
        new Filesystem()->dumpFile($file, '1');
        touch($file, time() + $age);
    }

    /** @return ArrayAdapter&PruneableInterface&object{clearCalls: int, pruneCalls: int, resetCalls: int} */
    private function recordingPool(bool $throwOnClear = false): ArrayAdapter&PruneableInterface
    {
        return new class($throwOnClear) extends ArrayAdapter implements PruneableInterface {
            public int $clearCalls = 0;

            public int $pruneCalls = 0;

            public int $resetCalls = 0;

            public function __construct(private readonly bool $throwOnClear)
            {
                parent::__construct();
            }

            public function clear(string $prefix = ''): bool
            {
                ++$this->clearCalls;
                if ($this->throwOnClear) {
                    throw new RuntimeException('maintenance failed');
                }

                return parent::clear($prefix);
            }

            public function prune(): bool
            {
                ++$this->pruneCalls;

                return true;
            }

            public function reset(): void
            {
                ++$this->resetCalls;
                parent::reset();
            }
        };
    }
}
