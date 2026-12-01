# Changelog

## 0.2.0

The release that makes Cube production-ready : a security audit (`S01`–`S46` in `ROADMAP.md`), the bugs
found while rewriting the documentation (`R01`–`R36`), and an API settled before it is promised.
0.x versions may still break compatibility in a minor release : every break is listed below with the
change it asks from your application.

### Breaking changes

**Collections**
- `Bunch::of()` is renamed `Bunch::wrap()`, same behaviour : replace every call.
- `Bunch::range(int $length)` now gives `0` to `$length - 1`. The former `range($end, $start, $step)`
  becomes `Bunch::rangeFrom($start, $end, $step)`, bounds included.
- `partitionFilter()` always returns its `0` and `1` groups, empty when nothing fell in them.

**HTTP**
- `Response::ok()`, `created()`, `notFound()`… encode any value that is not a string as JSON
  (`Response::fromContent()`), where a model or an array used to throw a `TypeError`.
- `Response::found()`, `seeOther()` and `movedPermanently()` take the target URL and set `Location`,
  like `temporaryRedirect()` and `permanentRedirect()`. Their argument used to be the body.
- `ResponseAssert::assertPatientContent()` is now `assertPartialContent()`, and
  `assertVariantAlsoNegociates()` is now `assertVariantAlsoNegotiates()`.
- `Param::from()` returns a `Rule`.
- Empty file inputs (`UPLOAD_ERR_NO_FILE`) are dropped at the edge : `$request->upload('x')` answers
  `null` for a file input left empty.

**Cache and deployment**
- `CacheDriverInterface::clear()` takes a `string $keyPrefix = ''` parameter : add it to your own
  cache drivers.
- `CacheDriverInterface` gains `increment(string $key, int $by = 1, int $timeToLive = self::MONTH): int`,
  which must be atomic between processes : implement it in your own cache drivers. `Cache::clear()` on a `child()` now only empties that child's keys.
- `PostDeployment` empties the class index cache, the remembered routes and the configuration cache,
  instead of the whole `Cache` : run `php do cache:clear` to empty everything. Run
  `configuration:cache` **after** dispatching it.
- `fakerphp/faker` moved from `require` to `suggest` : add it to your development dependencies
  (`composer require --dev fakerphp/faker`) to use model factories or OpenAPI model examples.

**Configuration and injection**
- `ConfigurationElement::resolve()` throws a `RuntimeException` naming the element when it is missing
  from `cube.php` and has required options (`AuthenticationConfiguration`), instead of an
  `ArgumentCountError`.
- `RequestContext` never resets the `Injector` : bindings declared with `provide()` stay available
  inside `run()` / `oneShot()`.

**Security**
- `AuthenticationProvider` gains `getCredentialFields(): array` : implement it in your own providers
  (return `[]` when there is none). `Authentication::login()` keeps those fields out of the session.
- `HasScopedSession` scopes changed key once (`md5(static::class)`) : scoped session values, the
  authentication one included, are lost on the first request after the upgrade, so users log in again.
- `AuthenticationProvider` no longer declares `attempt()` : a provider checking credentials implements
  `VerifiesCredentials` as well, and `Authentication::attempt()` throws a `RuntimeException` with a
  provider that does not. `PasswordAuthentication` extends `ModelAuthentication`.
- `Authentication` opens its session on first use instead of when it is built.

**Data**
- `SavedModel::$database` is never `null`.
- `Database::transaction()` and `Plan::transaction()` return the callback's value and rethrow its
  exception after the rollback, where they returned the `Throwable` (or `null`). Code written
  `if ($error = $database->transaction(...))` still runs but now reads the callback's value : switch it
  to `safeTransaction()`, which returns a `TransactionResult` (`isSuccessful`, `value`, `exception`).
  `QueryBuilder::transaction()` is removed.
- `DATETIME` and `TIMESTAMP` values are stored in UTC : converted when written, by a model as by a
  `where()` or a `set()`, and back to the application timezone when a model reads them. They were
  written in the application timezone, and only RFC 3339 strings were converted. An application whose
  timezone is not UTC either migrates its rows to UTC, or keeps its local times with
  `new DateTimeConfiguration(storageTimezone: null)`. A raw query answers the stored UTC string :
  `ModelField::fromStoredTime()` reads it.
- `QueueDriver` stores a `QueuedItem` (arguments, attempt, availability) : `push(QueuedItem $item)` and
  `next(): ?QueuedItem` replace `push(array $args)` and `next(): ?array` in a driver of your own.
  Items already stored as an array of arguments are processed as a first attempt.
