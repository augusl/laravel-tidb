<?php

namespace Colopl\TiDB\Tests\Query;

use Colopl\TiDB\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GrammarTest extends TestCase
{
    public function testGroupLimitPreviewDoesNotConnectOrConsumeBindings(): void
    {
        $db = new Connection(static function () {
            throw new \LogicException('SQL compilation opened a connection.');
        });
        $query = $db->table('events')->where('id', '>', 3)->orderByRaw('score = ? desc', [1])
            ->offset(1)->groupLimit(2, 'owner_id');
        $bindings = $query->getRawBindings();

        self::assertStringContainsString('row_number() over (partition by `owner_id`', $query->toSql());
        self::assertStringContainsString('score = 1 desc', $query->toRawSql());
        self::assertSame([1, 3], $db->query()->mergeBindings($query)->getBindings());
        self::assertSame($bindings, $query->getRawBindings());
        self::assertNull($query->columns);
        self::assertSame(1, $query->getOffset());
        self::assertStringContainsString('`laravel_row` > 1', $query->toSql());
        self::assertSame([1, 3], $query->getBindings());
        self::assertSame([3], $query->reorder('id')->getBindings());
        self::assertCount(1, $db->pretend(fn () => $query->get()));
    }

    public function testPlainLaravelBuilderBindsWindowParametersBeforeWhere(): void
    {
        $db = new Connection(static fn () => throw new \RuntimeException('Unexpected database connection.'));
        $query = (new Builder($db))->from('events')->where('id', '>', 3)
            ->orderByRaw('score = ? desc', [1])->groupLimit(2, 'owner_id');

        $sql = $query->toRawSql();
        self::assertStringContainsString('score = 1 desc', $sql);
        self::assertStringContainsString('`id` > 3', $sql);
    }

    public function testGroupLimitNeverTrimsRowsFromPdoGroups(): void
    {
        $connection = new class($this->createStub(PDO::class)) extends Connection {
            protected $fetchMode = PDO::FETCH_GROUP | PDO::FETCH_ASSOC;
        };
        $query = $connection->table('scores')->groupLimit(2, 'owner_id');
        $groups = [1 => [['id' => 4], ['id' => 5]], 2 => [['id' => 7], ['id' => 8]]];

        self::assertSame($groups, $query->applyAfterQueryCallbacks(new Collection($groups))->all());
    }

    public static function unsafeCombinations(): array
    {
        return [
            'first' => [fn ($q) => $q->first()],
            'sole' => [fn ($q) => $q->sole()],
            'aggregate' => [fn ($q) => $q->count('reward')],
            'pagination' => [fn ($q) => $q->paginate(2, page: 2)],
            'pagination with supplied total' => [fn ($q) => $q->paginate(2, page: 2, total: 4)],
            'grouped pagination count' => [fn ($q) => $q->groupBy('owner_id')->getCountForPagination()],
            'simple pagination' => [fn ($q) => $q->simplePaginate(2, page: 2)],
            'cursor pagination' => [fn ($q) => $q->cursorPaginate(2, cursor: new Cursor(['id' => 4]))],
            'chunk by ID' => [fn ($q) => $q->chunkById(2, fn () => false)],
            'lazy' => [fn ($q) => $q->lazy(2)->first()],
            'union' => [fn ($q) => $q->unionAll($q->newQuery()->from('other'))->get()],
            'distinct across ranks' => [fn ($q) => $q->distinct()->get(['score'])],
            'update' => [fn ($q) => $q->update(['score' => 9])],
            'delete' => [fn ($q) => $q->delete()],
        ];
    }

    #[DataProvider('unsafeCombinations')]
    public function testUnsafeCombinationsFailBeforeExecution(callable $operation): void
    {
        $db = new Connection(static function () {
            throw new \RuntimeException('Unexpected database connection.');
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('groupLimit()');
        $operation($db->table('events')->orderBy('id')->offset(1)->groupLimit(2, 'owner_id'));
    }
}
