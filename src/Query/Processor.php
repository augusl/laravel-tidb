<?php

namespace Colopl\TiDB\Query;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Processors\MySqlProcessor;

class Processor extends MySqlProcessor
{
    /**
     * @param array<array-key, mixed> $values
     * @return int|string|null
     */
    public function processInsertGetId(Builder $query, $sql, $values, $sequence = null)
    {
        /** @var MySqlConnection $connection */
        $connection = $query->getConnection();
        $connection->insert($sql, $values, $sequence);
        $id = $connection->getLastInsertId();

        // Unsigned AUTO_RANDOM values can exceed PHP_INT_MAX. Keep those as decimal strings.
        return filter_var($id, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $id;
    }
}
