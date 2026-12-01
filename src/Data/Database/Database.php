<?php

namespace Cube\Data\Database;

use Cube\Core\Component;
use Cube\Data\Database\Builders\QueryBuilder;
use Cube\Env\Logger\Logger;
use Cube\Env\Storage;
use Cube\Utils\Implementations;
use Pdo\Mysql;

class Database
{
    use Component;

    protected string $driver;
    protected \PDO $connection;
    protected \PDOStatement $lastStatement;

    protected bool $dryRunMode = false;
    protected bool $builtFromConnection = false;
    protected int $transactionDepth = 0;

    public function __construct(
        DatabaseDriver|string $driver = DatabaseDriver::SQLite,
        protected ?string $database = null,
        protected ?string $host = null,
        protected ?int $port = null,
        protected ?string $user = null,
        #[\SensitiveParameter]
        protected ?string $password = null,
        protected ?QueryBuilder $queryBuilder = null,
        ?\PDO $connection = null,
        /** @var array<int,mixed> */
        protected array $pdoOptions = [],
    ) {
        $this->driver = $driver instanceof DatabaseDriver
            ? $driver->value
            : $driver |> trim(...) |> strtolower(...);

        if ($connection) {
            $this->driver = $connection->getAttribute(\PDO::ATTR_DRIVER_NAME);
            $this->connection = $connection;
            $this->builtFromConnection = true;

            if (DatabaseDriver::MySQL->value === $this->driver)
                self::assertQuotableCharset($connection);
        } else {
            if (DatabaseDriver::SQLite->value === $this->driver)
                $this->database = $database ? Storage::getInstance()->path($database) : null;

            $this->connect();
        }

        if (!$this->queryBuilder) {
            $driver = $this->getDriver();

            $this->queryBuilder = Implementations::findOrFail(
                QueryBuilder::class,
                fn ($builder) => $builder::supports($driver),
                for: $driver
            );
        }
    }

    protected function connect(): void
    {
        if (DatabaseDriver::SQLite->value === $this->driver) {
            $this->connection = new \PDO($this->database ? 'sqlite:'.$this->database : 'sqlite::memory:', options: $this->pdoOptions);
            $this->exec('PRAGMA foreign_keys = ON');

            return;
        }

        $dsn = "{$this->driver}:dbname={$this->database};host={$this->host};port={$this->port}";
        $options = [];

        if (DatabaseDriver::MySQL->value === $this->driver) { // Values are escaped with PDO::quote(), whose safety depends on the connection charset
            $dsn .= ';charset=utf8mb4';
            $options[Mysql::ATTR_MULTI_STATEMENTS] = false;
        }

        $this->connection = new \PDO($dsn, $this->user, $this->password, array_replace($options, $this->pdoOptions));
    }

