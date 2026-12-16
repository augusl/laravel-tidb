laravel-tidb
================

Laravel database driver for [TiDB](https://github.com/pingcap/tidb), maintained here as a fork of [colopl/laravel-tidb](https://github.com/colopl/laravel-tidb).

## Requirements

- Laravel 13 with PHP 8.3 or later, or Laravel 12 with PHP 8.2 or later
- PDO MySQL
- TiDB 7.0 or later

## Installation

```sh
composer require "augusl/laravel-tidb:^2.1"
```

If you already require `colopl/laravel-tidb`, replace that entry in `composer.json` with `"augusl/laravel-tidb": "^2.1"` when updating your dependencies. Both packages use the same `Colopl\TiDB` namespace and cannot be installed together.

Laravel discovers the service provider automatically. In `config/database.php`, copy your MySQL connection settings to a connection named `tidb`, set its `driver` to `tidb`, and configure the TiDB host, port and credentials. Use `DB_CONNECTION=tidb` for the default connection or select it explicitly with `DB::connection('tidb')`.

If the connection reads `DB_URL`, use a `tidb://` URL or leave it unset. A `mysql://` URL overrides the configured driver and makes `id()` use `AUTO_INCREMENT`. Before running migrations, create the database and check that `DB::connection('tidb')->getDriverName()` returns `tidb`.

**Upgrading from 2.0?** Review the [upgrade notes](CHANGELOG.md#upgrading-from-20) before updating. Version 2.1 rejects unsafe combinations of `groupLimit()` and validates foreign keys before creating a table.

To set the [replica read mode](https://docs.pingcap.com/tidb/stable/follower-read/), add `replica_read` alongside `driver`. Blank values leave the session unchanged. TiDB rejects invalid modes.

## Per-group limits

Laravel's `groupLimit()` and limited eager loading use `ROW_NUMBER()` on TiDB. Enable [window functions](https://docs.pingcap.com/tidb/stable/system-variables/#tidb_enable_window_function) on each reader and writer used for these queries. The driver leaves session settings unchanged.

An offset skips rows **within each group** in either call order. In an eager-load constraint, `limit(2)->offset(1)` and `offset(1)->limit(2)` both select the second and third records per parent. Use a unique tie-breaker such as `id` within each group.

```php
use Illuminate\Support\Facades\DB;

$db = DB::connection('tidb');
$ranked = $db->table('events')
    ->select(['id', 'category_id', 'name'])
    ->orderByDesc('created_at')->orderByDesc('id')
    ->groupLimit(2, 'category_id')->offset(1);

$events = $ranked->get();
```

Use `fromSub()` to operate on the **combined result**. Laravel reserves `laravel_row` for the rank, so give source columns unique names and exclude that internal column from the outer projection. Rows with the same rank have no guaranteed order across groups, so set a unique outer order for pagination.

```php
$rows = $db->query()->fromSub($ranked, 'ranked')->select(['id', 'category_id', 'name']);

$count = (clone $rows)->count();
$first = (clone $rows)->orderBy('id')->first();
$page = (clone $rows)->orderBy('id')->paginate(20);
$categories = (clone $rows)->select('category_id')->distinct()->pluck('category_id');
```

- Apply aggregates, unions, global limits, pagination and chunking to the outer query. Methods such as `first()`, `value()` and `sole()` also set a limit. The driver rejects these combinations directly on `groupLimit()` because Laravel can change which rows are ranked. Use `get()` or `cursor()` to read the grouped rows directly.
- Use the outer query for `distinct()` across multiple ranks. The window row number participates in SQL deduplication. For a single rank, direct `distinct()` is supported.
- For `PDO::FETCH_GROUP`, `PDO::FETCH_KEY_PAIR`, custom PDO callbacks or fetch modes set by `StatementPrepared` listeners, select the desired columns in the outer query. This keeps `laravel_row` out of the data before PDO groups or transforms it. On a direct `groupLimit()` query, a `PDO::FETCH_FUNC` callback receives the rank as its last argument and the driver leaves its return value intact.
- Window ordering uses source columns, even when a computed alias has the same name. To sort by a computed alias, project it in a separate query first, then call `$db->query()->fromSub($source, 'events')->orderByDesc('points')->groupLimit(2, 'category_id')`.
- Select the target keys before updating or deleting. A direct `update()` or `delete()` would ignore the group limit and is rejected.

## Migrations

```php
use Colopl\TiDB\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

Schema::connection('tidb')->create('events', function (Blueprint $table) {
    $table->id();
    $table->integer('category_id')->nullable()->index();
    $table->string('name')->index();
    $table->timestamps();
});
```

### Primary keys

On a TiDB connection, `$table->id()` creates a **signed** `BIGINT PRIMARY KEY AUTO_RANDOM` column. Other connections keep their native Laravel behavior. For a specific shard bit count, use `$table->bigInteger('id')->autoRandom(3)`. [TiDB accepts 1 to 15 shard bits](https://docs.pingcap.com/tidb/stable/auto-random/). Both `autoRandom()` and `autoRandom(null)` use the server default.

For a composite primary key, put the `AUTO_RANDOM` column first, for example `$table->primary(['id', 'tenant_id'])`. Declare columns in the desired order when creating a table. Use `first()` or `after()` with `change()` to reposition an existing key.

When changing an existing column, repeat its original shard bit count and other attributes, for example `$table->bigInteger('id')->autoRandom(3)->comment('Event ID')->change()`.

For existing `BIGINT UNSIGNED` keys, `insertGetId()` returns a decimal string when the value exceeds `PHP_INT_MAX`. Set `protected $keyType = 'string';` on Eloquent models using those keys to prevent an integer cast. Leave `$incrementing` enabled for server-generated IDs.

On queries built from `Colopl\TiDB\Connection`, PHPStan infers `int|string|null` for `insertGetId()`. If your code requires an integer, check `is_int($id)` before returning it. A cast can lose precision. Inside `pretend()`, the insert is skipped, so the result can be `null` or the previous ID.

### Foreign keys

Match the [type and signedness of the referenced column](https://docs.pingcap.com/tidb/stable/foreign-key/). To reference the `events.id` column above, set `unsigned(false)` **before** `constrained()`.

```php
Schema::connection('tidb')->create('attendees', function (Blueprint $table) {
    $table->id();
    $table->foreignId('event_id')->unsigned(false)->constrained('events');
});
```

For an unsigned parent such as `bigIncrements('id')`, use Laravel's default `foreignId('event_id')->constrained('events')`. For an existing `bigInteger` column, use `$table->foreign('event_id')->references('id')->on('events')`. Calling `constrained()` or `references()` directly on a plain column throws an exception.

Declare complete foreign keys in `Schema::create()` to include them in the same statement as the table. The driver rejects duplicate primary keys and ALTER-only options such as `lock()` or `inplace()` on inline constraints before executing any DDL. If you need an ALTER-specific option supported by your Laravel and TiDB versions, add the constraint explicitly in `Schema::table()`. A failed separate ALTER leaves the table in place.

If an earlier migration failed with TiDB error 3780 or used `bigInteger(...)->constrained()`, check `SHOW CREATE TABLE` and look for orphan rows before adding the missing constraint in a new migration. Upgrading the driver leaves existing tables unchanged.

## Compatibility notes

Nested transactions use savepoints. Multiple schema changes may execute as separate statements. See [TiDB MySQL compatibility](https://docs.pingcap.com/tidb/stable/mysql-compatibility) for database limitations.

On TiDB 7.0.0, `fullText()` can produce warning 1214 without creating an index. Verify support on your server and check `SHOW INDEX` after migrating. This driver does not implement MySQL GTID tracking or TiDB vector indexes. Use a MySQL-compatible client for an interactive SQL shell.

## Contributing

Run the integration tests with Docker Compose.

```sh
docker compose run --build --rm test
docker compose down
```

See the [contributing guide](CONTRIBUTING.md) for offline tests, static analysis and instructions for using a local TiDB instance.

## License

Licensed under the [Apache License 2.0](LICENSE).
