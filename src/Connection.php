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

namespace Colopl\TiDB;

use Colopl\TiDB\Query\Builder;
use Colopl\TiDB\Query\Grammar as QueryGrammar;
use Colopl\TiDB\Query\Processor;
use Colopl\TiDB\Schema\Blueprint;
use Colopl\TiDB\Schema\Grammar as SchemaGrammar;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder as BaseBuilder;

/**
 * @method Builder table(\Closure|BaseBuilder|Expression|\UnitEnum|string $table, ?string $as = null)
 */
class Connection extends MySqlConnection
{
    public function getDriverTitle()
    {
        return 'TiDB';
    }

    /** @return Builder */
    public function query()
    {
        return new Builder($this);
    }

    /** @internal A statement listener can override the connection's fetch mode. */
    public function getDefaultFetchMode(): ?int
    {
        return $this->events?->hasListeners(StatementPrepared::class) ? null : $this->fetchMode;
    }

    protected function getDefaultQueryGrammar()
    {
        return new QueryGrammar($this);
    }

    protected function getDefaultPostProcessor()
    {
        return new Processor;
    }

    public function getSchemaBuilder()
    {
        $builder = parent::getSchemaBuilder();
        $builder->blueprintResolver(
            static fn ($connection, $table, $callback) => new Blueprint($connection, $table, $callback)
        );

        return $builder;
    }

    /**
     * @inheritDoc
     */
    protected function getDefaultSchemaGrammar()
    {
        return new SchemaGrammar($this);
    }
}