- `Query::fetch()` on an insert, update or delete returns the number of rows written, where it returned
  `[]`. `first()`, `chunk()`, `toBunch()` and `fetchBunch()` throw a `LogicException` on those
  queries : `Model::delete()->...->first()` becomes `->limit(1)->fetch()`. `Query` takes a second
  template, `Query<TModel,TResult>` : update your `@param Query<Product>` annotations.
- `make:dto` takes the JSON sample as an argument (a file, an `http(s)` URL or the JSON text) and the
  root class name as `--name`, and only asks for what is missing. The sample must be a JSON object. It
  also writes ISO dates as `?string`, a `keys()` entry for renamed keys only, and no date in the header
  of the class.
- `AutoDataToObject::toArray()` exports public properties only.
- The migration history is ordered by insertion id rather than `created_at`.
- A `HasOne` without a matching row is `null`, through `load()` as well as a query's `with()` (which
  used to give a model holding only `null` fields). Reading it no longer throws.
- Removed : `MigrationManager::catchUpTo()`, `Plan::allowExperimentalFeatures()`,
  `UnsupportedByDBMSException`.
- `MigrationManager` is one class for every driver : the `Migration\Adapters\*` classes are removed,
  build `new MigrationManager($database, $configuration)` instead.
- `QueryBuilder` holds the SQL rendering, and the `Postgres` / `SQLite` builders no longer extend
  `MySQL`. A custom builder declares `getIdentifierDelimiters()` and `getUnboundedLimit()`.
- The `MySQL`, `PostgreSQL` and `SQLite` plans extend `Migration\SQLPlan`, and the
  `ModelGenerator` adapters no longer extend `SQLite` : a custom adapter implements `listTables()`,
  `listForeignKeys()`, `listColumns()` and `getModelField()`.
- SQLite quotes every table and column name it renders.
- Date fields are hydrated whenever a model is built or assigned : `DATETIME` and `TIMESTAMP` hold a
  `DateTimeImmutable`, `DATE` a `Cube\Data\Date` (answered `Y-m-d`). They used to hold the string the
  driver returned, and a joined relation a mutable `DateTime`. Code treating them as strings
  (`substr($model->created_at, 0, 10)`) reads them through `format()` now ; regenerate your models
  for the `@property` types.
- A `DATETIME` or `TIMESTAMP` field is answered in ATOM format (`2026-11-27T14:30:00+01:00`) by
  `toArray()` and JSON responses, where it used to be `Y-m-d H:i:s` ; a `DateTimeInterface` inside an
  answered array too, where it was encoded as an object. Your API clients read RFC 3339 dates, or you
  keep the former format with `new DateTimeConfiguration('Y-m-d H:i:s')` in `cube.php`. `DATE` fields
  keep `Y-m-d`.

**Background work and CLI**
- Schedules take `[Class::class, 'method']` or an invokable class name instead of a callable :
  `routine:launch` runs every task due in its own `routine:run` process, in parallel, and a task
  still running is skipped by the next launch instead of running twice at once (`lock: false` lets
  it overlap). Turn each closure given to `Cube\schedule()`, `everyMinute()`, `everyHour()`,
  `daily()` or `Scheduler::add()` into a method or an invokable class.
- Cron expressions combine a restricted day of the month and a restricted day of the week with OR,
  like crontab.
- `cube:queue --queue=<name>` and `cube:dispatch --event=<name>` refuse a short name matching several
  classes, and list them.
- `websocket:serve` logs nothing without `-l` / `--log` (the option used to have no effect, and the
  server logged to `cube.csv`).
- `Channel::emit()` waits for the websocket server's answer and returns whether it accepted the
  signal. `Channel::redirect()` points to `localhost` when the server binds a wildcard address.

**Utilities**
- `Text::dontStartsWith()` and `Text::dontEndsWith()` are renamed `Text::leftWordTrim()` and
  `Text::rightWordTrim()`, same behaviour : replace every call.

**Server files** — copy them again, or apply the changes to your copy :
- `Makefile` : `deploy` builds the image first, then runs `migrate:migrate`, `PostDeployment` and
  `configuration:cache` on it before starting php-fpm.
