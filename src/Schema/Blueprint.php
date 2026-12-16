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

namespace Colopl\TiDB\Schema;

use Illuminate\Database\Schema\Blueprint as BaseBlueprint;
use Illuminate\Support\Fluent;

/**
 * @method ColumnDefinition bigInteger(string $column, bool $autoIncrement = false, bool $unsigned = false)
 * @method ColumnDefinition unsignedBigInteger(string $column, bool $autoIncrement = false)
 */
class Blueprint extends BaseBlueprint
{
    /**
     * @var int
     */
    public $shardRowIdBits;

    /**
     * @var int
     */
    public $preSplitRegions;

    /**
     * Laravel consumes fluent indexes and appends commands such as the
     * AUTO_INCREMENT starting value on every CREATE or ALTER compilation.
     *
     * @return array<mixed>
     */
    public function toSql()
    {
        $columns = $this->columns;
        $commands = $this->commands;

        try {
            $copies = [];
            foreach ($columns as $index => $original) {
                $column = clone $original;
                // MODIFY retains the existing AUTO_RANDOM primary key.
                if ($column['change'] && $column['autoRandom'] && $column['primary']) {
                    unset($column['primary']);
                }

                $this->columns[$index] = $column;
                $copies[spl_object_id($original)] = $column;
            }

            // ALTER also stores these columns as commands. Type compilers can set defaults on them.
            foreach ($commands as $index => $command) {
                $this->commands[$index] = $copies[spl_object_id($command)] ?? $command;
            }

            return parent::toSql();
        } finally {
            $this->columns = $columns;
            $this->commands = $commands;
        }
    }

    /**
     * @param string $column
     * @return ColumnDefinition
     */
    public function id($column = 'id')
    {
        return $this->bigInteger($column)->autoRandom();
    }

    /**
     * @param  string  $type
     * @param  string  $name
     * @param  array<string, mixed>  $parameters
     * @return ColumnDefinition
     */
    public function addColumn($type, $name, array $parameters = [])
    {
        $definition = new ColumnDefinition(
            array_merge(compact('type', 'name'), $parameters)
        );

        $this->addColumnDefinition($definition);

        return $definition;
    }

    /**
     * @deprecated Inline indexes are now compiled by the TiDB grammar.
     * @param callable(Fluent<string, mixed>): void $callback
     * @return void
     */
    public function useAndNullifyIndexCommands(callable $callback)
    {
        foreach ($this->commands as $index => $command) {
            if (in_array($command['name'], ['primary', 'unique', 'index', 'spatialIndex'], true)) {
                $callback($command);
                $command['name'] = 'nothing';
                unset($this->commands[$index]);
            }
        }
    }

    /**
     * @deprecated Retained for compatibility with v2.0.
     * @return array{}
     */
    public function compileNothing()
    {
        return [];
    }

    /**
     * @return void
     */
    public function shardRowIdBits(int $bits)
    {
        $this->shardRowIdBits = $bits;
    }

    /**
     * @return void
     */
    public function preSplitRegions(int $regions)
    {
        $this->preSplitRegions = $regions;
    }
}
