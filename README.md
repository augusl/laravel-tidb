laravel-tidb
================

Laravel database driver for [TiDB](https://github.com/pingcap/tidb), maintained here as a fork of [colopl/laravel-tidb](https://github.com/colopl/laravel-tidb).

## Requirements

- Laravel 13 with PHP 8.3 or later, or Laravel 12 with PHP 8.2 or later
- PDO MySQL
- TiDB 7.0 or later

## Installation

```sh
composer require augusl/laravel-tidb:^2.0
```

If you already require `colopl/laravel-tidb`, replace that entry in `composer.json` with `"augusl/laravel-tidb": "^2.0"` when updating your dependencies. Both packages use the same `Colopl\TiDB` namespace and cannot be installed together.

Laravel discovers the service provider automatically. In `config/database.php`, copy your MySQL connection settings to a connection named `tidb`, set its `driver` to `tidb`, and configure the TiDB host, port and credentials. Use `DB_CONNECTION=tidb` for the default connection or select it explicitly with `DB::connection('tidb')`.

## Migrations

```php
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

Schema::connection('tidb')->create('events', function (Blueprint $table) {
    $table->id();
    $table->string('name')->index();
    $table->timestamps();
});
```

On a TiDB connection, `$table->id()` creates a `BIGINT PRIMARY KEY AUTO_RANDOM` column. For a specific shard bit count, use `$table->bigInteger('id')->autoRandom(3)`. Other database connections keep their native Laravel schema behavior.

Nested transactions use savepoints. Multiple schema changes may execute as separate statements. See [TiDB MySQL compatibility](https://docs.pingcap.com/tidb/stable/mysql-compatibility) for database limitations.

## Testing

Run the integration tests with Docker Compose.

```sh
docker compose run --build --rm test
docker compose down
```

With local dependencies installed, run the SQL compilation tests without a server using `vendor/bin/phpunit tests/Schema/GrammarTest.php`. To run the full suite against a dedicated local TiDB instance, set `TIDB_TEST_SOCKET` to its Unix socket path. The suite creates and drops a temporary database.

## License
Apache 2.0 - See [LICENSE](./LICENSE) for more information.
