<?php

namespace Cube\Tests\Units\Database;

use Cube\Data\Bunch;
use Cube\Data\Database\Database;
use Cube\Data\Database\Migration\Plan;
use Cube\Data\Models\ModelField;
use Cube\Data\Models\ModelGenerator;
use Cube\Data\Models\ModelGenerator\Table;
use Cube\Tests\Units\Env\Classes\HasTemporaryStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class ModelGenerationTest extends TestCase
{
    use HasTemporaryStorage;
    use TestMultipleDrivers;

    /**
     * @param Table[] $tables
     */
    public function assertTableGotParsed(array $tables, string $tableName)
    {
        $matching = Bunch::wrap($tables)->first(fn ($table) => $table->table === $tableName);
        $this->assertInstanceOf(Table::class, $matching);
    }

    /**
     * @param Table[]         $tables
     * @param \Closure(Table) $callback
     */
    public function assertForTable(array $tables, string $tableName, callable $callback)
    {
        $matching = Bunch::wrap($tables)->first(fn ($table) => $table->table === $tableName);
        $this->assertInstanceOf(Table::class, $matching);
        if ($matching)
            $callback($matching);
    }

    /**
     * @param \Closure(ModelField) $callback
     */
    public function assertForField(Table $table, string $fieldName, callable $callback)
    {
        $matching = Bunch::wrap($table->fields)->first(fn ($field) => $field->name === $fieldName);
        $this->assertInstanceOf(ModelField::class, $matching);
        if ($matching)
            $callback($matching);
    }

    /**
     * @param Table[]              $tables
     * @param \Closure(ModelField) $callback
     */
    public function assertForTableField(array $tables, string $tableName, string $fieldName, callable $callback)
    {
        $this->assertForTable($tables, $tableName, function ($table) use ($fieldName, $callback) {
            $this->assertForField($table, $fieldName, $callback);
        });
    }

    #[DataProvider('getDatabases')]
    public function testALiteralDefaultIsReadBack(Database $database)
    {
        Plan::forDatabase($database)->create('flag', [
            ModelField::id(),
            ModelField::boolean('emits')->notNull()->default(false),
            ModelField::boolean('listens')->notNull()->default(true),
            ModelField::string('label', 20)->notNull()->default("it's"),
            ModelField::integer('rank')->default(-5),
        ]);

        $adapter = ModelGenerator::getInstance()->getAdapter($database);
        $adapter->process();
        $fields = Bunch::wrap($adapter->getTables())->first(fn (Table $table) => 'flag' === $table->table)->fields;
        $defaults = Bunch::wrap($fields)->zip(fn (ModelField $field) => [$field->name, $field->default]);

        $this->assertSame(false, $defaults['emits']);
        $this->assertSame(true, $defaults['listens']);
        $this->assertSame("it's", $defaults['label']);
        $this->assertSame(-5, $defaults['rank']);
    }

    public function testRegeneratingAModelKeepsTheImportOrderOfItsFile()
    {
        $database = new Database();
        $database->exec('CREATE TABLE agency (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $this->setUpTemporaryStorage('model-generation-');
        $destination = $this->storage;
        $adapter = ModelGenerator::getInstance()->getAdapter($database);
        $adapter->process();
        $generate = fn () => $adapter->getTables()[0]->generateInto($destination, 'App\Scratch', $adapter->getRelations());

        try {
            $generate();
            $sorted = preg_replace_callback('~(^use .+;\n)+~m', function (array $block) {
                $lines = [...explode("\n", trim($block[0])), 'use App\Scratch\Address;'];
                sort($lines);

                return join("\n", $lines)."\n";
            }, $destination->read('Agency.php'), 1);
            $destination->write('Agency.php', $sorted);

            $generate();

            $this->assertSame($sorted, $destination->read('Agency.php'));
        } finally {
            $this->tearDownTemporaryStorage();
        }
    }

    #[DataProvider('getDatabases')]
    public function testCorrectTableParsing(Database $database)
    {
        $modelGenerator = ModelGenerator::getInstance()->getAdapter($database);
        $modelGenerator->process();

        $tables = $modelGenerator->getTables();
        $this->assertTableGotParsed($tables, 'user');
        $this->assertTableGotParsed($tables, 'module');
        $this->assertTableGotParsed($tables, 'product_manager');
        $this->assertTableGotParsed($tables, 'addition');

        $this->assertForTableField($tables, 'user', 'id', function ($idColumn) {
            $this->assertEquals(ModelField::INTEGER, $idColumn->type);
            $this->assertTrue($idColumn->autoIncrement);
        });

        $this->assertForTableField($tables, 'user', 'type', function ($typeColumn) {
            $this->assertEquals(ModelField::INTEGER, $typeColumn->type);
            $this->assertEquals('UserType', $typeColumn->referenceModel);
            $this->assertEquals('id', $typeColumn->referenceField);
        });

        $this->assertForTableField($tables, 'product_manager', 'manager', function ($managerColumn) {
            $this->assertEquals(ModelField::STRING, $managerColumn->type);
            $this->assertFalse($managerColumn->nullable);
        });

        $this->assertForTableField($tables, 'addition', 'result', function ($resultColumn) {
            $this->assertEquals(ModelField::FLOAT, $resultColumn->type);
            $this->assertTrue($resultColumn->isGenerated());
        });

        // MySQL flags `DEFAULT CURRENT_TIMESTAMP` as DEFAULT_GENERATED : it was read as a generated column, never written
        $this->assertForTableField($tables, 'product', 'created_at', function ($createdAtColumn) {
            $this->assertFalse($createdAtColumn->isGenerated());
            $this->assertTrue($createdAtColumn->hasDefault);
            $this->assertTrue($createdAtColumn->defaultIsExpression);
            $this->assertEquals('CURRENT_TIMESTAMP', strtoupper($createdAtColumn->default));
        });

        $this->assertForTableField($tables, 'product', 'name', function ($nameColumn) {
            $this->assertFalse($nameColumn->defaultIsExpression);
        });
    }

    /** Table and column names were written into the generated PHP as is : a column named `x'.system('id').'` ran on the next generation. */
    public function testOnlyPlainNamesAreGenerated()
    {
        foreach ([
            fn () => new Table("product'.system('id').'"),
            fn () => new Table('../../Public/shell'),
            fn () => new Table('product', [new ModelField("name'.system('id').'")]),
            fn () => new Table('product', [], "id' OR '1"),
        ] as $buildTable) {
            try {
                $buildTable();
                $this->fail('A table holding a name that is not a plain identifier should be refused');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertEquals('product_manager', (new Table('product_manager', [new ModelField('product')], 'id'))->table);
    }

    /** The table a foreign key points to was written into the generated PHP as is, and SQLite accepts a reference to any name. */
    public function testAReferencedTableMustBeAPlainName()
    {
        $database = new Database();
        $database->exec('CREATE TABLE victim (id INTEGER PRIMARY KEY AUTOINCREMENT, owner INTEGER REFERENCES "system(\'id\')?:A"(id))');

        $this->expectException(\InvalidArgumentException::class);

        ModelGenerator::getInstance()->getAdapter($database)->process();
    }
}
