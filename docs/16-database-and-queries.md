<!-- menu --><table style='width:100%'><tr><td style='width: 33%'><div style="text-align: left"><a href="./15-api-documentation.md">Previous : Api documentation</a></div></td><td style='width: 33%; text-align: center'><div style="Center"><a href="./README.md"> Readme</a></div></td><td style='width: 33%'><div style="text-align: right"><a href="./17-migrations.md">Next : Migrations</a></div></td></tr></table>

# Database and queries

The `Database` component owns your SQL connection : a thin layer above `PDO` that interpolates
values safely and hands every `Query` to the `QueryBuilder` matching your driver.

You can talk to it in two ways, and mix them freely

```php
// Raw SQL, with placeholders
Database::getInstance()->query('SELECT * FROM product WHERE name = {}', ['screen']);

// Query objects, built step by step
Product::select()->where('name', 'screen')->fetch();
```

The second form is mostly used through [Models](./18-models.md) ; this page describes the
connection and the query builder underneath. Changing the schema is covered by
[Migrations](./17-migrations.md).

## Configuration

Declare a `DatabaseConfiguration` in your `cube.php`

```php
new DatabaseConfiguration(
    driver: DatabaseDriver::MySQL,
    database: env('DB_NAME', 'app'),
    host: env('DB_HOST', '127.0.0.1'),
    port: 3306,
    user: env('DB_USER'),
    password: env('DB_PASSWORD'),
)
```

| Driver | PDO name | DBMS |
|--------|----------|------|
| `DatabaseDriver::SQLite` | `sqlite` | SQLite — `database` is a path inside your `Storage`, an empty string gives an in-memory database |
| `DatabaseDriver::MySQL` | `mysql` | MySQL, MariaDB |
| `DatabaseDriver::Postgres` | `pgsql` | PostgreSQL |

