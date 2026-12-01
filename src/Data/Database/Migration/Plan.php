<?php

namespace Cube\Data\Database\Migration;

use Cube\Data\Bunch;
use Cube\Data\Database\Database;
use Cube\Data\Database\TransactionResult;
use Cube\Data\Models\Model;
use Cube\Data\Models\ModelField;
use Cube\Utils\Implementations;

abstract class Plan
{
    /**
     * @var array<string,ModelField[]>
     */
    protected array $tableDiff = [];

    public function __construct(
        protected Database $database
    ) {}

    abstract public static function supports(string $driver): bool;

    public static function forDatabase(Database $database): static
    {
        $driver = $database->getDriver();

        return Implementations::findOrFail(
            static::class,
            fn ($plan) => $plan::supports($driver),
            [$database],
            $driver
        );
    }

    /**
     * @template TReturn
     *
     * @param callable(Database):TReturn $callback
     *
     * @return TReturn
     */
    public function transaction(callable $callback): mixed
    {
        return $this->database->transaction($callback);
    }

    /**
     * @template TReturn
     *
     * @param callable(Database):TReturn $callback
     *
     * @return TransactionResult<TReturn>
     */
    public function safeTransaction(callable $callback): TransactionResult
    {
        return TransactionResult::fromCallback(fn () => $this->transaction($callback));
    }

    /**
     * Create a new table.
     *
     * @param ModelField[] $fields
     */
    abstract public function create(string $table, array $fields = [], ?string $additionnalSQL = null);

    /**
     * Edit existing table.
     */
    abstract public function dropTable(string $table);

    abstract public function dropConstraint(string $table, string $constraintName);

    abstract public function dropColumn(string $table, string $column);

    abstract public function alterColumn(string $table, string $column, ModelField $newProperties);

    abstract public function addColumn(string $table, ModelField $modelField);

    abstract public function addForeignKey(string $table, string $field, string $foreignTable, string $foreignKey, ?string $deleteBehavior = null);

    /**
     * @param string|string[] $fields
     */
    abstract public function addUniqueIndex(string $table, array|string $fields);

    abstract public function renameField(string $table, string $oldFieldName, string $newFieldName);

    abstract public function renameTable(string $oldTableName, string $newTableName);

    public function tableDiffAddTable(string $table)
    {
        $this->tableDiff[$table] = [];
    }

    public function tableDiffDropTable(string $table)
    {
        if (isset($this->tableDiff[$table]))
            unset($this->tableDiff[$table]);
    }

    public function editTableField(string $table, string $field, ModelField $attributes)
    {
        $this->tableDiff[$table] ??= [];

        $table = &$this->tableDiff[$table];

        for ($i = 0; $i < count($table); ++$i) {
            $tableField = $table[$i];
            if ($tableField->name === $field) {
                $table[$i] = $attributes;
                return;
            }
        }

        $table[] = $attributes;
    }

    public function tableDiffHasTable(string $table): bool
    {
        return array_key_exists($table, $this->tableDiff);
    }

    public function tableDiffHasField(string $table, string $targetField): bool
    {
        if (!$this->tableDiffHasTable($table))
            return false;
        foreach ($this->tableDiff[$table] as $field) {
            if ($field->name === $targetField)
                return true;
        }
        return false;
    }

    public function addTableDiffField(string $table, ModelField $attributes)
    {
        $this->tableDiff[$table] ??= [];
        $this->tableDiff[$table][] = $attributes;
    }

    public function renameTableDiffTable(string $table, string $newName)
    {
        if ($this->tableDiffHasTable($table)) {
            $this->tableDiff[$newName] = $this->tableDiff[$table];
            unset($this->tableDiff[$table]);
        }
    }

    public function renameTableDiffField(string $table, string $oldFieldName, string $newFieldName)
    {
        if ($this->tableDiffHasTable($table)) {
            foreach ($this->tableDiff[$table] as &$field) {
                if ($field->name === $oldFieldName) {
                    $field->name = $newFieldName;
                    return;
                }
            }
        }
    }

    public function getTableFields(string $table)
    {
        $model = Bunch::fromExtends(Model::class)->first(fn ($model) => $model->table() === $table);

        $modelFields = $model ? $model->fields() : [];
        $diffFields = Bunch::wrap($this->tableDiff[$table] ?? [])
            ->zip(fn ($field) => [$field->name, $field])
        ;

        return array_merge($modelFields, $diffFields) |> array_values(...);
    }
}
