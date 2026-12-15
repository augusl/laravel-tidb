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

use BadMethodCallException;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint as BaseBlueprint;
use Illuminate\Database\Schema\Grammars\Grammar as BaseGrammar;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Arr;
use Illuminate\Support\Fluent;
use InvalidArgumentException;
use Stringable;

class Grammar extends MySqlGrammar
{
    private const INLINE_INDEXES = [
        'index' => 'index',
        'unique' => 'unique index',
        'spatialIndex' => 'spatial index',
    ];

    protected function compileSchemaWhereClause($schema, $column)
    {
        if (! empty($schema)) {
            return parent::compileSchemaWhereClause($schema, $column);
        }

        return "lower($column) not in ('information_schema', 'metrics_schema', 'mysql', 'ndbinfo', 'performance_schema', 'sys')";
    }

    /** @param Fluent<string, mixed> $command */
    public function compileRenameColumn(BaseBlueprint $blueprint, Fluent $command)
    {
        // TiDB 7 reports MySQL 5.7, whose legacy CHANGE path loses AUTO_RANDOM.
        return BaseGrammar::compileRenameColumn($blueprint, $command);
    }

    /** @param Fluent<string, mixed> $column */
    protected function addModifiers($sql, BaseBlueprint $blueprint, Fluent $column)
    {
        // A real foreign key registers a command, never a plain column attribute.
        $attributes = $column->getAttributes();
        if (array_key_exists('constrained', $attributes) || array_key_exists('references', $attributes)) {
            throw new BadMethodCallException(
                'Use foreignId(...)->unsigned(false)->constrained() for a signed BIGINT or declare a separate foreign() constraint.'
            );
        }

        return parent::addModifiers($sql, $blueprint, $column);
    }

    /** @param Fluent<string, mixed> $column */
    protected function modifyIncrement(BaseBlueprint $blueprint, Fluent $column)
    {
        $autoRandom = $column['autoRandom'];

        if (! $autoRandom) {
            return parent::modifyIncrement($blueprint, $column);
        }

        if ($column['type'] !== 'bigInteger' || $column['autoIncrement']) {
            throw new InvalidArgumentException('AUTO_RANDOM requires a BIGINT column without AUTO_INCREMENT.');
        }

        $primary = $column['change'] || $this->hasCommand($blueprint, 'primary') ? '' : ' primary key';
        $bits = is_int($autoRandom) ? "($autoRandom)" : '';

        return $primary.' auto_random'.$bits;
    }

    /** @param Fluent<string, mixed> $command */
    public function compileCreate(BaseBlueprint $blueprint, Fluent $command)
    {
        return $this->compileCreateShards(parent::compileCreate($blueprint, $command), $blueprint);
    }

    /**
     * @param string $sql
     * @param BaseBlueprint $blueprint
     * @return string
     */
    protected function compileCreateShards(string $sql, BaseBlueprint $blueprint)
    {
        if ($blueprint instanceof Blueprint) {
            if ($blueprint->shardRowIdBits) {
                $sql .= " SHARD_ROW_ID_BITS={$blueprint->shardRowIdBits}";
            }

            if ($blueprint->preSplitRegions) {
                $sql .= " PRE_SPLIT_REGIONS={$blueprint->preSplitRegions}";
            }
        }
        return $sql;
    }

    /** @param string $name */
    protected function hasCommand(BaseBlueprint $blueprint, $name): bool
    {
        // Both AUTO_INCREMENT and AUTO_RANDOM infer a primary key when none was declared.
        foreach ($blueprint->getCommands() as $command) {
            if ($command['name'] === $name && ! $command['shouldBeSkipped']) {
                return true;
            }
        }

        return false;
    }