    public function ping(): bool
    {
        try {
            // A dropped MySQL connection also raises a warning ("server has gone away") next to the exception
            @$this->connection->query('SELECT 1');

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    public function reconnect(): void
    {
        if ($this->builtFromConnection)
            throw new \RuntimeException('This database was built from an existing PDO connection : Cube does not know how to open it again');
        if (DatabaseDriver::SQLite->value === $this->driver && !$this->database)
            throw new \RuntimeException('Reconnecting to an in-memory SQLite database would lose its content');

        $this->connect();
    }

    /**
     * For a long-running process : the server closes a connection left idle (MySQL `wait_timeout`, a
     * proxy, a failover), and every query after that fails.
     */
    public function keepAlive(?Logger $logger = null): void
    {
        if ($this->ping())
            return;
        $logger ??= Logger::getInstance();

        $logger->warning('Lost the {driver} connection to {database}, reconnecting', ['driver' => $this->driver, 'database' => $this->database]);
        $this->reconnect();
    }

    public static function getDefaultInstance(): static
    {
        $config = DatabaseConfiguration::resolve();

        return new self(
            $config->driver,
            $config->database,
            $config->host,
            $config->port,
            $config->user,
            $config->password,
            pdoOptions: $config->pdoOptions,
        );
    }

    protected static function assertQuotableCharset(\PDO $connection): void
    {
        $charset = strtolower((string) $connection->query('SELECT @@character_set_client')->fetchColumn());

        if (in_array($charset, ['big5', 'cp932', 'eucjpms', 'gb18030', 'gb2312', 'gbk', 'sjis', 'ujis'], true))
            throw new \InvalidArgumentException("The given MySQL connection uses the [{$charset}] charset, values could not be escaped safely : build it with `charset=utf8mb4` in its DSN");
    }

    public static function fromPDO(\PDO $connection, ?string $database = null): self
    {
        return new self(database: $database, connection: $connection);
    }

    public function getConnection(): \PDO
    {
        return $this->connection;
    }

    public function getLastStatement(): \PDOStatement
    {
        return $this->lastStatement;
    }

    public function isConnected(): bool
    {
        return isset($this->connection);
    }

    public function getQueryBuilder(): QueryBuilder
    {
        return $this->queryBuilder;
    }

    /**
     * @return string Get used PDO driver (trimmed & lowercase)
     */
    public function getDriver(): string
    {
        return $this->driver;
    }

    /**
     * @return ?string Return used database name (can be `null` for a in-memory database)
     */
    public function getDatabase(): ?string
    {
        return $this->database;
    }

    public function getHost(): ?string
    {
        return $this->host;
    }

    public function getPort(): ?int
    {
        return $this->port;
    }

    public function getUser(): ?string
    {
        return $this->user;
    }

    /**
     * @return int The last inserted Id by the connection (if any, `false` otherwise)
     */
    public function lastInsertId(): false|int
    {
        return $this->connection->lastInsertId();
    }

    /**
     * Build a query by replacing placeholders (`{}`) with `$context` values.
     *
     * @param string $sql     Query to complete
     * @param array  $context Placeholders-replacing values
     *
     * @example NULL `build('UPDATE ... SET name = {}', ['Dale']) // UPDATE ... SET name = 'Dale'`
     */
    public function build(string $sql, array $context = []): string
    {
        $queryClone = $sql;

        $matchesQuoted = [];

        // This regex capture quoted content
        preg_match_all('/([\'"`])(?:.*?(?:\1\1|\\\1)?)+?\1/', $sql, $matchesQuoted, PREG_OFFSET_CAPTURE);

        list($fullMatches, $delimiterMatches) = $matchesQuoted;

        $delimiterByPosition = [];
        foreach ($fullMatches as $index => list($quotedText, $quotedOffset)) {
            $delimiter = $delimiterMatches[$index][0];
            $offset = 0;
            while (($pos = strpos($quotedText, '{}', $offset)) !== false) {
                $delimiterByPosition[$quotedOffset + $pos] = $delimiter;
                $offset = $pos + 1;
            }
        }

        $count = 0;

        return preg_replace_callback(
            '/\{\}/',
            function ($match) use (&$count, $delimiterByPosition, $context) {
                $value = $context[$count] ?? null;
                $placeholderOffset = $match[0][1];

                $val = array_key_exists($placeholderOffset, $delimiterByPosition)
                    ? $this->queryBuilder->prepareQuotedString($value, $delimiterByPosition[$placeholderOffset], $this)
                    : $this->queryBuilder->prepareString($value, true, $this);
                ++$count;

                return $val;
            },
            $queryClone,
            flags: PREG_OFFSET_CAPTURE
        );
    }

    /**
     * Perform a query with the database.
     *
     * @param string $query     SQL Query to execute
     * @param array  $context   Data for the query (values replaces placeholders `{}`)
     * @param int    $fetchMode PDO Fetch mode constant
     */
    public function query(string $query, array $context = [], int $fetchMode = \PDO::FETCH_ASSOC): array
    {
        $queryWithContext = $this->withContext($query, $context);

        if ($this->dryRunMode)
            return [];
        $statement = $this->connection->query($queryWithContext);
        $this->lastStatement = $statement;

        $results = $statement->fetchAll($fetchMode);
        $statement->closeCursor();

        return $results;
    }

    /**
     * Perform a query in the database and return the number of affected rows
     * Cannot be used with queries that return a result like SELECT.
     *
     * @param string $query   SQL Query to execute
     * @param array  $context Data for the query (values replaces placeholders `{}`)
     */
    public function exec(string $query, array $context = []): int
    {
        $queryWithContext = $this->withContext($query, $context);
        if ($this->dryRunMode)
            return 0;
        return $this->connection->exec($queryWithContext);
    }

    /**
     * Without a context, `$query` is taken as finished SQL : `Query` hands over statements whose
     * values are already quoted, and interpolating them again would turn a `{}` inside a value into `NULL`.
     */
    protected function withContext(string $query, array $context): string
    {
        if (!count($context))
            return $query;
        return $this->build($query, $context);
    }

    /**
     * @return bool `true` if the given table exists in the database, `false` otherwise
     */
    public function hasTable(string $table): bool
    {
        return $this->queryBuilder->hasTable($table, $this);
    }

    public function missingTable(string $table): bool
    {
        return !$this->hasTable($table);
    }

    /**
     * @return bool `true` if both the given table AND field exists in the database, `false` otherwise
     */
    public function hasField(string $table, string $field): bool
    {
        return $this->queryBuilder->hasField($table, $field, $this);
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
        $savepoint = $this->transactionDepth || $this->connection->inTransaction()
            ? "cube_savepoint_{$this->transactionDepth}"
            : null;

        $this->exec($savepoint ? "SAVEPOINT {$savepoint}" : 'BEGIN');
        ++$this->transactionDepth;

        try {
            $value = $callback($this);
        } catch (\Throwable $thrown) {
            $this->rollBack($savepoint, $thrown);
            throw $thrown;
        } finally {
            --$this->transactionDepth;
        }

        $this->exec($savepoint ? "RELEASE SAVEPOINT {$savepoint}" : 'COMMIT');

        return $value;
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

    protected function rollBack(?string $savepoint, \Throwable $cause): void
    {
        try {
            $this->exec($savepoint ? "ROLLBACK TO SAVEPOINT {$savepoint}" : 'ROLLBACK');
        } catch (\Throwable $rollbackError) {
            // The callback's exception is the cause the caller needs, a failed rollback must not replace it
            Logger::getInstance()->error('Could not roll back after {cause} : {error}', [
                'cause' => $cause->getMessage(),
                'error' => $rollbackError->getMessage(),
            ]);
        }
    }

    public function dryRun(callable $callback, bool $enableDryRun = true): mixed
    {
        $original = $this->dryRunMode;
        $this->dryRunMode = $enableDryRun;

        try {
            return ($callback)();
        } finally {
            $this->dryRunMode = $original;
        }
    }
}
