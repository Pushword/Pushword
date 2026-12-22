<?php

declare(strict_types=1);

namespace Pushword\Core\Repository\DQL;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;
use Override;

/**
 * `BINARY_TEXT(column)` — expose a text column as bytes, for a LIKE that scans the
 * whole corpus. MySQL and MariaDB match a multibyte collation character by character,
 * several times slower than bytes, and a `_bin` collation does not avoid it. Matching
 * becomes case-sensitive there. Other platforms keep the column, and their own LIKE.
 */
final class BinaryTextFunction extends FunctionNode
{
    private Node|string $column;

    #[Override]
    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);

        $this->column = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    #[Override]
    public function getSql(SqlWalker $sqlWalker): string
    {
        $column = $this->column instanceof Node ? $this->column->dispatch($sqlWalker) : $this->column;

        return $sqlWalker->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? \sprintf('CAST(%s AS BINARY)', $column)
            : $column;
    }
}
