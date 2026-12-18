<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Service\RevisionRetention;

final class RevisionRetentionTest extends TestCase
{
    public function testTheDailyAndWeeklyTiersStartAtExactlyThirtyAndNinetyDays(): void
    {
        $now = 20000 * 86400;
        self::assertNull(RevisionRetention::bucket($now, $now));
        self::assertNull(RevisionRetention::bucket($now - 30 * 86400 + 1, $now));
        self::assertSame('d19970', RevisionRetention::bucket($now - 30 * 86400, $now));
        self::assertSame('d19910', RevisionRetention::bucket($now - 90 * 86400 + 1, $now));
        self::assertSame('w2844', RevisionRetention::bucket($now - 90 * 86400, $now));
    }

    public function testLargeHistoryKeepsTheNewestSavePerPeriodAndBreaksTiesByVersion(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE revisions (owner_id INTEGER, version INTEGER, saved_at TEXT)');
        $day = intdiv(time() - 40 * 86400, 86400) * 86400;
        $week = intdiv(time() - 100 * 86400, 604800) * 604800;
        $insert = static fn (int $owner, int $version, int $time): int|string => $db->insert('revisions', [
            'owner_id' => $owner, 'version' => $version, 'saved_at' => date('Y-m-d H:i:s', $time),
        ]);
        for ($version = 1; $version <= 505; ++$version) {
            $insert(1, $version, $week);
        }

        $insert(1, 506, $week - 1);
        $insert(1, 507, $day - 1);
        $insert(1, 508, $day + 10);
        $insert(1, 509, $day);
        $insert(1, 510, time());
        $insert(1, 511, time());
        $insert(2, 1, $week);
        $insert(2, 2, $week);

        RevisionRetention::prune($db, 'revisions', 'owner_id', 1);

        self::assertSame([505, 506, 507, 508, 510, 511], $db->fetchFirstColumn('SELECT version FROM revisions WHERE owner_id = 1 ORDER BY version'));
        self::assertSame([1, 2], $db->fetchFirstColumn('SELECT version FROM revisions WHERE owner_id = 2 ORDER BY version'));
    }
}
