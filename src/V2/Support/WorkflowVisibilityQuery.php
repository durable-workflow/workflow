<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowSearchAttribute;

/** The Server visibility query language over embedded run summaries. */
final class WorkflowVisibilityQuery
{
    private const SYSTEM_COLUMNS = [
        'WorkflowType' => [
            'column' => 'workflow_type',
            'type' => 'keyword',
        ],
        'WorkflowId' => [
            'column' => 'workflow_instance_id',
            'type' => 'keyword',
        ],
        'RunId' => [
            'column' => 'id',
            'type' => 'keyword',
        ],
        'TaskQueue' => [
            'column' => 'queue',
            'type' => 'keyword',
        ],
        'BuildId' => [
            'column' => 'compatibility',
            'type' => 'keyword',
        ],
        'BuildIds' => [
            'column' => 'compatibility',
            'type' => 'keyword',
        ],
        'StartTime' => [
            'column' => 'started_at',
            'type' => 'datetime',
        ],
        'ExecutionTime' => [
            'column' => 'started_at',
            'type' => 'datetime',
        ],
        'CloseTime' => [
            'column' => 'closed_at',
            'type' => 'datetime',
        ],
    ];

    /**
     * Build the namespace-scoped list before selecting, counting or paginating rows.
     *
     * @param array<string, string> $searchAttributeTypes Types declared by the application.
     * @return Builder<WorkflowRunSummary>
     */
    public function query(?string $namespace, string $query, array $searchAttributeTypes = []): Builder
    {
        /** @var Builder<WorkflowRunSummary> $builder */
        $builder = ConfiguredV2Models::query('run_summary_model', WorkflowRunSummary::class);
        $this->apply($builder, $namespace, $query, $searchAttributeTypes);

        return $builder;
    }

    /**
     * @param Builder<WorkflowRunSummary> $builder
     * @param array<string, string> $searchAttributeTypes
     */
    public function apply(
        Builder $builder,
        ?string $namespace,
        string $query,
        array $searchAttributeTypes = [],
    ): void {
        $query = trim($query);
        $groups = $this->parse($query);
        $namespace = $namespace === null || $namespace === '' ? NamespaceScope::DEFAULT_NAMESPACE : $namespace;
        if ($namespace === '*') {
            throw $this->invalidQuery('Workflow visibility queries require a single namespace.');
        }

        $runs = ConfiguredV2Models::query('run_model', WorkflowRun::class);
        $runId = $runs->getModel()
            ->getQualifiedKeyName();
        $summaryId = $builder->getModel()
            ->getQualifiedKeyName();
        $this->constrainNamespace($runs, $namespace);
        $runs->select($runId);
        $builder->whereIn($summaryId, $runs);

        if ($groups === null) {
            if ($query !== '') {
                $builder->where(static function (Builder $scoped) use ($query): void {
                    $pattern = '%' . $query . '%';
                    $scoped->where($scoped->qualifyColumn('workflow_instance_id'), 'like', $pattern)
                        ->orWhere($scoped->qualifyColumn('business_key'), 'like', $pattern);
                });
            }

            return;
        }

        $configuredTypes = config('workflows.v2.visibility_search_attribute_types', []);
        $namespaceTypes = $configuredTypes[$namespace] ?? [];
        if (! is_array($configuredTypes) || ! is_array($namespaceTypes)) {
            throw $this->invalidQuery(
                sprintf('Visibility search attribute types for namespace [%s] must be a map.', $namespace)
            );
        }
        $searchAttributeTypes = array_replace($namespaceTypes, $searchAttributeTypes);
        $fields = array_column(array_merge(...$groups), 'field');
        $unregistered = array_diff(
            array_unique($fields),
            ['Status', 'ExecutionStatus', ...array_keys(self::SYSTEM_COLUMNS), ...array_keys($searchAttributeTypes)],
        );
        $storedTypes = $this->storedTypes($runs, array_values($unregistered));

        $builder->where(function (Builder $visibility) use (
            $groups,
            $searchAttributeTypes,
            $storedTypes,
            $namespace
        ): void {
            foreach ($groups as $index => $comparisons) {
                $method = $index === 0 ? 'where' : 'orWhere';
                $visibility->{$method}(function (Builder $group) use (
                    $comparisons,
                    $searchAttributeTypes,
                    $storedTypes,
                    $namespace
                ): void {
                    foreach ($comparisons as $comparison) {
                        $this->applyComparison($group, $comparison, $searchAttributeTypes, $storedTypes, $namespace);
                    }
                });
            }
        });
    }

