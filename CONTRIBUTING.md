# Contributing

Use PHP 8.2+ for Laravel 12 or PHP 8.3+ for Laravel 13, Composer 2 and PDO MySQL. Keep the existing `Colopl\TiDB` namespace and follow Laravel's conventions. Limit changes to the TiDB driver and keep the default MySQL connection working.

## Local checks

From a fresh checkout, install the dependencies and run the checks that do not require TiDB.

```sh
composer install
composer validate --strict
composer dump-autoload --optimize --strict-psr --strict-ambiguous
composer analyse
composer test -- tests/Schema/GrammarTest.php tests/Query tests/ProcessorTest.php
```

To test a specific Laravel major, run `composer update --with "laravel/framework:^12.0"` or `composer update --with "laravel/framework:^13.0"`. The lock file is local to your checkout.

## Integration tests

Use a **dedicated test instance** with window functions and foreign key checks enabled. Tests connect as `root`, create a temporary database and drop it at process shutdown. Never target an application database.

```sh
docker compose run --build --rm test
docker compose down
```

Compose defaults to TiDB 7.0.0. To exercise the other CI version, run `TIDB_VERSION=v8.5.8 docker compose run --build --rm test`. With a local TiDB server, use `TIDB_TEST_SOCKET=/path/to/tidb.sock composer test`.

## Pull requests

Describe the affected PHP, Laravel and TiDB versions, the behavior you observed and the expected result. Include a regression test. For migrations, verify the stored schema and constraint behavior. For queries, assert returned values and bindings. Update the README and the unreleased changelog for user-visible changes.

Report test results and any checks you could not run. Remove credentials and application data from examples, logs and SQL.
