<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Exact namespace predicates for Eloquent queries and relational comparisons.
 *
 * @api Stable class surface consumed by the standalone workflow-server.
 */
final class NamespaceIdentity
{
    public static function columnsEqual(QueryBuilder $query, string $left, string $right): string
    {
        $left = $query->getGrammar()
            ->wrap($left);
        $right = $query->getGrammar()
            ->wrap($right);
        $comparison = match ($query->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => "CAST({$left} AS BINARY) = CAST({$right} AS BINARY)",
            'sqlite' => "CAST({$left} AS BLOB) = CAST({$right} AS BLOB)",
            'pgsql' => "CAST({$left} AS TEXT) COLLATE \"C\" = CAST({$right} AS TEXT) COLLATE \"C\"",
            'sqlsrv' => "CONVERT(varbinary(max), {$left}) = CONVERT(varbinary(max), {$right})",
            default => "{$left} = {$right}",
        };

        return "({$comparison} OR ({$left} IS NULL AND {$right} IS NULL))";
    }

    /**
     * @template TModel of Model
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     */
    public static function constrain(Builder $query, ?string $namespace): Builder
    {
        $column = $query->getModel()
            ->qualifyColumn('namespace');
        self::constrainColumn($query, $column, $namespace);

        return $query;
    }

    /**
     * Add an indexed namespace predicate plus an exact comparison for database
     * collations that otherwise fold case or accents.
     */
    public static function constrainColumn(Builder|QueryBuilder $query, string $column, ?string $namespace): void
    {
        $query->where($column, $namespace);
        if ($namespace === null) {
            return;
        }

        // Retain the ordinary indexed predicate and enforce exact identity
        // even when the database's default collation folds case.
        $base = $query instanceof Builder ? $query->getQuery() : $query;
        $column = $base
            ->getGrammar()
            ->wrap($column);
        $comparison = match ($base->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => "CAST({$column} AS BINARY) = CAST(? AS BINARY)",
            'sqlite' => "CAST({$column} AS BLOB) = CAST(? AS BLOB)",
            'pgsql' => "CAST({$column} AS TEXT) COLLATE \"C\" = CAST(? AS TEXT) COLLATE \"C\"",
            'sqlsrv' => "CONVERT(varbinary(max), {$column}) = CONVERT(varbinary(max), CAST(? AS nvarchar(max)))",
            default => null,
        };
        if ($comparison !== null) {
            $query->whereRaw($comparison, [$namespace]);
        }
    }
}