    private function constrainNamespace(Builder $records, string $namespace): void
    {
        if ($namespace !== NamespaceScope::DEFAULT_NAMESPACE) {
            NamespaceIdentity::constrain($records, $namespace);

            return;
        }

        $records->where(static function (Builder $defaults): void {
            $defaults->whereNull($defaults->qualifyColumn('namespace'))
                ->orWhere(
                    static fn (Builder $stored): Builder => NamespaceIdentity::constrain(
                        $stored,
                        NamespaceScope::DEFAULT_NAMESPACE
                    )
                )
                ->orWhere(static fn (Builder $stored): Builder => NamespaceIdentity::constrain($stored, ''));
        });
    }

    /**
     * Existing embedded workflows can write attributes without a registry. Resolve
     * only the keys in this query, and use the durable run's namespace.
     *
     * @param Builder<Model> $runs
     * @param list<string> $fields
     * @return array<string, list<string>>
     */
    private function storedTypes(Builder $runs, array $fields): array
    {
        if ($fields === []) {
            return [];
        }

        $attributes = ConfiguredV2Models::query('search_attribute_model', WorkflowSearchAttribute::class);
        $attributes->whereIn('workflow_run_id', $runs)
            ->whereIn('key', $fields);
        if (in_array($attributes->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $key = $attributes->getQuery()
                ->getGrammar()
                ->wrap('key');
            $attributes->groupBy('key', 'type')
                ->groupByRaw("CAST({$key} AS BINARY)");
        } else {
            $attributes->distinct();
        }
        $rows = $attributes->get(['key', 'type']);
        $types = [];

        foreach ($rows as $row) {
            if ($row instanceof WorkflowSearchAttribute && in_array($row->key, $fields, true)) {
                $types[$row->key][] = $row->type;
            }
        }

        return $types;
    }

    /**
     * @return list<list<array{field: string, operator: string, literal: mixed, bare?: bool}>>|null
     */
    private function parse(string $query): ?array
    {
        if (! $this->looksLikeVisibilityQuery($query)) {
            return null;
        }

        $orParts = $this->splitConditionsByKeyword($query, 'OR');

        if ($orParts === []) {
            throw $this->invalidQuery('Visibility query predicates must use: Field = literal.');
        }

        $groups = [];

        foreach ($orParts as $orPart) {
            $andParts = $this->splitConditionsByKeyword($orPart, 'AND');

            if ($andParts === []) {
                throw $this->invalidQuery('Visibility query predicates must use: Field = literal.');
            }

            $comparisons = [];

            foreach ($andParts as $part) {
                $comparison = $this->parsePredicate($part);

                if ($comparison === null) {
                    throw $this->invalidQuery('Visibility query predicates must use: Field = literal.');
                }

                $comparisons[] = $comparison;
            }

            $groups[] = $comparisons;
        }

        return $groups;
    }

    /**
     * @return array{field: string, operator: string, literal: mixed, bare?: bool}|null
     */
    private function parsePredicate(string $part): ?array
    {
        $part = trim($part);

        if (preg_match('/^NOT\s+(.+)$/i', $part, $matches) === 1) {
            $comparison = $this->parsePredicate($matches[1]);

            return $comparison === null ? null : $this->invertComparison($comparison);
        }

        if (preg_match('/^([A-Za-z][A-Za-z0-9_]*)\s*(=|!=|>=|<=|>|<)\s*(.+)$/', $part, $matches) === 1) {
            $literal = $this->parseLiteral($matches[3]);

            if ($literal === self::invalidLiteral()) {
                throw $this->invalidQuery(sprintf('Visibility query literal [%s] is not valid.', trim($matches[3])));
            }

            return [
                'field' => $matches[1],
                'operator' => $matches[2],
                'literal' => $literal,
            ];
        }

        if (preg_match('/^([A-Za-z][A-Za-z0-9_]*)\s+IN\s*\((.*)\)$/i', $part, $matches) === 1) {
            $literals = $this->parseLiteralList($matches[2]);

            if ($literals === []) {
                throw $this->invalidQuery(
                    sprintf('Visibility query literal list [%s] is not valid.', trim($matches[2]))
                );
            }

            return [
                'field' => $matches[1],
                'operator' => 'IN',
                'literal' => $literals,
            ];
        }

        if (preg_match('/^([A-Za-z][A-Za-z0-9_]*)$/', $part, $matches) === 1) {
            return [
                'field' => $matches[1],
                'operator' => '=',
                'literal' => true,
                'bare' => true,
            ];
        }

        return null;
    }

    /**
     * @param  array{field: string, operator: string, literal: mixed, bare?: bool}  $comparison
     * @return array{field: string, operator: string, literal: mixed, bare?: bool}
     */
    private function invertComparison(array $comparison): array
    {
        if (($comparison['bare'] ?? false) === true && $comparison['operator'] === '=') {
            $comparison['literal'] = false;

            return $comparison;
        }

        $comparison['operator'] = match ($comparison['operator']) {
            '=' => '!=',
            '!=' => '=',
            '>' => '<=',
            '>=' => '<',
            '<' => '>=',
            '<=' => '>',
            'IN' => 'NOT IN',
            'NOT IN' => 'IN',
            default => $comparison['operator'],
        };

        return $comparison;
    }

    private function looksLikeVisibilityQuery(string $query): bool
    {
        return preg_match('/\b[A-Za-z][A-Za-z0-9_]*\s*(=|!=|>=|<=|>|<)\s*/', $query) === 1
            || preg_match('/\b[A-Za-z][A-Za-z0-9_]*\s+IN\s*\(/i', $query) === 1
            || preg_match('/(?:^|\bAND\s+)NOT\s+[A-Za-z][A-Za-z0-9_]*\b/i', $query) === 1;
    }

    /**
     * @return list<string>
     */
    private function splitConditionsByKeyword(string $query, string $keyword): array
    {
        if ($query === '') {
            return [];
        }

        $parts = [];
        $current = '';
        $quote = null;
        $parenDepth = 0;
        $length = strlen($query);
        $keywordLength = strlen($keyword);

        for ($i = 0; $i < $length; $i++) {
            $char = $query[$i];

            if ($quote !== null) {
                $current .= $char;

                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $query[++$i];

                    continue;
                }

                if ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '(') {
                $parenDepth++;
                $current .= $char;

                continue;
            }

            if ($char === ')') {
                $parenDepth--;

                if ($parenDepth < 0) {
                    return [];
                }

                $current .= $char;

                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
                $current .= $char;

                continue;
            }

            if ($parenDepth === 0 && $this->startsKeywordAt($query, $i, $keyword)) {
                $part = trim($current);

                if ($part === '') {
                    return [];
                }

                $parts[] = $part;
                $current = '';
                $i += $keywordLength - 1;

                continue;
            }

            $current .= $char;
        }

        $part = trim($current);

        if ($quote !== null || $parenDepth !== 0 || $part === '') {
            return [];
        }

        $parts[] = $part;

        return $parts;
    }

