<?php

namespace Cube\Data\Database\Builders;

use Cube\Data\Bunch;
use Cube\Data\Database\DatabaseDriver;
use Cube\Data\Database\Query;
use Cube\Data\Database\Query\FieldCondition;
use Cube\Data\Database\Query\Join;
use Cube\Data\Database\Query\QueryBase;
use Cube\Data\Database\Query\UpdateField;
use Cube\Data\Models\Model;

class MySQL extends QueryBuilder
{
    public static function supports(string $pdoDriver): bool
    {
        return DatabaseDriver::MySQL->value === $pdoDriver;
    }

    public function getIdentifierDelimiters(): array
    {
        return ['`'];
    }

    public function getUnboundedLimit(): string
    {
        return '18446744073709551615';
    }

    public function getSQLValue(mixed $value): string
    {
        $readsTheWrittenTable = $value instanceof Query
            && in_array($this->query->base->type, [QueryBase::UPDATE, QueryBase::DELETE], true)
            && $this->readsTable($value, $this->query->base->table);

        if (!$readsTheWrittenTable)
            return parent::getSQLValue($value);
        // MySQL refuses a subquery reading the table it writes (error 1093), unless a derived table materializes it first
        return '(SELECT * FROM '.parent::getSQLValue($value).' AS '.$this->quote('cube_written_table').')';
    }

    /**
     * @param Query<Model,list<Model>> $query
     */
    protected function readsTable(Query $query, string $table): bool
    {
        $readsItDirectly = Bunch::wrap($query->joins)
            ->map(fn (Join $join) => $join->tableToJoin)
            ->push($query->base->table)
            ->has($table)
        ;

        return $readsItDirectly || $this->conditionsRead($query->conditions, $table);
    }

    /**
     * @param array<mixed> $conditions
     */
    protected function conditionsRead(array $conditions, string $table): bool
    {
        return Bunch::wrap($conditions)->any(fn ($condition) => match (true) {
            is_array($condition) => $this->conditionsRead($condition, $table),
            $condition instanceof FieldCondition && $condition->expression instanceof Query => $this->readsTable($condition->expression, $table),
            default => false,
        });
    }

    public function getUpdates(): string
    {
        return Bunch::wrap($this->query->updateFields)
            ->map(fn (UpdateField $field) => sprintf('%s.%s = %s', $this->getTable($field->table), $field->field, $this->getSQLValue($field->newValue)))
            ->join(', ')
        ;
    }
}