- Two Docker stacks from one multi-stage `Docker/Dockerfile.php`. `docker-compose.yml` is production :
  the project is copied into the image, OPcache never revalidates, composer installs
  `--no-dev --classmap-authoritative`. The new `docker-compose.override.yml` is development, read by a
  plain `docker compose up` (`make dev`) : the project is mounted, `vendor/` lives in a volume. The
  `Makefile` production targets pass `-f docker-compose.yml`.
- `Makefile` : `make exec` opens a bash in php-fpm and `make launch-scheduler` runs `routine:launch` in
  it, both as `www-data` ; call the latter from the host's cron.
- The Docker stack answered no request : nginx and php-fpm each declared their own `/var/www` volume,
  so nginx's stayed empty (nginx now takes php-fpm's volumes with `volumes_from`), and the mounted
  `Storage/` belonged to the host user, so php-fpm could not even write its logs. The image now
  gives `www-data` the ids of the host user, `UID` and `GID` in `.env` (`1000` by default), and every
  process runs as that user, never as root : rebuild the image, and if a previous stack left
  `Storage/` to uid 33, `sudo chown -R $(id -u):$(id -g) Storage` once. The Makefile creates
  `Storage/` before starting the stack.
- `docker-compose.yml` names the image `${COMPOSE_PROJECT_NAME}-php`, so that background services
  (queue workers, websocket server) run on it, and `Docker/Dockerfile.php` installs `pcntl`, so that
  a worker stopped by Docker finishes its current item.
- `Tests/bootstrap.php` : `TestContext::useTemporaryStorage()`, which removes `Storage/Tests-*` at the
  end of the run.
- New `AGENTS.md` and `CLAUDE.md`, pointing coding agents to `vendor/yonis-savary/cube/ai/FRAMEWORK.md`.

### Added

- Single sign-on : `SingleSignOn::redirect()` sends the user to an identity provider and `callback()`
  gives back an `ExternalIdentity`, through the authorization code flow with PKCE and a `state` check.
  `OpenIDConnectProvider` works with any OpenID Connect issuer (`OpenIDConnectProvider::google()`),
  `AuthorizationCodeProvider` is the base for any other OAuth 2.0 provider, and
  `SingleSignOnConfiguration` declares them. `ModelAuthentication` finds users by id without
  checking a password, and `Test\FakeIdentityProvider` fakes a provider in your tests.
- Bearer tokens : the `BearerAuthentication` middleware authenticates a request by its
  `Authorization: Bearer` header, through a provider implementing `VerifiesBearerTokens`, for that
  request only (no session, no cookie). A refused token is answered `401` with
  `WWW-Authenticate: Bearer error="invalid_token"`.
- `Identifier` : `uuid4()`, time-ordered `uuid6()`, `prefixed('whsec_')` secrets recognizable when they
  leak, and `hash()` / `matches()` (HMAC on `APP_KEY`, constant-time) to store a secret you never read
  back. `hash256()` / `matches256()` do the same without key, and are less secure.
- `SignedPayload::sign($payload, expiresAt: ...)` : `verify()` refuses the payload from that moment on.
  Payloads signed before stay readable.
- OpenAPI response attributes (`#[ModelResponse]`, `#[ResourceResponse]`, `#[ObjectResponse]`,
  `#[RawResponse]`, `#[NoContentResponse]`) go on a controller class, for each of its methods, and on a
  middleware class, for every route it guards. The most specific declaration of a status code wins.
- Rate limiting : extend `RateLimiter` with a `limit()` and a `window()` to get a policy counted over a
  sliding window, then `attempt()` (refused attempts count nothing), `wait()` with an optional timeout
  to stay under a third-party API limit, `availableIn()` and `clear()`. `RequestRateLimiter` keys it on
  the client address, and a `Throttle` middleware subclass answers `429` with `Retry-After` and the
  `RateLimit` / `RateLimit-Policy` headers, documented in OpenAPI on its own.
- `Cache::increment()` adds to a counter atomically, even between processes.
- `RouterConfiguration::$trustedProxies` and `Request::getClientIp()` : the client address forwarded in
  `X-Forwarded-For` by your reverse proxies, and only by them. `IpAddress::isRange()` and
  `isInRange()` check CIDR networks.
- OpenAPI response attributes declared on a parent class apply to its subclasses.
- `HttpClient::withPublicOnly()` (or `isPublicOnly()` overridden) refuses any host resolving to an
  address that is not public, with a `NonPublicAddressException`, and pins the checked addresses with
  `CURLOPT_RESOLVE`, redirections included. `IpAddress::isPublic()` is the check on its own.
