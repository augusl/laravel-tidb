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

namespace Colopl\TiDB\Tests\Schema;

use Colopl\TiDB\Schema\Blueprint;
use Colopl\TiDB\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint as FrameworkBlueprint;
use InvalidArgumentException;

class BlueprintTest extends TestCase
{
    protected function tearDown(): void
    {
        $conn = $this->getConnection();
        $conn->getSchemaBuilder()->dropIfExists('Test');

        parent::tearDown();
    }

    public function testAddColumn()
    {
        $conn = $this->getConnection();
        $schema = $conn->getSchemaBuilder();

        $schema->create('Test', function(Blueprint $table) {
            $table->id();
        });

        $schema->table('Test', function(Blueprint $table) {
            $table->string('str', 5);
            $table->integer('num');
        });

        $columnInfos = $conn->select('SHOW COLUMNS FROM Test');
        $columns = array_map(static fn($col) => $col->Field, $columnInfos);

        self::assertContains('str', $columns);
        self::assertContains('num', $columns);
    }

    public function testDropColumn()
    {
        $conn = $this->getConnection();
        $schema = $conn->getSchemaBuilder();

        $schema->create('Test', function(Blueprint $table) {
            $table->id();
            $table->string('str', 5);
            $table->integer('num');
        });

        $schema->table('Test', function(Blueprint $table) {
            $table->dropColumn('str', 'num');
        });

        $columnInfos = $conn->select('SHOW COLUMNS FROM Test');
        $columns = array_map(static fn($col) => $col->Field, $columnInfos);

        self::assertNotContains('str', $columns);
        self::assertNotContains('num', $columns);
    }

    public function testCreateTableWithIndex()
    {
        $conn = $this->getConnection();
        $schema = $conn->getSchemaBuilder();

        $schema->create('Test', function(Blueprint $table) {
            $table->bigInteger('id')->primary();
            $table->string('str1', 5);
            $table->string('str2', 5);

            $table->unique(['str1', 'str2']);
        });

        $indexInfos = $conn->select('SHOW INDEX FROM Test');

        self::assertEquals('Test', $indexInfos[0]->Table);
        self::assertEquals('PRIMARY', $indexInfos[0]->Key_name);
        self::assertEquals('id', $indexInfos[0]->Column_name);
        self::assertEquals('Test', $indexInfos[1]->Table);
        self::assertEquals('test_str1_str2_unique', $indexInfos[1]->Key_name);
        self::assertEquals('str1', $indexInfos[1]->Column_name);
        self::assertEquals('0', $indexInfos[1]->Non_unique);
        self::assertEquals('Test', $indexInfos[2]->Table);
        self::assertEquals('test_str1_str2_unique', $indexInfos[2]->Key_name);
        self::assertEquals('str2', $indexInfos[2]->Column_name);
        self::assertEquals('0', $indexInfos[2]->Non_unique);
    }

    public function testAutoRandomWithExplicitShardBits(): void
    {
        $conn = $this->getConnection();
        $conn->getSchemaBuilder()->create('Test', function (Blueprint $table) {
            $table->bigInteger('event_id')->autoRandom(3);
            $table->string('name');
        });

        $ddl = $conn->selectOne('SHOW CREATE TABLE Test')->{'Create Table'};
        self::assertStringContainsString('AUTO_RANDOM(3)', $ddl);

        $id = $conn->table('Test')->insertGetId(['name' => 'event']);
        self::assertSame('event', $conn->table('Test')->where('event_id', $id)->value('name'));
    }

    public function testRenamePreservesAutoRandomAndExistingRows(): void
    {
        $conn = $this->getConnection();
        $schema = $conn->getSchemaBuilder();
        $schema->create('Test', function (Blueprint $table) {
            $table->bigInteger('id')->autoRandom(3);
            $table->integer('seq');
        });
        $id = $conn->table('Test')->insertGetId(['seq' => 1]);

        $schema->table('Test', fn ($table) => $table->renameColumn('id', 'event_id'));

        self::assertSame($id, $conn->table('Test')->value('event_id'));
        self::assertStringContainsString('AUTO_RANDOM(3)', $conn->selectOne('SHOW CREATE TABLE Test')->{'Create Table'});
    }

    public function testChangeAutoRandomColumnKeepsThePrimaryKeyAndReordersTheColumn(): void
    {
        $conn = $this->getConnection();
        $schema = $conn->getSchemaBuilder();
        $schema->create('Test', function (Blueprint $table) {
            $table->id()->primary();
            $table->integer('seq');
        });
        $id = $conn->table('Test')->insertGetId(['seq' => 1]);

        $schema->table('Test', function (Blueprint $table) {
            $table->id()->primary()->comment('changed')->after('seq')->change();
        });

        $columns = $conn->select('SHOW FULL COLUMNS FROM Test');
        self::assertSame(['seq', 'id'], array_column($columns, 'Field'));
        self::assertSame('PRI', $columns[1]->Key);
        self::assertSame('changed', $columns[1]->Comment);
        self::assertStringContainsString('AUTO_RANDOM', $conn->selectOne('SHOW CREATE TABLE Test')->{'Create Table'});
        self::assertSame($id, $conn->table('Test')->value('id'));
    }

    public function testAutoRandomPreservesCompositePrimaryKey(): void
    {
        $conn = $this->getConnection();
        $conn->getSchemaBuilder()->create('Test', function (Blueprint $table) {
            $table->bigInteger('id')->autoRandom(null);
            $table->integer('tenant');
            $table->primary(['id', 'tenant']);
        });

        self::assertSame(['id', 'tenant'], array_column($conn->select('SHOW INDEX FROM Test'), 'Column_name'));
        self::assertStringContainsString('AUTO_RANDOM', $conn->selectOne('SHOW CREATE TABLE Test')->{'Create Table'});
    }