    /** @param Fluent<string, mixed> $command */
    protected function compileCreateTable($blueprint, $command)
    {
        // Laravel marks the first primary command as skipped during compilation.
        // Keep the blueprint untouched so previews and actual DDL use the same keys.
        /** @var string[] $columns */
        $columns = $this->getColumns($blueprint);
        $primary = null;
        $indexes = $foreignKeys = [];

        foreach ($blueprint->getCommands() as $key) {
            $name = $key['name'];
            if ($key['shouldBeSkipped'] || ! is_string($name)
                || ($name !== 'primary' && $name !== 'foreign' && ! isset(self::INLINE_INDEXES[$name]))) {
                continue;
            }

            if ($key['inplace'] || $key['lock']) {
                $option = $key['inplace'] ? 'inplace' : 'lock';
                throw new InvalidArgumentException("$option() requires ALTER TABLE. Add the constraint separately with Schema::table().");
            }

            if ($name === 'primary') {
                if ($primary !== null) {
                    throw new InvalidArgumentException('Declare only one primary key when creating a table.');
                }
                $primary = $this->inlineIndex($key, 'primary key');
            } elseif ($name === 'foreign') {
                $foreignKeys[] = $this->inlineForeignKey($key);
            } else {
                $indexes[] = $this->inlineIndex($key, self::INLINE_INDEXES[$name]);
            }
        }

        if ($primary !== null) {
            $columns[] = $primary;
        } elseif (count(array_filter(
            $blueprint->getColumns(),
            static fn ($column) => $column['autoRandom'] || $column['autoIncrement']
        )) > 1) {
            throw new InvalidArgumentException('Multiple generated columns would each declare a primary key.');
        }

        return ($blueprint->temporary ? 'create temporary' : 'create').' table '.$this->wrapTable($blueprint)
            .' ('.implode(', ', [...$columns, ...$indexes, ...$foreignKeys]).')';
    }

    /**
     * @param Fluent<string, mixed> $command
     * @return string|null
     */
    public function compilePrimary(BaseBlueprint $blueprint, Fluent $command)
    {
        return $blueprint->creating() ? null : parent::compilePrimary($blueprint, $command);
    }

    /**
     * Suppress only the ALTER statements already included in CREATE. Marking the
     * commands as skipped would lose them on a second compilation of a custom blueprint.
     *
     * @param Fluent<string, mixed> $command
     * @return string|null
     */
    protected function compileKey(BaseBlueprint $blueprint, Fluent $command, $type)
    {
        if ($blueprint->creating() && is_string($command['name']) && isset(self::INLINE_INDEXES[$command['name']])) {
            return null;
        }

        return parent::compileKey($blueprint, $command, $type);
    }

    /**
     * @param Fluent<string, mixed> $command
     * @return string|null
     */
    public function compileForeign(BaseBlueprint $blueprint, Fluent $command)
    {
        if ($blueprint->creating()) {
            return null;
        }

        // Laravel casts references to an array, which would unpack a single Expression.
        $command = clone $command;
        $command['references'] = $this->validateForeignKey($command);

        return parent::compileForeign($blueprint, $command);
    }

    /** @param Fluent<string, mixed> $command */
    private function inlineIndex(Fluent $command, string $type): string
    {
        /** @var array{index: string, algorithm?: ?string, columns: array<string|Expression>} $index */
        $index = $command->getAttributes();

        return $type.($type === 'primary key' ? '' : ' '.$this->wrap($index['index']))
            .(! empty($index['algorithm']) ? ' using '.$index['algorithm'] : '')
            .' ('.$this->columnize($index['columns']).')';
    }

    /**
     * @param Fluent<string, mixed> $command
     * @return array<string|Expression>
     */
    private function validateForeignKey(Fluent $command): array
    {
        /** @var array{index: string, columns: string[], on?: string|Stringable|Expression, references?: string|Expression|array<string|Expression>} $key */
        $key = $command->getAttributes();
        $references = Arr::wrap($key['references'] ?? null);
        $names = [$key['on'] ?? '', ...$key['columns'], ...$references];
        if (! $references || count($references) !== count($key['columns'])
            || array_filter($names, static fn ($name) => ! ($name instanceof Expression) && trim((string) $name) === '')) {
            throw new InvalidArgumentException(
                "Foreign key [{$key['index']}] requires on() and one referenced column per local column."
            );
        }

        return $references;
    }

    /** @param Fluent<string, mixed> $command */
    private function inlineForeignKey(Fluent $command): string
    {
        $references = $this->validateForeignKey($command);
        /** @var array{index: string, columns: string[], on: string|Expression, onDelete?: string, onUpdate?: string} $key */
        $key = $command->getAttributes();

        return 'constraint '.$this->wrap($key['index'])
            .' foreign key ('.$this->columnize($key['columns']).')'
            .' references '.$this->wrapTable($key['on']).' ('.$this->columnize($references).')'
            .(isset($key['onDelete']) ? ' on delete '.$key['onDelete'] : '')
            .(isset($key['onUpdate']) ? ' on update '.$key['onUpdate'] : '');
    }
}