`driver` also takes the PDO name as a string (`'mysql'`), lowercased and trimmed : that is the way in
for a DBMS you [support yourself](#supporting-another-dbms), which has no `DatabaseDriver` case. Prefer
the enum for the drivers Cube ships, your IDE completes it and a typo cannot reach production.

Without any `DatabaseConfiguration`, Cube uses SQLite on `Storage/db.sqlite`. A SQLite connection
runs `PRAGMA foreign_keys = ON` when it opens, so its foreign keys are enforced.

`pdoOptions` passes attributes to the `PDO` connection Cube opens. They replace the ones Cube sets on
the same key, including `Pdo\Mysql::ATTR_MULTI_STATEMENTS => false`, which keeps a SQL injection
from running a second statement : override it knowingly

```php
new DatabaseConfiguration(
    driver: DatabaseDriver::MySQL,
    // ...
    pdoOptions: [PDO::ATTR_TIMEOUT => 5],
)
```

The component connects on construction, so `Database::getInstance()` is always usable. You can also
build one from an existing `PDO` connection, which is what the test suite does

```php
$database = Database::fromPDO($pdo, 'my-database');
```

Every method that queries the database takes an optional `Database` as its last argument, and falls
back to the global instance — see [Components](./06-components.md) to swap that instance.

## Long-running processes

A server closes a connection left idle long enough (MySQL `wait_timeout`, a proxy, a failover), and
every query after that fails. `websocket:serve` and `cube:queue` check the global connection every
`keepAliveInterval` seconds, 300 by default, and reconnect when it was closed

```php
new DatabaseConfiguration(
    driver: DatabaseDriver::MySQL,
    // ...
    keepAliveInterval: 60, // 0 never checks
)
```

The check is a `SELECT 1`, made only when the process has already used the database : a worker
that never queries it opens no connection. A failed reconnection throws, which ends the process for
its supervisor to restart.

The same methods serve your own long-running process

```php
$database->ping();       // false once the server closed the connection
$database->reconnect();  // opens a new connection with the same settings
$database->keepAlive();  // ping(), then reconnect() with a logged warning when it failed
```

`reconnect()` throws a `RuntimeException` for a database built with `fromPDO()`, whose settings
Cube does not know, and for an in-memory SQLite, which would lose its content. A reconnection
starts a new session : an open transaction or a session variable (`SET ...`) is gone.

## Raw queries

`query()` returns the rows, `exec()` returns the number of affected rows

```php
$rows = $database->query('SELECT id, name FROM product WHERE price_dollar > {}', [20]);
$count = $database->exec('DELETE FROM product WHERE name = {}', ['mouse']);

// The third argument of query() is the PDO fetch mode, PDO::FETCH_ASSOC by default
$rows = $database->query('SELECT id, name FROM product', [], PDO::FETCH_NUM);
```

Values are **not** concatenated into the SQL : every `{}` placeholder is replaced, in order, by the
value prepared by your driver's builder. A placeholder without a matching value becomes `NULL`, and
without any value at all the query runs exactly as written, a `{}` included.

| Value | Becomes |
|---|---|
| a string or a number | an escaped, quoted literal |
| `null` | `NULL` |
| `true` / `false` | `'1'` / `'0'` |
| an array | a parenthesized list, each element quoted |
| an enum | its backing value |
| a `Cube\Data\Date` | `'Y-m-d'` |
| any other `DateTimeInterface` | `'Y-m-d H:i:s'`, converted to UTC (see [Timezone](./18-models.md#timezone)) |
| a `Model` | its primary key |

```php
$database->query('SELECT * FROM product WHERE id IN {}', [[1, 2, 3]]);
$database->query('SELECT * FROM product WHERE name LIKE {}', ['%scr%']);

// A placeholder already inside quotes is not quoted twice
$database->query("SELECT * FROM product WHERE name LIKE '%{}%'", ['scr']);

// Inside identifier quotes (` for MySQL and SQLite, " for Postgres and SQLite), the value is a name :
// the quote character is doubled, nothing else is touched
$database->query('SELECT COUNT(*) FROM `{}`', ['product']);
```

Escaping is delegated to the connection itself — `PDO::quote()` — so it follows the rules of the
server you are actually talking to, including its character set and settings like MySQL's
`NO_BACKSLASH_ESCAPES` or Postgres' `standard_conforming_strings`. A consequence worth knowing when
you compare generated SQL : the same value produces different text on different drivers.

```php
$database->build('SELECT {}', ["O'Brien"]);

// mysql  -> SELECT 'O\'Brien'
// pgsql  -> SELECT 'O''Brien'
// sqlite -> SELECT 'O''Brien'
```

Assert on what a query *returns*, not on the SQL it produced, or your tests only pass on one
driver.

Booleans are quoted like any other value : MySQL holds an unquoted `FALSE` equal to any string
starting with a letter, so `where('token', false)` would have matched every token. A MySQL connection
also refuses several statements in one call (`SELECT 1; SELECT 2` throws a `PDOException`).
Both only hold for a connection Cube opens itself : a `PDO` you give to `fromPDO()` keeps its own
options, so build it with `charset=utf8mb4` in its DSN and `Pdo\Mysql::ATTR_MULTI_STATEMENTS => false`.
A MySQL connection using a multi-byte charset that defeats escaping (`gbk`, `big5`, `sjis`...) is
refused with an `InvalidArgumentException`.

One case escaping does not cover : a placeholder outside quotes is always quoted, a number included.
`LIMIT {}` therefore produces `LIMIT '1'`, which MySQL rejects — write the bound directly, or pass it
through a validated integer of your own.

You can also read rows straight into a [`Bunch`](./07-collections.md)

```php
Bunch::fromQuery('SELECT id, name FROM product');

// The third argument selects the connection, the fourth extracts one column from each row
Bunch::fromQuery('SELECT id FROM product', [], null, 'id'); // Bunch of ids
```

## Inspecting the connection

```php
$database->getDriver();        // the PDO name : 'mysql', 'pgsql', 'sqlite' (compare with DatabaseDriver::MySQL->value)
$database->getDatabase();      // database name (null for an in-memory SQLite)
$database->getHost();
$database->getPort();
$database->getUser();
$database->getConnection();    // the underlying PDO
$database->isConnected();
$database->ping();             // whether the connection still answers
$database->lastInsertId();
$database->getLastStatement(); // the last PDOStatement run by query()
$database->hasTable('product');
$database->missingTable('product');
$database->hasField('product', 'name');
```

`build()` is the interpolation used by `query()` and `exec()`, exposed on its own when you only
want the resulting SQL

```php
$database->build('UPDATE product SET name = {}', ['Dale']); // UPDATE product SET name = 'Dale'
```

## Transactions

`transaction()` commits when your callback returns and gives back its value. When the callback
throws, it rolls back and rethrows the exception

```php
$order = $database->transaction(function () use ($customerId, $productId) {
    $order = Order::insertArray(['customer' => $customerId]);
    OrderLine::insertArray(['order' => $order->id, 'product' => $productId]);

    return $order;
});
```

To handle the failure yourself, `safeTransaction()` returns a `TransactionResult` instead of throwing

```php
$result = $database->safeTransaction(fn () => Product::insertArray(['name' => 'screen']));

if (!$result->isSuccessful) {
    Logger::getInstance()->error('Could not create the product : {error}', ['error' => $result->exception->getMessage()]);
    return Response::internalServerError();
}

return Response::created($result->value);
```

| `TransactionResult` | |
|---|---|
| `isSuccessful` | `true` when the transaction committed |
| `value` | what the callback returned, `null` on failure |
| `exception` | the `Throwable` that rolled it back, `null` on success |

A transaction started inside another one runs in a savepoint : when it fails, only its own changes are
rolled back, and the outer transaction carries on

```php
$database->transaction(function (Database $database) use ($order) {
    $order->save();

    // a failed notification does not cancel the order
    $database->safeTransaction(fn () => Notification::insertArray(['order' => $order->id]));
});
```

On MySQL, a schema change (`CREATE TABLE`, `ALTER TABLE`…) commits the current transaction implicitly
and drops its savepoints : keep it out of a nested transaction.

## Dry run

In dry-run mode, queries are built but never sent : `query()` returns an empty array and `exec()`
returns `0`. The previous mode comes back when your callback ends, even when it throws, and the
callback's return value is returned. This is how migrations are checked before being applied

```php
$database->dryRun(function () {
    Product::delete()->where('name', 'screen')->fetch(); // built, not executed
});
```

## Building queries

Every model method returning a query (`select()`, `insert()`, `update()`, `delete()`) gives you a
`Query`, and you can build one directly on a table

```php
$query = Query::select('product')
    ->selectField('name')
    ->selectExpression('COUNT(*)', 'total')
    ->where('price_dollar', 20, '>')
    ->order('name', 'ASC')
    ->limit(10, 20)
;

$query->build();  // the SQL string, for debugging
$query->fetch();  // execute
```

A query on a table selects nothing until you call `selectField()` or `selectExpression()` : only a
model's `select()` lists its fields for you. An aliased field or expression lands on each row under
its alias (`$row->total` above).

| Method | Does |
|---|---|
| `selectField($field, $table = null, $alias = null)` | selects a column |
| `selectExpression($expression, $alias = null)` | selects raw SQL, inserted as is |
| `order($fieldOrAlias, $type = 'DESC', $table = null)` | sorts, **descending by default** |
| `limit($limit = null, $offset = null)` | caps and skips — `limit(null, 20)` skips 20 rows without a cap |
| `limitless()` | removes the limit |
| `set($field, $value, $table = null)` / `setAssoc([...])` | the columns of an `UPDATE` |
| `insertField([...])` / `values([...], [...])` | the columns and the rows of an `INSERT` |
| `join($type, $table, $alias = null, $condition = null)` | a join, see [Joins](#joins) |
| `with(...$relations)` | loads model relations, see [Models](./18-models.md#relations) |

A `Query` is a tree of small objects (fields, conditions, joins, orders), and the SQL string only
exists when a builder renders it — that is why the same query works on MySQL, PostgreSQL and
SQLite.

### Conditions

```php
Product::select()
    ->where('name', 'screen')                  // name = 'screen'
    ->where('price_dollar', 20, '>')           // AND price_dollar > 20
    ->where('id', [1, 2, 3])                   // AND id IN (1,2,3)
    ->where('id', [4, 5], '<>')                // AND id NOT IN (4,5)
    ->where('deleted_at', null)                // AND deleted_at IS NULL
    ->or()                                     // the next condition is joined with OR
    ->where('name', 'mouse')
    ->whereRaw('LENGTH(name) < 10')            // raw SQL, inserted as is
    ->when($request->param('cheap'), fn (Query $query) => $query->where('price_dollar', 10, '<'))
;
```

Conditions are joined with `AND` by default. `or()` changes the operator between the condition
before it and the one after it. `when()` only applies its callback when the condition is truthy —
and its optional third argument when it is not — which keeps optional filters out of `if` blocks.

An array or a `Bunch` turns `=` into `IN` and `<>` into `NOT IN`. An empty list matches nothing with
`IN` and everything with `NOT IN`, instead of producing invalid SQL. `null` turns `=` into `IS` and
`<>` into `IS NOT`.

`whereGroup()` puts the conditions its callback adds between parentheses, so an `or()` stays inside
them. Groups can be nested

```php
// WHERE active = '1' AND (name = 'screen' OR name = 'mouse')
Product::select()
    ->where('active', true)
    ->whereGroup(fn (Query $query) => $query
        ->where('name', 'screen')
        ->or()
        ->where('name', 'mouse')
    );
```

When the conditions come as an associative array, `whereAssoc()` adds one `where()` per entry

```php
Product::select()->whereAssoc(['name' => 'screen', 'id' => [1, 2, 3]]); // name = 'screen' AND id IN (1,2,3)
```

It takes the same optional table as `where()`, and throws an `InvalidArgumentException` when given a
list — so does `setAssoc()`.

### Subqueries

A `Query` given as a value is rendered as a subquery, in a condition as in a `set()`. `whereIn()`
and `whereNotIn()` are shortcuts taking an array, a `Bunch` or a `Query`

```php
$managedByAlice = Query::select('product_manager')
    ->selectField('product', 'product_manager')
    ->where('manager', 'alice', table: 'product_manager');

Product::select()->whereIn('id', $managedByAlice)->fetch();
Product::select()->whereNotIn('id', $managedByAlice)->fetch();
Product::select()->where('id', $managedByAlice)->fetch(); // id = (SELECT ...), for a single-row subquery
```

An update or a delete can read the table it writes in a subquery, on every driver

```php
$expired = Query::select('history')->selectField('id', 'history')->where('created_at', $limit, '<', 'history');

History::delete()->whereIn('parent', $expired)->fetch();
```

MySQL refuses such a subquery (error 1093) : Cube wraps it in a derived table there,
`(SELECT * FROM (SELECT ...) AS cube_written_table)`, which MySQL runs first. A subquery written by
hand in `whereRaw()` is left as is.

### What is escaped, and what is not

Only **values** are escaped. Field names, table names and operators go into the SQL as written, so
the query refuses anything else than a plain name : letters, digits, `_` and `$` for a column (not
starting with a digit), plus `&` and `.` for a table or an alias. An operator must be one of `=`,
`<>`, `!=`, `<`, `<=`, `>`, `>=`, `LIKE`, `NOT LIKE`, `ILIKE`, `NOT ILIKE`, `IN`, `NOT IN`, `IS`,
`IS NOT`, an order `ASC` or `DESC`, a join type `LEFT`, `RIGHT`, `INNER`, `CROSS`, `FULL` or their
`OUTER` forms. Anything else throws an `InvalidArgumentException`

```php
Product::select()->order('id, (SELECT 1) --'); // InvalidArgumentException
```

A `LIKE` condition always declares `\` as its escape character, on every driver. Escape a value you
search as written with `Query::escapeLike()`, so its `%` and `_` stop being wildcards

```php
Product::select()->where('name', '%'.Query::escapeLike($request->param('search')).'%', 'LIKE');
```

`whereRaw()` and `selectExpression()` are inserted as is, with no check at all. A valid name taken
from request input is still a column the client chose : check it against a fixed list first

```php
// ?sort=price_dollar — the column comes from the client, so it must be one the model declares
$column = $request->param('sort');
if (!array_key_exists($column, Product::fields()))
    return Response::badRequest('Unknown column');

Product::select()->order($column, 'ASC')->fetch();
```

### Joins

```php
Query::select('product')
    ->selectField('name', 'product')
    ->selectField('manager', 'product_manager')
    ->join('LEFT', 'product_manager', null, new FieldComparaison('product', 'id', '=', 'product_manager', 'product'))
;
```

`FieldComparaison` compares two columns : source table, source column, operator, target table,
target column.

Once a query has joins, `where()`, `order()` and `set()` need to know which table a column belongs
to : either pass the table as the last argument, or make sure the column was declared with
`selectField()` — otherwise the query throws `Could not determine a table for field [...]`.

### Executing

| Method | Returns |
|--------|---------|
| `fetch()` | on a select, an array of models (or `DummyModel` instances for a table query) ; on an insert, update or delete, the number of rows written |
| `fetchBunch()` / `toBunch()` | the models of a select, wrapped in a `Bunch` |
| `first()` | the first model of a select, or `null` |
| `count()` | the number of rows, by wrapping the query in a `SELECT COUNT(*)` |
| `exists()` | whether at least one row matches, leaving the query untouched |
| `chunk($size, $callback)` | calls `$callback(array $rows, Bunch $rows)` once per page of `$size` rows |
| `build()` | the SQL string, without executing it |

`fetch()` is what runs the query, whatever its type. An `UPDATE`, `INSERT` or `DELETE` answers the
number of rows it wrote, typed `int` by your IDE

```php
Product::update()->where('name', 'screen')->set('name', 'monitor')->fetch();
Product::update()->where('id', 4)->setAssoc(['name' => 'monitor', 'price_dollar' => 150])->fetch();
Product::delete()->where('name', 'mouse')->limit(1)->fetch();
Product::insert()->insertField(['name'])->values(['screen'], ['mouse'])->fetch(); // 2

// claim a download only once, even under concurrent requests
$claimed = 1 === Download::update()
    ->set('used_at', new DateTime())
    ->where('id', $id)
    ->where('used_at', null)
    ->fetch();
```

`fetchBunch()`, `toBunch()`, `first()` and `chunk()` read rows : on another query type they throw a
`LogicException`. To get the inserted model, use `Model::insertArray()` or `save()`.

MySQL counts the rows an `UPDATE` **changed** : a row already holding the new value counts `0`.
PostgreSQL and SQLite count the rows it **matched**. Make MySQL count matched rows through the
`pdoOptions` of your [configuration](#configuration)

```php
new DatabaseConfiguration(
    driver: DatabaseDriver::MySQL,
    // ...
    pdoOptions: [Pdo\Mysql::ATTR_FOUND_ROWS => true],
)
```

`chunk()` walks a large table without loading it at once. It counts the rows first, then fetches
one page at a time, ignoring any limit you set before

```php
Product::select()->order('id', 'ASC')->chunk(500, function (array $products) {
    foreach ($products as $product)
        $this->reindex($product);
});
```

Every executing method takes an optional `Database`, so you can run the same query against another
connection — the global instance is used when you leave it out

```php
$products = Product::select()->fetch($otherDatabase);
$total = Product::select()->count($otherDatabase);
```

## Supporting another DBMS

A driver is one class extending `QueryBuilder`, which already renders standard SQL : the driver
declares what it supports and how it quotes identifiers. It answers for a PDO driver name, so it
needs no `DatabaseDriver` case : configure it with that name as a string (`driver: 'oci'`)

```php
class Oracle extends QueryBuilder
{
    public static function supports(string $pdoDriver): bool
    {
        return 'oci' === $pdoDriver;
    }

    public function getIdentifierDelimiters(): array
    {
        return ['"'];
    }

    // What LIMIT takes when only an offset is given
    public function getUnboundedLimit(): string
    {
        return 'ALL';
    }
}
```

Override what your DBMS does differently : `getRowIdentifier()` names the physical row identifier
(`ctid`, `rowid`) when it has no `DELETE ... LIMIT`, and any `get*()` / `build*()` method can be
redefined, as `MySQL` does for its qualified `UPDATE ... SET`.

Nothing else to register : the `Database` component asks every builder Cube discovers which PDO
driver it supports, and builds the first match — see
[Applications and discovery](./04-applications-and-discovery.md). The rest of the stack works the
same way, each part with a static `supports()` :

| To support | Extend | Then declare |
|---|---|---|
| queries | `Cube\Data\Database\Builders\QueryBuilder` | `getIdentifierDelimiters()`, `getUnboundedLimit()` |
| migration plans | `Cube\Data\Database\Migration\SQLPlan` | `getAutoIncrementClause()`, `alterColumn()` |
| model generation | `Cube\Data\Models\ModelGenerator\Adapters\DatabaseAdapter` | `listTables()`, `listForeignKeys()`, `listColumns()`, `getModelField()` |

A new DBMS is these three classes and no edit anywhere else. The migration history table goes
through `Query` and `SQLPlan`, so it needs nothing more. You can also give a `QueryBuilder`
instance to the `Database` constructor, which then skips the lookup.

<!-- menu --><table style='width:100%'><tr><td style='width: 33%'><div style="text-align: left"><a href="./15-api-documentation.md">Previous : Api documentation</a></div></td><td style='width: 33%; text-align: center'><div style="Center"><a href="./README.md"> Readme</a></div></td><td style='width: 33%'><div style="text-align: right"><a href="./17-migrations.md">Next : Migrations</a></div></td></tr></table>
