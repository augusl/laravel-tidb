<?php

namespace Colopl\TiDB\Tests;

use Colopl\TiDB\Connection;
use Colopl\TiDB\Connector;
use Colopl\TiDB\Schema\Blueprint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Database\MultipleRecordsFoundException;
use Illuminate\Events\Dispatcher;
use PDO;

class GroupLimitTest extends TestCase
{
    private function scores(): Connection
    {
        $db = $this->getConnection();
        $db->getSchemaBuilder()->create('scores', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->integer('owner_id')->nullable();
            $table->integer('score');
            $table->integer('reward')->nullable();
        });

        $rows = [];
        foreach ([null, null, null, 1, 1, 1, 2, 2, 2] as $i => $owner) {
            $rows[] = ['id' => $i + 1, 'owner_id' => $owner, 'score' => $i % 3, 'reward' => $i % 3 === 2 ? 100 : null];
        }
        $db->table('scores')->insert($rows);

        return $db;
    }

    protected function tearDown(): void
    {
        $this->getConnection()->getSchemaBuilder()->dropIfExists('scores');
        parent::tearDown();
    }

    public function testGroupOffsetUsesTheNormalBuilderStateInEitherOrder(): void
    {
        $db = $this->scores();
        $base = $db->table('scores')->select('id')->orderByDesc('id');
        $before = (clone $base)->offset(1)->groupLimit(2, 'owner_id');
        $after = (clone $base)->groupLimit(2, 'owner_id')->offset(1);
        self::assertSame($before->toSql(), $after->toSql());

        $ids = static fn ($q) => $q->get()->pluck('id')->sort()->values()->all();
        self::assertSame([1, 2, 4, 5, 7, 8], $ids($after));
        self::assertSame([2, 3, 5, 6, 8, 9], $ids($before->cloneWithout(['offset'])));
        self::assertSame([2, 3, 5, 6, 8, 9], $ids((clone $before)->offset(0)));
        self::assertSame(8, $before->cloneWithout(['groupLimit'])->value('id'));
        self::assertFalse((clone $after)->offset(3)->exists());

        self::assertSame(['id'], array_keys((array) $before->cursor()->first()));
    }

    public function testGetAndCursorRemoveTheRankBeforeCallingAfterQuery(): void
    {
        $db = $this->scores();
        foreach ([PDO::FETCH_OBJ, PDO::FETCH_ASSOC, PDO::FETCH_NUM, PDO::FETCH_BOTH] as $mode) {
            $connection = new class($db->getPdo(), $mode) extends Connection {
                public function __construct(PDO $pdo, int $mode)
                {
                    parent::__construct($pdo);
                    $this->fetchMode = $mode;
                }
            };
            $columns = array_keys((array) $connection->table('scores')->select('id')->first());
            $query = $connection->table('scores')->select('id')->orderBy('id')->groupLimit(1, 'owner_id')
                ->afterQuery(fn ($rows) => $rows->map(fn ($row) => [
                    'columns' => array_keys((array) $row),
                    'laravel_row' => 'added by callback',
                ]));

            $expected = ['columns' => $columns, 'laravel_row' => 'added by callback'];
            self::assertSame($expected, $query->get()->first());
            self::assertSame($expected, $query->cursor()->first());
        }
    }

    public function testGroupedFetchKeepsAllRowsAndHonoursQueryOverrides(): void
    {
        $connection = new class($this->scores()->getPdo()) extends Connection {
            protected $fetchMode = PDO::FETCH_NUM;
        };
        $connection->setEventDispatcher($events = new Dispatcher);
        $events->listen(StatementPrepared::class, static function (StatementPrepared $event) {
            $event->statement->setFetchMode(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);
        });
        $query = $connection->table('scores')->select('owner_id', 'id')->whereNotNull('owner_id')
            ->orderBy('id')->groupLimit(2, 'owner_id');

        // Some PDO versions only apply FETCH_GROUP when passed directly to fetchAll().
        $rows = $query->get();
        if (array_is_list($rows->first())) {
            $rows = $rows->collapse();
        }
        self::assertSame([4, 5, 7, 8], $rows->pluck('id')->sort()->values()->all());

        if (method_exists($query, 'fetchUsing')) {
            $query->select('id', 'owner_id')->fetchUsing(PDO::FETCH_NUM | PDO::FETCH_UNIQUE);
            self::assertSame([4 => [1], 5 => [1], 7 => [2], 8 => [2]], $query->get()->sortKeys()->all());

            $query->fetchUsing(PDO::FETCH_FUNC, static fn ($id) => (object) ['laravel_row' => $id])
                ->afterQuery(static fn ($rows) => $rows->pluck('laravel_row'));
            self::assertSame([4, 5, 7, 8], $query->get()->sort()->values()->all());
        }
    }

    public function testGroupLimitRespectsUppercaseColumnNames(): void
    {
        $this->scores();
        $pdo = (new Connector)->connect(config('database.connections.main'));
        $pdo->setAttribute(PDO::ATTR_CASE, PDO::CASE_UPPER);
        $query = (new Connection($pdo))->table('scores')->select('id')->orderBy('id')->groupLimit(1, 'owner_id');

        self::assertSame(['ID'], array_keys((array) $query->get()->first()));
        self::assertSame(['ID'], array_keys((array) $query->cursor()->first()));
    }

    public function testOrderingBindingsSurvivePreviewAndReuse(): void
    {
        $db = $this->scores();
        $query = $db->table('scores')->select('id')->where('id', '>', 3)
            ->orderByRaw('score = ? desc', [1])->groupLimit(1, 'owner_id');

        $merged = $db->query()->fromRaw('('.$query->toSql().') as ranked')->mergeBindings($query);
        self::assertSame([5, 8], $merged->orderBy('id')->pluck('id')->all());

        $rows = (clone $query)->selectRaw('? as extra', [0])->get()->sortBy('id')->values();
        self::assertSame([5, 8], $rows->pluck('id')->all());
        self::assertSame([0, 0], $rows->pluck('extra')->all());
        self::assertSame([4, 7], $query->reorder('id')->pluck('id')->sort()->values()->all());
    }

    public function testEagerLimitsAndOffsetsApplyToEachParent(): void
    {
        $this->scores();
        $model = new class extends Model {
            protected $table = 'scores';

            public function children(): HasMany
            {
                return $this->hasMany(self::class, 'owner_id')->orderBy('id');
            }

            public function topChild(): HasMany
            {
                return $this->children()->limit(1);
            }
        };

        $parents = $model->newQuery()->whereIn('id', [1, 2, 3])->orderBy('id')->get();
        foreach ([
            fn ($q) => $q->offset(1)->limit(2),
            fn ($q) => $q->limit(2)->offset(1),
            fn ($q) => $q->take(2)->skip(1),
        ] as $constraint) {
            $parents->load(['children' => $constraint]);
            self::assertSame([[5, 6], [8, 9], []], $parents->map(fn ($p) => $p->children->modelKeys())->all());
        }

        $parents->load(['topChild' => fn ($q) => $q->offset(1)]);
        self::assertSame([[5], [8], []], $parents->map(fn ($p) => $p->topChild->modelKeys())->all());
    }

    public function testSingleRankDistinctDoesNotIncludeThePartitionKey(): void
    {
        $db = $this->scores();
        $ranked = $db->table('scores')->select('score')->orderByDesc('score')->groupLimit(1, 'owner_id');
        self::assertSame([2], (clone $ranked)->distinct()->pluck('score')->all());
        self::assertSame(1, $db->query()->fromSub($ranked, 'ranked')->distinct()->count('score'));
    }

    public function testOuterQueryReadsOnlyRankedRowsAcrossPagesAndChunks(): void
    {
        $db = $this->scores();
        $ranked = $db->table('scores')->select(['id', 'owner_id'])
            ->orderByDesc('id')->groupLimit(2, 'owner_id')->offset(1);
        $rows = $db->query()->fromSub($ranked, 'ranked')->select('id')->orderBy('laravel_row')->orderBy('owner_id');

        self::assertSame([2, 5, 8, 1, 4, 7], $rows->get()->pluck('id')->all());
        self::assertSame(2, (clone $rows)->first()->id);
        self::assertSame(5, (clone $rows)->where('owner_id', 1)->where('laravel_row', 2)->soleValue('id'));
        self::assertNull((clone $rows)->where('owner_id', 99)->value('id'));
        $page = (clone $rows)->paginate(2, page: 2);
        self::assertSame(6, $page->total());
        self::assertSame([8, 1], $page->pluck('id')->all());
        self::assertSame([8, 1], (clone $rows)->simplePaginate(2, page: 2)->pluck('id')->all());
        self::assertSame([1, 2, 4, 5, 7, 8], (clone $rows)->reorder('id')->lazyById(2)->pluck('id')->all());

        $this->expectException(MultipleRecordsFoundException::class);
        $rows->sole();
    }

    public function testDerivedTablesSeparateComputedKeysAndAggregatesFromRanking(): void
    {
        $db = $this->scores();
        $source = $db->table('scores')->select(['id', 'owner_id', 'reward'])->selectRaw('score * ? as score', [-1]);
        $ranked = $db->query()->fromSub($source, 'source')->where('id', '>', 0)
            ->orderBy('SCORE')->orderByRaw('id + ? asc', [4])->groupLimit(1, 'owner_id');
        $result = $db->query()->fromSub($ranked, 'ranked');

        self::assertSame([3, 6, 9], $result->orderBy('id')->pluck('id')->all());
        self::assertEquals(-6, $result->sum('SCORE'));
        self::assertSame(3, $result->count('reward'));
        self::assertSame(1, $result->count($db->raw('distinct reward')));

        $joined = $db->table('scores')->join('scores as peers', 'scores.id', '=', 'peers.id')
            ->select('scores.id as id', 'peers.id as peer_id')
            ->orderBy('scores.id')->orderByRaw('scores.score = ? desc', [1])->groupLimit(1, 'scores.owner_id');
        self::assertSame(3, $db->query()->fromSub($joined, 'ranked')->distinct()->count('id'));
    }

    public function testGroupedLimitsOnReadAndWriteConnections(): void
    {
        $config = config('database.connections.main');
        $reader = (new Connector)->connect($config);
        $writer = (new Connector)->connect($config);
        $db = new Connection($writer, $config['database'], '', $config);
        $db->setReadPdo($reader);
        $this->getConnection()->table('User')->insert([['name' => 'Ada'], ['name' => 'Ben']]);
        $query = $db->table('User')->where('name', 'Ben')
            ->orderByRaw('name = ? desc', ['Ada'])->groupLimit(1, 'name');

        self::assertSame(['Ben'], $query->pluck('name')->all());
        self::assertSame(['Ben'], $db->query()->fromSub($query, 'names')->useWritePdo()->pluck('name')->all());
        self::assertSame(['Ben'], $db->transaction(fn () => $query->pluck('name')->all()));
        self::assertSame(['Ben'], $query->useWritePdo()->pluck('name')->all());
    }

    public function testEagerLoadingLimitsEachParentUsingThePivotKey(): void
    {
        $model = new class extends Model {
            protected $table = 'User';

            public function friends(): BelongsToMany
            {
                return $this->belongsToMany(self::class, 'friends', 'user_id', 'friend_id');
            }
        };

        $db = $this->getConnection();
        $schema = $db->getSchemaBuilder();
        $schema->create('friends', function (Blueprint $table) {
            $table->bigInteger('user_id');
            $table->bigInteger('friend_id');
        });

        try {
            $a = $db->table('User')->insertGetId(['name' => 'Ada']);
            $b = $db->table('User')->insertGetId(['name' => 'Ben']);
            $c = $db->table('User')->insertGetId(['name' => 'Cam']);
            foreach ([[$a, $b], [$a, $c], [$b, $a], [$b, $c]] as [$user, $friend]) {
                $db->table('friends')->insert(['user_id' => $user, 'friend_id' => $friend]);
            }

            $db->enableQueryLog();
            $users = $model->newQuery()->orderBy('name')
                ->with(['friends' => fn ($q) => $q->orderBy('User.name')->limit(1)])
                ->get();
            self::assertCount(2, $db->getQueryLog());
            self::assertStringContainsString('row_number() over', $db->getQueryLog()[1]['query']);
            self::assertSame([['Ben'], ['Ada'], []], $users->map(
                fn ($user) => $user->friends->pluck('name')->all()
            )->all());

            $users->load(['friends' => fn ($q) => $q->orderBy('User.name')->limit(1)->offset(1)]);
            self::assertSame([['Cam'], ['Cam'], []], $users->map(
                fn ($user) => $user->friends->pluck('name')->all()
            )->all());
        } finally {
            $schema->drop('friends');
        }
    }
}
