<?php

use Colopl\TiDB\Connection;
use Colopl\TiDB\Schema\Blueprint;
use Colopl\TiDB\Schema\ColumnDefinition;
use function PHPStan\Testing\assertType;

return static function (Blueprint $table, Connection $db): void {
    assertType(ColumnDefinition::class, $table->bigInteger('id')->autoRandom(3));
    assertType(ColumnDefinition::class, $table->unsignedBigInteger('id')->autoRandom(3));
    assertType('int|string|null', $db->table('events')->insertGetId(['name' => 'test']));
    assertType('int|string|null', $db->query()->from('events')->insertGetId(['name' => 'test']));
};