- `Request::getValidatedSource()` chooses what the rules validate : `RequestSource::Merged` (the query
  string merged with the body, the default), `Body` (the body alone, a JSON list or scalar included)
  or `RawBody` (the raw string). `UploadRule::fromBase64()` turns a base64 string or a data URI into an
  `Upload`, checking a data URI's declared type against the content, and `UploadRule::fromRawBody()`
  does the same for a raw body. `Upload::fromContent()` builds an upload from bytes.
- `DatabaseDriver` enum (`SQLite`, `MySQL`, `Postgres`) for `DatabaseConfiguration::$driver` and the
  `Database` constructor, which still take a PDO driver name as a string for a DBMS you add.
  `Database::getDriver()` is now lowercased and trimmed, as its documentation said.
- `websocket:serve` and `cube:queue` check the database connection every
  `DatabaseConfiguration::$keepAliveInterval` seconds (300 by default) and reconnect when the server
  closed it. `Database::ping()`, `reconnect()` and `keepAlive()` do the same in your own processes.
- `DateTimeConfiguration::$outputFormat` sets how dates with a time are answered, ATOM by default.
  `Param::datetime()` accepts RFC 3339 dates as well, and a model writes any RFC 3339 date it holds in
  the application timezone. OpenAPI documents an answered date as `format: date-time`.

- Websocket channels can receive messages from clients : declare their shape with
  `Channel::getMessageRule()` and handle them in `Channel::onMessage()`. A connection may send
  `WebsocketConfiguration::$maxMessagesPerMinute` messages (600 by default), and `emit()` works inside the
  socket process.
- `php do migrate:rollback [--steps=N]`, calling `Migration::down()`.
- SQLite migrations rebuild the table for what SQLite cannot alter in place : `alterColumn()`,
  `addForeignKey()`, `dropConstraint()`, and the `addColumn()` / `dropColumn()` calls it refuses. They
  used to log a warning and do nothing, so a MySQL application whose migrations alter columns now
  runs its test suite on SQLite. Foreign keys are switched off around the migration transaction and
  checked before it commits (`Plan::transaction()`).
- `php do make:integration <openapi.json|url>` generates, from an OpenAPI 3.0 / 3.1 JSON document read from a
  file or fetched from a URL (`--header` adds a header to that request), an `HttpClient` with one method
  per operation and the `ConfigurationElement` holding its URL and one credential per security scheme,
  each operation sending the credentials of the schemes it accepts. Responses are read into
  `DataToObject` classes (`Refs\Output`, `Http\Responses\<Operation>Response`), requests are built as
  `AutoDataToObject` classes (`Refs\Input`, `Http\Requests\<Operation>Request`) whose unset optional
  properties are not sent.
  `--endpoint` selects operations, `--lenient` makes every property optional.
  `make:integration` and `make:dto` take `--namespace` to choose where the classes go, and `--header`
  to fetch their input from a URL.
- `AutoDataToObject::keys()` writes a property under another key, the mirror of `DataToObject::keys()`.
- `php do routine:generate` also prints the crontab line for the Docker stack, `make launch-scheduler`,
  before the plain one.
- `Bunch::fromAssoc()`, `Bunch::rangeFrom()`, and `Bunch` is iterable with `foreach`.
- `ModelResource`, `ModelFactory` / `Model::factory()`, and their OpenAPI support
  (`#[ResourceResponse]`).
- `ModelFactory::with()` makes the named relations along with the model, and `#[ResourceResponse]` /
  `#[ModelResponse]` take a `with` list of the relations an endpoint loads. In the OpenAPI document,
  a model schema now references the schema of each relation's model, optional, instead of inlining it.
- `ModelField::references()` accepts a model class as well as a table name.
- `ModelField::defaultExpression('CURRENT_TIMESTAMP')`, a default computed by the database and written
  as is in the `DEFAULT` clause, where `default()` binds a literal. `models:generate` reads them back
  from MySQL, PostgreSQL and SQLite.
- `ModelField::json()` and `ModelField::jsonb()` : a JSON document decoded on read and encoded on save,
  `JSONB` on PostgreSQL for `jsonb()`. `models:generate` reads both column types back.
- `Request::toPsrRequest()` and `Response::fromPsrResponse()`, the missing directions of the PSR-7 bridge.
- Delayed and retried queue items : `Queue::queueIn()` / `pushIn()` make an item available later,
  `throw new RetryLater($seconds)` from `__invoke()` pushes the item back with a delay, `onError()` may
  return a delay, and `$this->attempt()` gives the attempt being processed. A waiting item no longer
  holds the worker.
