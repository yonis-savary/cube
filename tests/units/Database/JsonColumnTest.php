<?php

namespace Cube\Tests\Units\Database;

use Cube\Data\Bunch;
use Cube\Data\Database\Database;
use Cube\Data\Database\DatabaseDriver;
use Cube\Data\Database\Migration\Plan;
use Cube\Data\Models\ModelField;
use Cube\Data\Models\ModelGenerator;
use Cube\Tests\Units\Database\Classes\Preference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class JsonColumnTest extends TestCase
{
    use TestMultipleDrivers;

    protected function createPreferences(Database $database): void
    {
        Plan::forDatabase($database)->create('preference', Preference::fields());
    }

    public static function getDocuments(): array
    {
        return [
            'object' => [['theme' => 'dark', 'size' => 12, 'ratio' => 1.0, 'enabled' => true]],
            'nested' => [['user' => ['name' => 'Élodie', 'roles' => ['admin', 'editor']], 'url' => 'https://cube.dev/a']],
            'list' => [[1, 2, 3]],
            'string' => ['dark'],
            'number' => [42],
            'boolean' => [false],
        ];
    }

    #[DataProvider('getDatabases')]
    public function testADocumentIsReadBackAsWritten(Database $database)
    {
        $this->createPreferences($database);

        foreach (self::getDocuments() as $name => [$document]) {
            $preference = new Preference(['settings' => $document, 'payload' => $document]);
            $preference->save($database);

            // MySQL and PostgreSQL JSONB reorder the keys of an object
            $read = Preference::find($preference->id, database: $database);
            $this->assertEquals($document, $read->settings, "JSON {$name}");
            $this->assertEquals($document, $read->payload, "JSONB {$name}");
        }
    }

    #[DataProvider('getDatabases')]
    public function testANullValueIsStoredAsSqlNull(Database $database)
    {
        $this->createPreferences($database);

        $preference = new Preference(['settings' => null, 'payload' => ['theme' => 'dark']]);
        $preference->save($database);

        $this->assertNull(Preference::find($preference->id, database: $database)->settings);
        $this->assertEquals(1, $database->query('SELECT COUNT(*) AS c FROM preference WHERE settings IS NULL')[0]['c']);
    }

    #[DataProvider('getDatabases')]
    public function testAnEmptyObjectIsReadBackAsAnEmptyArray(Database $database)
    {
        $this->createPreferences($database);

        $preference = new Preference(['settings' => (object) []]);
        $preference->save($database);

        $this->assertSame([], Preference::find($preference->id, database: $database)->settings);
    }

    #[DataProvider('getDatabases')]
    public function testAnEditedDocumentIsSaved(Database $database)
    {
        $this->createPreferences($database);

        $preference = new Preference(['settings' => ['theme' => 'dark']]);
        $preference->save($database);

        $read = Preference::find($preference->id, database: $database);
        $read->settings = [...$read->settings, 'size' => 12];
        $read->save($database);

        $this->assertEquals(['theme' => 'dark', 'size' => 12], Preference::find($preference->id, database: $database)->settings);
    }

    #[DataProvider('getDatabases')]
    public function testADefaultDocumentFillsAnInsertedRow(Database $database)
    {
        $this->createPreferences($database);

        $preference = new Preference(['settings' => ['theme' => 'dark']]);
        $preference->save($database);

        $this->assertSame([], Preference::find($preference->id, database: $database)->tags);
    }

    #[DataProvider('getDatabases')]
    public function testAGeneratedModelKeepsItsJsonTypes(Database $database)
    {
        $this->createPreferences($database);

        $adapter = ModelGenerator::getInstance()->getAdapter($database);
        $adapter->process();

        $table = Bunch::wrap($adapter->getTables())->first(fn ($table) => 'preference' === $table->table);
        $types = Bunch::wrap($table->fields)->zip(fn (ModelField $field) => [$field->name, $field->type]);

        $this->assertEquals(ModelField::JSON, $types['settings']);
        $this->assertEquals(
            DatabaseDriver::Postgres->value === $database->getDriver() ? ModelField::JSONB : ModelField::JSON,
            $types['payload']
        );
    }
}