    /**
     * @return list<mixed>
     */
    private function parseLiteralList(string $raw): array
    {
        $parts = $this->splitCommaList($raw);

        if ($parts === []) {
            return [];
        }

        $literals = [];

        foreach ($parts as $part) {
            $literal = $this->parseLiteral($part);

            if ($literal === self::invalidLiteral()) {
                return [];
            }

            $literals[] = $literal;
        }

        return $literals;
    }

    /**
     * @return list<string>
     */
    private function splitCommaList(string $raw): array
    {
        $parts = [];
        $current = '';
        $quote = null;
        $length = strlen($raw);

        for ($i = 0; $i < $length; $i++) {
            $char = $raw[$i];

            if ($quote !== null) {
                $current .= $char;

                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $raw[++$i];

                    continue;
                }

                if ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
                $current .= $char;

                continue;
            }

            if ($char === ',') {
                $part = trim($current);

                if ($part === '') {
                    return [];
                }

                $parts[] = $part;
                $current = '';

                continue;
            }

            $current .= $char;
        }

        $part = trim($current);

        if ($quote !== null || $part === '') {
            return [];
        }

        $parts[] = $part;

        return $parts;
    }

    private function startsKeywordAt(string $query, int $offset, string $keyword): bool
    {
        $keywordLength = strlen($keyword);

        if (strtolower(substr($query, $offset, $keywordLength)) !== strtolower($keyword)) {
            return false;
        }

        $before = $offset === 0 ? ' ' : $query[$offset - 1];
        $afterOffset = $offset + $keywordLength;
        $after = $afterOffset >= strlen($query) ? ' ' : $query[$afterOffset];

        return ! preg_match('/[A-Za-z0-9_]/', $before)
            && ! preg_match('/[A-Za-z0-9_]/', $after);
    }

    private function parseLiteral(string $raw): mixed
    {
        $raw = trim($raw);

        if ($raw === '') {
            return self::invalidLiteral();
        }

        $quote = $raw[0];

        if (($quote === '"' || $quote === "'") && substr($raw, -1) === $quote && strlen($raw) >= 2) {
            return stripcslashes(substr($raw, 1, -1));
        }

        $lower = strtolower($raw);

        if ($lower === 'true') {
            return true;
        }

        if ($lower === 'false') {
            return false;
        }

        if (preg_match('/^[+-]?\d+$/', $raw) === 1) {
            return (int) $raw;
        }

        if (is_numeric($raw) && preg_match(
            '/^[+-]?(?:\d+\.\d*|\.\d+|\d+[eE][+-]?\d+|\d+\.\d*[eE][+-]?\d+|\.\d+[eE][+-]?\d+)$/',
            $raw
        ) === 1) {
            return (float) $raw;
        }

        if (preg_match('/^[A-Za-z0-9_.:-]+$/', $raw) === 1) {
            return $raw;
        }

        return self::invalidLiteral();
    }

    /**
     * @param Builder<WorkflowRunSummary> $builder
     * @param array{field: string, operator: string, literal: mixed, bare?: bool} $comparison
     * @param array<string, string> $declaredTypes
     * @param array<string, list<string>> $storedTypes
     */
    private function applyComparison(
        Builder $builder,
        array $comparison,
        array $declaredTypes,
        array $storedTypes,
        string $namespace,
    ): void {
        $field = $comparison['field'];
        if ($field === 'Status' || $field === 'ExecutionStatus') {
            $this->applyStatusComparison($builder, $comparison);

            return;
        }

        if (isset(self::SYSTEM_COLUMNS[$field])) {
            $column = self::SYSTEM_COLUMNS[$field];
            $this->applyValue($builder, [$builder->qualifyColumn($column['column'])], $column['type'], $comparison);

            return;
        }

        $type = $this->attributeType($field, $namespace, $declaredTypes[$field] ?? null, $storedTypes[$field] ?? []);
        if (($comparison['bare'] ?? false) && $type !== 'bool') {
            throw $this->invalidValue($field, 'an explicit comparison');
        }

        $builder->whereHas('searchAttributes', function (Builder $attributes) use ($field, $type, $comparison): void {
            $attributes->where('key', $field);
            if (in_array($attributes->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $key = $attributes->getQuery()
                    ->getGrammar()
                    ->wrap('key');
                $attributes->whereRaw("CAST({$key} AS BINARY) = CAST(? AS BINARY)", [$field]);
            }

            if ($type === 'keyword_list') {
                $this->applyKeywordList($attributes, $comparison);

                return;
            }

            $columns = match ($type) {
                'keyword' => ['value_keyword'],
                'text' => ['value_string', 'value_keyword'],
                'int' => ['value_int'],
                'double' => ['value_float', $this->legacyDoubleColumn($attributes)],
                'bool' => ['value_bool'],
                'datetime' => ['value_datetime'],
            };
            $this->applyValue($attributes, $columns, $type, $comparison, attribute: true);
        });
    }

    /**
     * Convert older integer rows to doubles before binding fractional values.
     *
     * @param Builder<*> $attributes
     */
    private function legacyDoubleColumn(Builder $attributes): string|Expression
    {
        return match ($attributes->getConnection()->getDriverName()) {
            'pgsql' => new Expression('CAST(value_int AS double precision)'),
            'sqlite' => new Expression('CAST(value_int AS real)'),
            default => 'value_int',
        };
    }

    /**
     * @param list<string> $storedTypes
     */
    private function attributeType(string $field, string $namespace, mixed $declaredType, array $storedTypes): string
    {
        if ($declaredType !== null) {
            if (! is_string($declaredType)) {
                throw $this->invalidQuery(
                    sprintf('The declared type for search attribute [%s] must be a string.', $field)
                );
            }

            return $this->normalizeSearchAttributeType($declaredType);
        }

        if ($storedTypes === []) {
            throw $this->invalidQuery(
                sprintf('Search attribute [%s] is not defined in namespace [%s].', $field, $namespace)
            );
        }

        if (count($storedTypes) > 1) {
            throw $this->invalidQuery(sprintf(
                'Search attribute [%s] has multiple stored types in namespace [%s]. Declare its type to query it.',
                $field,
                $namespace,
            ));
        }

        return $this->normalizeSearchAttributeType($storedTypes[0]);
    }

    /**
     * @param Builder<*> $builder
     * @param non-empty-list<string|Expression> $columns
     * @param array{field: string, operator: string, literal: mixed, bare?: bool} $comparison
     */
    private function applyValue(
        Builder $builder,
        array $columns,
        string $type,
        array $comparison,
        bool $attribute = false,
    ): void {
        $field = $comparison['field'];
        $operator = $comparison['operator'];
        $literal = $comparison['literal'];

        if ($operator === 'IN' || $operator === 'NOT IN') {
            $values = $this->coerceLiteralList($literal, $type, $field);
            $builder->where(static function (Builder $valuesQuery) use ($columns, $values, $operator): void {
                foreach ($columns as $column) {
                    $valuesQuery->whereIn($column, $values, 'or', $operator === 'NOT IN');
                }
            });

            return;
        }

        $value = $this->coerceValue($literal, $type, $field);
        if ($type === 'keyword' || $type === 'text') {
            $this->assertEqualityOperator($operator, $attribute ? $type . ' search attribute' : $field);
        }

        $builder->where(static function (Builder $valuesQuery) use ($columns, $operator, $value): void {
            foreach ($columns as $column) {
                $valuesQuery->orWhere($column, $operator, $value);
            }
        });
    }

    /**
     * @param Builder<*> $builder
     * @param array{field: string, operator: string, literal: mixed, bare?: bool} $comparison
     */
    private function applyKeywordList(Builder $builder, array $comparison): void
    {
        $field = $comparison['field'];
        $operator = $comparison['operator'];
        $literal = $comparison['literal'];
        if ($operator === 'IN' || $operator === 'NOT IN') {
            $values = $this->coerceLiteralList($literal, 'keyword_list', $field);
            if ($operator === 'NOT IN') {
                throw $this->invalidQuery('keyword_list search attributes do not support NOT IN comparisons.');
            }

            $builder->where(static function (Builder $members) use ($values): void {
                foreach ($values as $index => $value) {
                    $members->whereJsonContains('value_keyword_list', $value, $index === 0 ? 'and' : 'or');
                }
            });

            return;
        }

        $value = $this->coerceKeyword($literal, $field);
        if ($operator !== '=') {
            throw $this->invalidQuery('keyword_list search attributes only support membership equality comparisons.');
        }

        $builder->whereJsonContains('value_keyword_list', $value);
    }

    /**
     * @param Builder<WorkflowRunSummary> $builder
     * @param array{field: string, operator: string, literal: mixed, bare?: bool} $comparison
     */
    private function applyStatusComparison(Builder $builder, array $comparison): void
    {
        $value = strtolower($this->coerceKeyword($comparison['literal'], 'Status'));
        $column = in_array($value, ['running', 'completed', 'failed'], true)
            ? 'status_bucket'
            : 'status';

        $this->assertEqualityOperator($comparison['operator'], 'Status');
        $builder->where($builder->qualifyColumn($column), $comparison['operator'], $value);
    }

    private function normalizeSearchAttributeType(string $type): string
    {
        return match ($type) {
            'keyword', 'keyword_list', 'string', 'text', 'int', 'bool', 'datetime' => $type === 'string' ? 'text' : $type,
            'double', 'float' => 'double',
            default => throw ValidationException::withMessages([
                'query' => [sprintf('Search attribute type [%s] is not supported in visibility queries.', $type)],
            ]),
        };
    }

    private function coerceValue(mixed $literal, string $type, string $field): mixed
    {
        return match ($type) {
            'keyword', 'keyword_list', 'text' => $this->coerceKeyword($literal, $field),
            'int' => $this->coerceInt($literal, $field),
            'double' => $this->coerceDouble($literal, $field),
            'bool' => $this->coerceBool($literal, $field),
            'datetime' => $this->coerceDatetime($literal, $field),
            default => throw ValidationException::withMessages([
                'query' => [sprintf('Search attribute type [%s] is not supported in visibility queries.', $type)],
            ]),
        };
    }

    /**
     * @return list<mixed>
     */
    private function coerceLiteralList(mixed $literal, string $type, string $field): array
    {
        if (! is_array($literal) || ! array_is_list($literal) || $literal === []) {
            throw $this->invalidValue($field, 'a non-empty literal list');
        }

        return array_map(fn (mixed $value): mixed => $this->coerceValue($value, $type, $field), $literal);
    }

    private function coerceKeyword(mixed $literal, string $field): string
    {
        if (is_bool($literal)) {
            return $literal ? 'true' : 'false';
        }

        if (is_scalar($literal)) {
            return (string) $literal;
        }

        throw $this->invalidValue($field, 'a string literal');
    }

    private function coerceInt(mixed $literal, string $field): int
    {
        if (is_int($literal)) {
            return $literal;
        }

        throw $this->invalidValue($field, 'an integer literal');
    }

    private function coerceDouble(mixed $literal, string $field): float
    {
        if (is_int($literal) || is_float($literal)) {
            return (float) $literal;
        }

        throw $this->invalidValue($field, 'a numeric literal');
    }

    private function coerceBool(mixed $literal, string $field): bool
    {
        if (is_bool($literal)) {
            return $literal;
        }

        throw $this->invalidValue($field, 'a boolean literal');
    }

    private function coerceDatetime(mixed $literal, string $field): string
    {
        $iso = '/^\d{4}-\d{2}-\d{2}(?:[Tt ](?:[01]\d|2[0-3]):[0-5]\d(?:\:[0-5]\d(?:\.\d+)?)?(?:[Zz]|[+-](?:[01]\d|2[0-3])(?::?[0-5]\d)?)?)?$/D';
        $rfc = '/^(?:[A-Za-z]{3},\s*)?\d{1,2}\s+[A-Za-z]{3}\s+\d{2,4}\s+\d{2}:\d{2}(?::\d{2})?\s+(?:[+-]\d{4}|(?:[ECMP][SD]T|UT|GMT|[A-IK-Z]))$/iD';
        if (! is_string($literal) || (preg_match($iso, $literal) !== 1 && preg_match($rfc, $literal) !== 1)) {
            throw $this->invalidValue($field, 'a datetime literal');
        }

        $parts = date_parse($literal);
        if ($parts['warning_count'] !== 0 || $parts['error_count'] !== 0) {
            throw $this->invalidValue($field, 'a datetime literal');
        }

        return UtcScheduleTimestamp::databaseValue(Carbon::parse($literal, 'UTC'));
    }

    private function assertEqualityOperator(string $operator, string $field): void
    {
        if (! in_array($operator, ['=', '!='], true)) {
            throw ValidationException::withMessages([
                'query' => [sprintf('[%s] only supports equality comparisons.', $field)],
            ]);
        }
    }

    private function invalidValue(string $field, string $expected): ValidationException
    {
        return ValidationException::withMessages([
            'query' => [sprintf('[%s] must be compared with %s.', $field, $expected)],
        ]);
    }

    private function invalidQuery(string $message): ValidationException
    {
        return ValidationException::withMessages([
            'query' => [$message],
        ]);
    }

    private static function invalidLiteral(): object
    {
        static $invalid = null;

        return $invalid ??= new class() {
        };
    }
}
