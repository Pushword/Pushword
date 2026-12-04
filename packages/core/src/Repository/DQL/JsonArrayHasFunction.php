<?php

declare(strict_types=1);

namespace Pushword\Core\Repository\DQL;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\AST\PathExpression;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;
use Override;

/** Tests membership in a JSON array of strings and returns 0 or 1. */
final class JsonArrayHasFunction extends FunctionNode
{
    private PathExpression $column;

    private Node $value;

    #[Override]
    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);

        $this->column = $parser->StateFieldPathExpression();
        $parser->match(TokenType::T_COMMA);
        $this->value = $parser->StringPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    #[Override]
    public function getSql(SqlWalker $sqlWalker): string
    {
        $column = $this->column->dispatch($sqlWalker);
        $value = $this->value->dispatch($sqlWalker);
        $platform = $sqlWalker->getConnection()->getDatabasePlatform();

        return match (true) {
            $platform instanceof SQLitePlatform => "EXISTS (SELECT 1 FROM JSON_EACH($column) AS item WHERE item.type = 'text' AND item.value = $value)",
            $platform instanceof PostgreSQLPlatform => "CASE WHEN CAST($column AS JSONB) @> JSONB_BUILD_ARRAY(CAST($value AS TEXT)) THEN 1 ELSE 0 END",
            default => "EXISTS (SELECT 1 FROM JSON_TABLE($column, '$[*]' COLUMNS (tag LONGTEXT PATH '$')) AS item WHERE CAST(item.tag AS BINARY) = CAST($value AS BINARY))",
        };
    }
}
