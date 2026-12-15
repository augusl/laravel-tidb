<?php

namespace Colopl\TiDB\Tests\Schema;

use Colopl\TiDB\Schema\Blueprint;
use Colopl\TiDB\TiDBServiceProvider;
use Orchestra\Testbench\TestCase;

class GrammarTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [TiDBServiceProvider::class];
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
