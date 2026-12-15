<?php

namespace Colopl\TiDB\Tests;

use Colopl\TiDB\Connection;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class ProcessorTest extends TestCase
{
    public function testInsertGetIdOnlyConvertsRepresentableIdsToIntegers(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($this->createStub(PDOStatement::class));
        $pdo->method('lastInsertId')->willReturn('42', (string) PHP_INT_MAX, '18446744073709551615');
        $conn = new Connection($pdo);

        self::assertSame(42, $conn->table('users')->insertGetId(['name' => 'a']));
        self::assertSame(PHP_INT_MAX, $conn->table('users')->insertGetId(['name' => 'b']));
        self::assertSame('18446744073709551615', $conn->table('users')->insertGetId(['name' => 'c']));
    }
}