    public function testSignedForeignIdEnforcesReferencesToAutoRandomId(): void
    {
        $conn = $this->getConnection();
        $schema = $conn->getSchemaBuilder();
        $schema->create('Test', function (Blueprint $table) {
            $table->foreignId('user_id')->unsigned(false)->constrained('User');
        });

        self::assertCount(1, $schema->getForeignKeys('Test'));
        $id = $conn->table('User')->insertGetId(['name' => 'valid']);
        self::assertTrue($conn->table('Test')->insert(['user_id' => $id]));

        try {
            $conn->table('Test')->insert(['user_id' => -1]);
            self::fail('TiDB accepted an orphaned foreign key.');
        } catch (QueryException $exception) {
            self::assertSame(1452, $exception->errorInfo[1]);
        }
    }

    public function testIncompatibleForeignKeyDoesNotLeaveAnUnconstrainedTable(): void
    {
        $schema = $this->getConnection()->getSchemaBuilder();
        try {
            $schema->create('Test', function (Blueprint $table) {
                $table->foreignId('user_id')->constrained('User');
            });
            self::fail('TiDB accepted an unsigned reference to a signed parent.');
        } catch (QueryException $exception) {
            self::assertSame(3780, $exception->errorInfo[1]);
        }

        self::assertFalse($schema->hasTable('Test'));
    }

    public function testUnsignedForeignIdStillReferencesUnsignedParent(): void
    {
        $conn = $this->getConnection();
        $conn->getSchemaBuilder()->create('Test', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('parent_id')->nullable()->constrained('Test')->nullOnDelete();
        });

        $parent = $conn->table('Test')->insertGetId(['parent_id' => null]);
        $child = $conn->table('Test')->insertGetId(['parent_id' => $parent]);
        self::assertSame($parent, $conn->table('Test')->where('id', $child)->value('parent_id'));
        $conn->table('Test')->where('id', $parent)->delete();
        self::assertSame([null], $conn->table('Test')->pluck('parent_id')->all());
    }

    public function testCreateRejectsAlterOnlyOptionsBeforeExecutingAnyDdl(): void
    {
        $schema = $this->getConnection()->getSchemaBuilder();
        foreach (['lock', 'inplace'] as $option) {
            try {
                $schema->create('Test', function (Blueprint $table) use ($option) {
                    $key = $table->foreignId('user_id')->unsigned(false)->constrained('User');
                    $option === 'lock' ? $key->lock('none') : $key->inplace();
                });
                self::fail("CREATE TABLE accepted $option.");
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString($option, $exception->getMessage());
            }

            self::assertFalse($schema->hasTable('Test'));
        }
    }

    public function testDuplicateExplicitPrimaryKeysFailBeforeCreate(): void
    {
        $schema = $this->getConnection()->getSchemaBuilder();
        try {
            $schema->create('Test', function (Blueprint $table) {
                $table->id()->primary();
                $table->primary('id');
            });
            self::fail('Duplicate primary keys should fail before executing DDL.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('primary key', $exception->getMessage());
        }

        self::assertFalse($schema->hasTable('Test'));
    }

    public function testCustomBlueprintPreviewPreservesIndexesAndEnforcedForeignKeys(): void
    {
        $db = $this->getConnection();
        $schema = $db->getSchemaBuilder();
        $schema->blueprintResolver(
            static fn ($connection, $table, $callback) => new FrameworkBlueprint($connection, $table, $callback)
        );

        $db->enableQueryLog();
        $schema->create('Test', function (FrameworkBlueprint $table) use (&$preview) {
            $table->integer('id')->primary();
            $table->bigInteger('owner_id')->unique();
            $table->foreign('owner_id')->references('id')->on('User');
            $preview = $table->toSql();
        });

        self::assertCount(1, $preview);
        self::assertSame($preview, array_column($db->getQueryLog(), 'query'));
        self::assertTrue($schema->hasIndex('Test', ['owner_id'], 'unique'));
        self::assertCount(1, $schema->getForeignKeys('Test'));

        try {
            $db->table('Test')->insert(['id' => 1, 'owner_id' => -1]);
            self::fail('Previewing a custom blueprint must not disable its foreign keys.');
        } catch (QueryException $exception) {
            self::assertSame(1452, $exception->errorInfo[1]);
        }
    }

    public function testCustomBlueprintIgnoresSkippedPrimaryKeyEvenAfterPreview(): void
    {
        $schema = $this->getConnection()->getSchemaBuilder();
        $schema->blueprintResolver(
            static fn ($connection, $table, $callback) => new FrameworkBlueprint($connection, $table, $callback)
        );
        $schema->create('Test', function (FrameworkBlueprint $table) {
            $table->integer('id');
            $table->integer('other');
            $primary = $table->primary('id');
            self::assertStringContainsString('primary key (`id`)', $table->toSql()[0]);
            $primary->shouldBeSkipped();
            self::assertStringNotContainsString('primary key', $table->toSql()[0]);
            $table->primary('other');
            self::assertSame($table->toSql(), $table->toSql());
        });

        self::assertTrue($schema->hasIndex('Test', ['other'], 'primary'));
        self::assertFalse($schema->hasIndex('Test', ['id'], 'primary'));
    }
}
