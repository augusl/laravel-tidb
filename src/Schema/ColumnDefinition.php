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

use Illuminate\Database\Schema\ColumnDefinition as BaseColumnDefinition;
use InvalidArgumentException;

class ColumnDefinition extends BaseColumnDefinition
{
    public function autoRandom(int|bool|null $shard_bits = null): static
    {
        if (is_int($shard_bits) && ($shard_bits < 1 || $shard_bits > 15)) {
            throw new InvalidArgumentException('AUTO_RANDOM shard bits must be between 1 and 15.');
        }

        $this->attributes['autoRandom'] = $shard_bits ?? true;

        return $this;
    }
}
