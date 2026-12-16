# v2.1.1 (2026-12-16)

- PHPStan now recognizes `unsignedBigInteger()->autoRandom()` on the TiDB blueprint and infers `int|string|null` for `insertGetId()` on the TiDB query builder. Code that assumes an integer may need a type check. SQL and runtime behavior are unchanged.
- Clarify how the `DB_URL` scheme selects the driver and how to verify the active connection before migrating.

# v2.1.0 (2026-12-16)

## Upgrading from 2.0

- Install the PDO MySQL extension. Composer now checks for `ext-pdo_mysql`.
- Enable `tidb_enable_window_function` on each reader and writer used for [per-group limits](README.md#per-group-limits) or limited eager loading.
- Wrap a `groupLimit()` query in `fromSub()` before using `first()`, pagination, global limits, aggregates, unions or multi-rank `distinct()`. The driver now throws `LogicException` for these combinations and direct grouped updates or deletes. Select target keys before writing. Project computed sort keys in a subquery before ranking.
- Check [foreign keys](README.md#foreign-keys) when replaying migrations. For signed `id()` keys, use `foreignId(...)->unsigned(false)->constrained()`. Calling `constrained()` or `references()` on a plain column now throws. Add constraints that need `lock()` or `inplace()` separately with `Schema::table()`.
- For unsigned keys above `PHP_INT_MAX`, `insertGetId()` now returns a decimal string. Use `protected $keyType = 'string';` on the corresponding Eloquent models.

## Fixes

- Use `ROW_NUMBER()` for per-group limits and limited eager loading. Apply offsets per group in either call order. Keep the original query reusable after SQL previews and preserve window parameter order in `mergeBindings()`.
- Remove the rank column from flat rows before `afterQuery()` callbacks for both `get()` and `cursor()`. Preserve all rows in PDO fetch groups and leave `PDO::FETCH_FUNC` return values intact.
- Preserve `AUTO_RANDOM` on column changes, renames and explicit primary keys, including composite keys. Treat `autoRandom(null)` as the server default and reject invalid shard bit counts.
- Include foreign keys in `CREATE TABLE` so an incompatible reference fails before the table is created. Reject duplicate primary keys and incomplete foreign keys before executing DDL.
- Keep indexes, constraints, starting values and timestamp modifiers consistent across repeated SQL previews. Respect explicitly skipped commands.
- Leave the session's replica read mode unchanged for blank configuration. Pass non-empty modes to TiDB without stripping invalid characters.
- Identify the driver as TiDB and exclude system schemas from default listings.

## Deprecations

- `Blueprint::useAndNullifyIndexCommands()` and `Blueprint::compileNothing()` remain available for compatibility. The TiDB grammar now compiles inline indexes directly.

# v2.0.0 (2026-12-15)

- Support Laravel 13 on PHP 8.3+ and retain Laravel 12 support on PHP 8.2+.
- Publish the fork as `augusl/laravel-tidb` with the existing `Colopl\TiDB` namespace.
- Keep TiDB schema behavior local to TiDB connections and preserve shard options in `CREATE TABLE`.

# Upstream v3.1.0 (2024-03-15)

Added
- Laravel 11 Support (#5)
