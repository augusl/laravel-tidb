<?php

namespace Colopl\TiDB\Tests\Schema;

use Colopl\TiDB\Schema\Blueprint;
use Colopl\TiDB\TiDBServiceProvider;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint as FrameworkBlueprint;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class GrammarTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [TiDBServiceProvider::class];
    }

    private function blueprint(string $type = Blueprint::class): FrameworkBlueprint
    {
        $connection = $this->app['db']->build(['driver' => 'tidb', 'database' => 'test']);
        $connection->useDefaultSchemaGrammar();

        return new $type($connection, 'events');
    }

    public function testExplicitPrimaryAndIndexesSurviveRepeatedCompilation(): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->bigInteger('id')->autoRandom(3)->primary();
        $table->string('slug')->unique();
        $table->integer('category')->index();

        $sql = $table->toSql();
        self::assertCount(1, $sql);
        self::assertSame(1, substr_count($sql[0], 'primary key'));
        self::assertStringContainsString('auto_random(3)', $sql[0]);
        self::assertStringContainsString('primary key (`id`)', $sql[0]);
        self::assertStringContainsString('unique index `events_slug_unique` (`slug`)', $sql[0]);
        self::assertStringContainsString('index `events_category_index` (`category`)', $sql[0]);
        self::assertSame($sql, $table->toSql());
    }

    public function testAlterPreviewDoesNotAccumulateStartingValuesOrStaleIndexes(): void
    {
        $table = $this->blueprint();
        $table->increments('seq')->change()->startingValue(101);
        $slug = $table->string('slug')->index('old_index');

        $sql = $table->toSql();
        self::assertContains('alter table `events` auto_increment = 101', $sql);
        self::assertStringContainsString('`old_index`', implode(' ', $sql));
        self::assertSame($sql, $table->toSql());

        $slug->index('new_index');
        self::assertSame(str_replace('old_index', 'new_index', $sql), $table->toSql());
    }

    public function testAlterPreviewDoesNotPersistTimeDefaultsOrUpdateExpressions(): void
    {
        $table = $this->blueprint();
        $added = $table->timestamp('created_at')->useCurrent();
        $changed = $table->dateTime('updated_at')->default('2001-02-03 04:05:06')
            ->useCurrent()->useCurrentOnUpdate()->change();

        $preview = $table->toSql();
        self::assertStringContainsString('default CURRENT_TIMESTAMP', $preview[0]);
        self::assertStringContainsString('on update CURRENT_TIMESTAMP', $preview[1]);

        $added->useCurrent(false);
        $changed->useCurrent(false)->useCurrentOnUpdate(false);
        self::assertSame([
            'alter table `events` add `created_at` timestamp not null',
            "alter table `events` modify `updated_at` datetime not null default '2001-02-03 04:05:06'",
        ], $table->toSql());
    }

    public function testNullUsesDefaultAutoRandomBits(): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->bigInteger('id')->autoRandom(null);

        self::assertSame(['create table `events` (`id` bigint not null primary key auto_random)'], $table->toSql());
    }

    public function testChangingAutoRandomOnlyModifiesTheExistingPrimaryColumn(): void
    {
        $table = $this->blueprint();
        $table->bigInteger('id')->autoRandom(3)->primary()->first()->change();

        self::assertSame(['alter table `events` modify `id` bigint not null auto_random(3) first'], $table->toSql());
    }

    public static function invalidShardBits(): array
    {
        return [[-1], [0], [16]];
    }

    #[DataProvider('invalidShardBits')]
    public function testRejectsInvalidShardBits(int $bits): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->blueprint()->bigInteger('id')->autoRandom($bits);
    }

    public static function plainColumnForeignKeys(): array
    {
        return [
            [Blueprint::class, 'constrained', true],
            [Blueprint::class, 'references', false],
            [FrameworkBlueprint::class, 'constrained', false],
            [FrameworkBlueprint::class, 'references', true],
        ];
    }

    #[DataProvider('plainColumnForeignKeys')]
    public function testPlainColumnCannotSilentlyIgnoreForeignKey(string $type, string $method, bool $create): void
    {
        $table = $this->blueprint($type);
        if ($create) {
            $table->create();
        }

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('foreignId');
        $column = $table->bigInteger('user_id');
        if ($method === 'constrained') {
            $column->constrained();
        } else {
            $column->references('id')->on('users');
        }
        $table->toSql();
    }

    public function testUnsignedForeignIdsAndAutoIncrementRemainAvailable(): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->bigIncrements('id');
        $table->foreignId('user_id')->constrained();

        $sql = $table->toSql();
        self::assertCount(1, $sql);
        self::assertStringContainsString('`id` bigint unsigned not null auto_increment primary key', $sql[0]);
        self::assertStringContainsString('`user_id` bigint unsigned not null', $sql[0]);
        self::assertStringContainsString('foreign key (`user_id`) references `users` (`id`)', $sql[0]);
    }

    public function testInlineForeignKeyPreservesPrefixesColumnsAndActions(): void
    {
        $connection = $this->app['db']->build(['driver' => 'tidb', 'database' => 'test', 'prefix' => 'app_']);
        $queries = $connection->pretend(function ($connection) {
            $connection->getSchemaBuilder()->create('events', function (Blueprint $table) {
                $table->bigInteger('user_id');
                $table->integer('tenant');
                $table->foreign(['user_id', 'tenant'], 'owner')
                    ->references(['id', 'tenant'])->on('users')->cascadeOnDelete()->restrictOnUpdate();
            });
        });

        self::assertCount(1, $queries);
        self::assertStringContainsString(
            'constraint `owner` foreign key (`user_id`, `tenant`) references `app_users` (`id`, `tenant`)'
            .' on delete cascade on update restrict',
            $queries[0]['query']
        );
    }

    public function testAddingForeignKeyToExistingTableStillUsesAlter(): void
    {
        $table = $this->blueprint();
        $table->foreign('user_id')->references('id')->on('users');

        self::assertSame([
            'alter table `events` add constraint `events_user_id_foreign` foreign key (`user_id`) references `users` (`id`)',
        ], $table->toSql());
    }

    public function testAlterOptionsArePreservedOnCommandsThatAreNotInlined(): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->text('body');
        $table->fullText('body')->lock('none');
        $sql = $table->toSql();

        self::assertCount(2, $sql);
        self::assertStringStartsWith('alter table `events` add fulltext', $sql[1]);
        self::assertStringEndsWith(', lock=none', $sql[1]);
    }

    public function testForeignKeysAcceptPreviouslyWorkingWrappedNames(): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->bigInteger('owner_id');
        $table->foreign('owner_id')->references([new Expression('`id`')])->on(new Expression('`users`'));

        self::assertStringContainsString('references `users` (`id`)', $table->toSql()[0]);

        $alter = $this->blueprint();
        $id = new Expression('`id`');
        $key = $alter->foreign('owner_id')->references($id)->on(new Expression('`users`'));
        self::assertStringContainsString('references `users` (`id`)', $alter->toSql()[0]);
        self::assertSame($id, $key->references);
    }

    public function testIncompleteForeignKeyIsRejectedWithFrameworkBlueprint(): void
    {
        $table = $this->blueprint(FrameworkBlueprint::class);
        $table->create();
        $table->foreign('owner_id', 'fk_owner')->on('users');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fk_owner');
        $table->toSql();
    }

    public function testSkippedCommandsStaySkippedAcrossCompilations(): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->bigInteger('id');
        $table->bigInteger('owner_id');
        $table->string('slug')->unique();
        $table->primary('id')->shouldBeSkipped();
        $table->index('owner_id')->shouldBeSkipped();
        $key = $table->foreign('owner_id')->references('id')->on('users');
        $key->shouldBeSkipped();

        $sql = $table->toSql();
        self::assertCount(1, $sql);
        self::assertStringNotContainsString('primary key', $sql[0]);
        self::assertStringNotContainsString('foreign key', $sql[0]);
        self::assertStringNotContainsString('events_owner_id_index', $sql[0]);
        self::assertStringContainsString('events_slug_unique', $sql[0]);
        self::assertSame($sql, $table->toSql());

        $key->shouldBeSkipped(false);
        $withKey = $table->toSql();
        self::assertCount(1, $withKey);
        self::assertStringContainsString('foreign key (`owner_id`)', $withKey[0]);
        self::assertSame($withKey, $table->toSql());
    }

    public function testMissingOptionalIndexAlgorithmIsAllowed(): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->integer('category');
        $index = $table->index('category');
        unset($index['algorithm']);

        self::assertStringContainsString('index `events_category_index` (`category`)', $table->toSql()[0]);
    }

    public static function incompleteForeignKeys(): array
    {
        return [[null, 'id'], ['users', null], ['', 'id'], ['users', []], ['users', ['']], ['users', ['id', 'tenant']]];
    }

    #[DataProvider('incompleteForeignKeys')]
    public function testIncompleteForeignKeyNamesTheConstraint(?string $parent, string|array|null $references): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->bigInteger('owner_id');
        $key = $table->foreign('owner_id', 'fk_owner');
        if ($parent !== null) {
            $key->on($parent);
        }
        if ($references !== null) {
            $key->references($references);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fk_owner');
        $table->toSql();
    }

    public function testLegacyIndexHelpersRemainCallable(): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->integer('n');
        $table->index('n');
        $names = [];
        $table->useAndNullifyIndexCommands(function ($command) use (&$names) {
            $names[] = $command->name;
        });

        self::assertSame(['index'], $names);
        self::assertSame(['create table `events` (`n` int not null)'], $table->toSql());
        self::assertSame([], $table->compileNothing());
    }

    public function testAutoRandomAndAutoIncrementCannotBeCombined(): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->id()->autoIncrement();

        $this->expectException(InvalidArgumentException::class);
        $table->toSql();
    }

    public function testImplicitPrimaryKeysCannotConflict(): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->id();
        $table->increments('other');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('primary key');
        $table->toSql();
    }

    public function testForeignKeyRequiresANonEmptyLocalColumn(): void
    {
        $table = $this->blueprint();
        $table->create();
        $table->foreign([''], 'fk_owner')->references('id')->on('users');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fk_owner');
        $table->toSql();
    }

    public function testShardOptionsFollowTheCompleteCreateStatement(): void
    {
        $connection = $this->app['db']->build([
            'driver' => 'tidb',
            'database' => 'test',
            'prefix' => 'app_',
            'charset' => 'utf8mb4',
            'engine' => 'InnoDB',
        ]);

        $queries = $connection->pretend(function ($connection) {
            $connection->getSchemaBuilder()->create('events', function (Blueprint $table) {
                $table->integer('category')->index();
                $table->shardRowIdBits(4);
                $table->preSplitRegions(2);
            });
        });

        self::assertCount(1, $queries);
        self::assertSame(
            'create table `app_events` (`category` int not null, index `events_category_index` (`category`))'
            .' default character set utf8mb4 engine = InnoDB SHARD_ROW_ID_BITS=4 PRE_SPLIT_REGIONS=2',
            $queries[0]['query']
        );
    }

    public function testOnlyTidbUsesAutoRandomIds(): void
    {
        foreach (['tidb' => 'primary key auto_random', 'mysql' => 'auto_increment primary key'] as $driver => $expected) {
            $connection = $this->app['db']->build(['driver' => $driver, 'database' => 'test']);
            $queries = $connection->pretend(function ($connection) {
                $connection->getSchemaBuilder()->create('users', function ($table) {
                    $table->id();
                });
            });

            self::assertStringContainsString($expected, $queries[0]['query']);
        }
    }
}