- `DateTimeConfiguration(timezone: ...)` sets the application timezone when the framework loads ; the
  application skeleton reads it from `APP_TIMEZONE`. `storageTimezone` (`'UTC'`) is the timezone dates
  are stored in.
- `DatabaseConfiguration(pdoOptions: [...])` : PDO attributes for the connection Cube opens, such as
  `Pdo\Mysql::ATTR_FOUND_ROWS` to count matched rows on MySQL.
- Nested transactions : a `transaction()` inside another one runs in a savepoint and only rolls back its
  own changes. A nested `BEGIN` used to commit the outer transaction on MySQL and PostgreSQL, and fail
  on SQLite.
- `TestContext::useTemporaryStorage()`, `Configuration::removeFromCache()`, `Router::cleanCache()`.
- `CubeTestCase` resets `MockServers` after each test, and `assertModelExists()` works.
- `php do test` forwards its arguments to PHPUnit and answers its exit code.
- `ai/FRAMEWORK.md`, guidelines for coding agents writing an application with Cube.
- The documentation is rewritten in reading order, from installation to deployment.
- Static analysis : PHPStan level 6 in the CI (`make analyse`), current errors kept in a baseline.

### Fixed

See `ROADMAP.md` for the detail of each point : `S01`–`S46` (security audit) and `R01`–`R36`.

Also fixed :
- A configuration cached by an older Cube was read by the new one, whose elements may have gained
  properties : `Typed property ... must not be accessed before initialization`. The cache is tied to
  the installed version of Cube, and `PostDeployment` clears every cached configuration.
- `configuration:cache` read the configuration through the cache it was about to write, copying a stale
  cache over itself : it reads `cube.php`.
- `models:generate` wrote every literal column default as `->default(NULL)` : a `BOOLEAN NOT NULL
  DEFAULT false`, a string or a number default is read back with its value. Regenerate your models.
- `models:generate` put its own imports first on every run, reordering the `use` statements of a
  model sorted by a formatter even when nothing changed : the file keeps its order.
- A `Cube\Data\Date` given to `where()` or `set()` was written `Y-m-d 00:00:00`, which matched no
  `DATE` column on SQLite : it is written `Y-m-d`.
- On MySQL, an update or a delete whose subquery reads the table being written failed with error 1093 :
  Cube wraps that subquery in a derived table.
- `models:generate` generated every `DATETIME` column as a `DATE` field, its type name starting with
  `DATE` : the field answered no ATOM date, validated as a bare date, and a `DateTime` written to it
  lost its time. Regenerate your models.
- `models:generate` failed on a SQLite database without any `AUTOINCREMENT` table (`no such table:
  sqlite_sequence`), and missed the `AUTOINCREMENT` of a table not inserted into yet : it reads the
  table declarations instead.
- `models:generate` on Postgres generated a `bool` column as a string, and an `interval` or a range
  (`int4range`, `daterange`...) as an integer or a date : they are a boolean and strings.
- `models:generate` on MySQL marked a column with `DEFAULT CURRENT_TIMESTAMP` as `generated()` (its
  `DEFAULT_GENERATED` extra), so the ORM never wrote it, even when given a value. Such a column is now
  generated with `defaultExpression()` : regenerate your models to drop the wrong `generated()`.
- Postgres and SQLite `UPDATE` queries with a join but no `where()` lost their `WHERE` keyword.
- `HttpMessage::getJSON()` decodes the displayed body, so it reads a `Response::file()`.
- `ResponseAssert::json()` throws on an invalid body instead of answering `null`.
- `ValidationReturn::mergeWith()` threw on keyed errors ; `addErrorKey()` appends to an existing key.
- `Plan::addUniqueIndex()` creates the index on SQLite instead of logging a warning.
- `MigrationManager` only runs the `.php` files of `Migrations/`.
- `models:generate` refuses a foreign key pointing to a table whose name is not a plain identifier.
- `TestContext::useTemporaryStorage()` no longer empties a directory a symbolic link points to.
- A `#[ResourceResponse]` example never reads the database : a relation the resource loads is `null`.
- A `Logger` destroyed at shutdown after PHP closed its stream no longer throws a `TypeError`.
- An `HttpMockServer` answers a request built with an absolute URL (`new Request('GET', 'https://...')`),
  which always got a 404 because the slash after the host was removed along with it.
