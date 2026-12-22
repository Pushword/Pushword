<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Repository\DQL;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\DQL\BinaryTextFunction;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('integration')]
final class BinaryTextFunctionTest extends KernelTestCase
{
    /** @return iterable<string, array{AbstractPlatform, string}> */
    public static function platforms(): iterable
    {
        yield 'MariaDB scans bytes' => [new MariaDBPlatform(), 'CAST(p0_.main_content AS BINARY)'];
        yield 'MySQL scans bytes' => [new MySQLPlatform(), 'CAST(p0_.main_content AS BINARY)'];
        yield 'PostgreSQL keeps the column' => [new PostgreSQLPlatform(), 'p0_.main_content'];
        yield 'SQLite keeps the column' => [new SQLitePlatform(), 'p0_.main_content'];
    }

    #[DataProvider('platforms')]
    public function testOnlyMySqlFamilyCastsTheColumn(AbstractPlatform $platform, string $expected): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);

        $sqlWalker = self::createStub(SqlWalker::class);
        $sqlWalker->method('getConnection')->willReturn($connection);
        $sqlWalker->method('walkPathExpression')->willReturn('p0_.main_content');

        $query = self::getContainer()->get(EntityManagerInterface::class)
            ->createQuery('SELECT BINARY_TEXT(p.mainContent) FROM '.Page::class.' p');
        $parser = new Parser($query);
        $parser->getLexer()->moveNext(); // SELECT
        $parser->getLexer()->moveNext(); // BINARY_TEXT

        $function = new BinaryTextFunction('BINARY_TEXT');
        $function->parse($parser);

        self::assertSame($expected, $function->getSql($sqlWalker));
    }
}
