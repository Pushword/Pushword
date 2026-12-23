<?php

declare(strict_types=1);

namespace Pushword\Core\Tests;

use Doctrine\DBAL\Connection;

trait RowOrderTrait
{
    /**
     * A query which asks for no order gets its rows in that of the table, and PostgreSQL moves
     * those it updates. SQLite reads them backwards on demand: for tests of the `sqlite` group.
     *
     * @param callable(): string $export
     */
    private static function assertTheRowsKeepTheirOrder(Connection $connection, callable $export): void
    {
        $expected = $export();

        try {
            $connection->executeStatement('PRAGMA reverse_unordered_selects = ON');

            self::assertSame($expected, $export());
        } finally {
            $connection->executeStatement('PRAGMA reverse_unordered_selects = OFF');
        }
    }
}
