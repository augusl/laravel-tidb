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
use Colopl\TiDB\Connector;
use PHPUnit\Framework\Attributes\TestWith;

class ConnectionTest extends TestCase
{
    public function testConnect()
    {
        $conn = $this->getConnection();
        self::assertInstanceOf(Connection::class, $conn);
        self::assertSame('TiDB', $conn->getDriverTitle());
        self::assertNotEmpty($conn->getName());
        $conn->disconnect();
    }

    public function testDefaultSchemaListExcludesSystemSchemas(): void
    {
        $conn = $this->getConnection();
        $names = array_column($conn->getSchemaBuilder()->getSchemas(), 'name');
        self::assertContains($conn->getDatabaseName(), $names);
        self::assertSame([], array_intersect(
            ['information_schema', 'metrics_schema', 'mysql', 'performance_schema', 'sys'],
            array_map('strtolower', $names)
        ));
    }

    public function testSelectQuery()
    {
        $conn = $this->getConnection();
        self::assertEquals(1, $conn->selectOne('SELECT 1')->{"1"});
    }

    public function testStatementQuery()
    {
        $conn = $this->getConnection();
        self::assertTrue($conn->statement('SELECT 1'));
    }

    public function testNestedTransactions()
    {
        $name = 'tester1';

        $conn = $this->getConnection();
        $conn->beginTransaction();
        $conn->beginTransaction();
        $conn->query()->from('User')->insert(compact('name'));
        $conn->commit();
        $conn->commit();

        $data = $conn->selectOne('SELECT * FROM User');

        self::assertEquals($data->name, $name);
    }

    public function testRollingBackAnInnerTransactionKeepsTheOuterWrite(): void
    {
        $conn = $this->getConnection();
        $conn->beginTransaction();
        $conn->table('User')->insert(['name' => 'outer']);
        $conn->beginTransaction();
        $conn->table('User')->insert(['name' => 'inner']);
        $conn->rollBack();

        self::assertSame(1, $conn->transactionLevel());
        $conn->commit();
        self::assertSame(['outer'], $conn->table('User')->pluck('name')->all());
    }

    public function testReplicaReads()
    {
        $mode = 'leader-and-follower';
        $config = config('database.connections.main');
        $config['database'] = null;
        $config['replica_read'] = $mode;

        $pdo = (new Connector)->connect($config);
        $data = $pdo->query('SELECT @@tidb_replica_read')->fetch(\PDO::FETCH_ASSOC);

        self::assertEquals($data['@@tidb_replica_read'], $mode);
    }

    public function testBlankReplicaReadPreservesTheSessionDefault(): void
    {
        $config = config('database.connections.main');
        $config['database'] = null;
        $readMode = static fn (array $options) => (new Connector)->connect($options)
            ->query('select @@tidb_replica_read')->fetchColumn();
        $default = $readMode($config);

        foreach (['', " \t\n\r\v\f"] as $mode) {
            self::assertSame($default, $readMode($config + ['replica_read' => $mode]));
        }
        self::assertSame('follower', $readMode($config + ['replica_read' => ' follower ']));
    }

    #[TestWith(['random_name'])]
    #[TestWith(['leader!'])]
    #[TestWith(["follower\0"], 'trailing NUL')]
    public function testInvalidReplicaReadIsRejectedByTiDB(string $mode): void
    {
        $config = config('database.connections.main');
        $config['database'] = null;
        $config['replica_read'] = $mode;

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage("1231 Variable 'tidb_replica_read'");
        (new Connector)->connect($config);
    }
}
