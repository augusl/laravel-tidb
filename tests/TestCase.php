<?php
/**
 * Copyright 2021 Colopl Inc. All Rights Reserved.
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

namespace Colopl\TiDB\Tests;

use Colopl\TiDB\Connection;
use Colopl\TiDB\Schema\Blueprint;
use Colopl\TiDB\TiDBServiceProvider;
use Illuminate\Database\Connectors\MySqlConnector;
use PDOException;

class TestCase extends \Orchestra\Testbench\TestCase
{
    protected static $databasePrepared = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (static::$databasePrepared) {
            return;
        }

        $config = config('database.connections.main');
        $database = $config['database'];
        $config['database'] = null;

        // Compose starts TiDB before the test container, but the SQL port may not be ready.
        $pdo = retry(
            30,
            static fn () => (new MySqlConnector)->connect($config),
            1000,
            static fn ($e) => $e instanceof PDOException && in_array($e->getCode(), [2002, 2003], true)
        );
        $pdo->exec('CREATE DATABASE '.$database);
        register_shutdown_function(static function () use ($pdo, $database) {
            $pdo->exec('DROP DATABASE '.$database);
        });

        $this->getConnection()->getSchemaBuilder()->create('User', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        static::$databasePrepared = true;
    }

    protected function tearDown(): void
    {
        $this->cleanupDatabaseRecords();
        parent::tearDown();
    }

    protected function cleanupDatabaseRecords()
    {
        /** @var Connection $conn */
        foreach ($this->app['db']->getConnections() as $conn) {
            $schema = $conn->getSchemaBuilder();
            $schema->withoutForeignKeyConstraints(function () use ($conn, $schema) {
                foreach ($schema->getTables($conn->getDatabaseName()) as $table) {
                    $conn->table($table['name'])->delete();
                }
            });
        }
    }

    protected function getPackageProviders($app)
    {
        return [TiDBServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        $dbConfig = require __DIR__ . '/config.php';
        $app['config']->set('database', $dbConfig);
    }
}
