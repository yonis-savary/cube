<?php

namespace Cube\Data\Database\Migration\Plans;

use Cube\Data\Database\DatabaseDriver;
use Cube\Data\Database\Migration\SQLPlan;
use Cube\Data\Models\ModelField;

class MySQL extends SQLPlan
{
    public static function supports(string $driver): bool
    {
        return DatabaseDriver::MySQL->value === $driver;
    }

    protected function getAutoIncrementClause(): string
    {
        return ' AUTO_INCREMENT';
    }

    protected function getDefaultExpression(ModelField $field): string
    {
        $expression = parent::getDefaultExpression($field);

        // MySQL refuses a literal default on a JSON column, it only takes an expression
        return $field->holdsJson() && !$field->defaultIsExpression
            ? "({$expression})"
            : $expression;
    }

    public function alterColumn(string $table, string $field, ModelField $newProperties)
    {
        $this->assertFieldExists($table, $field);

        if ($field !== $newProperties->name) {
            $this->renameField($table, $field, $newProperties->name);
        }

        $this->database->exec(
            "ALTER TABLE {$this->quote($table)} MODIFY {$this->quote($newProperties->name)} {$this->getModelFieldSQLQuery($newProperties)}"
        );
    }
}
