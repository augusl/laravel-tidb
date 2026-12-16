<?php

namespace Colopl\TiDB\Query;

use Colopl\TiDB\Connection;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use LogicException;
use PDO;

/**
 * @method int|string|null insertGetId(array<mixed> $values, ?string $sequence = null)
 */
class Builder extends BaseBuilder
{
    public function getBindings()
    {
        return $this->groupLimit
            ? array_values(Arr::flatten($this->withWindowBindings()->bindings))
            : parent::getBindings();
    }

    public function mergeBindings(BaseBuilder $query)
    {
        // Laravel merges the raw binding groups without calling getBindings().
        return parent::mergeBindings($query instanceof self ? $query->withWindowBindings() : $query);
    }

    private function withWindowBindings(): self
    {
        if (! $this->groupLimit || ! $this->bindings['order']) {
            return $this;
        }

        // ROW_NUMBER is part of SELECT, before FROM, JOIN and WHERE.
        return $this->cloneWithoutBindings(['order'])
            ->addBinding($this->bindings['order'], 'select');
    }

    public function getCountForPagination($columns = ['*'])
    {
        if ($this->groupLimit) {
            throw new LogicException('Paginate a fromSub() query around groupLimit() to preserve the per-group offset.');
        }

        return parent::getCountForPagination($columns);
    }

    /**
     * Defer get() cleanup to the same hook as cursor(). Laravel would
     * otherwise unset properties on objects returned by PDO::FETCH_FUNC.
     *
     * @param Collection<array-key, mixed> $items
     * @return Collection<array-key, mixed>
     */
    protected function withoutGroupLimitKeys($items)
    {
        return $items;
    }

    public function applyAfterQueryCallbacks($result)
    {
        $first = $this->groupLimit && $result instanceof Collection ? $result->first() : null;
        if (is_object($first) || is_array($first)) {
            $mode = data_get($this, 'fetchUsing.0') ?? data_get($this, 'fetchUsing.mode');
            if (is_int($mode) && ($mode & ~(PDO::FETCH_GROUP | PDO::FETCH_UNIQUE)) === PDO::FETCH_FUNC) {
                return parent::applyAfterQueryCallbacks($result);
            }

            if (is_array($first) && ! $mode && $this->connection instanceof Connection) {
                $mode = $this->connection->getDefaultFetchMode();
            }

            // Only flat numeric rows have a final rank column. FETCH_GROUP contains whole rows.
            $position = is_array($first) && in_array($mode, [
                PDO::FETCH_NUM, PDO::FETCH_BOTH,
                PDO::FETCH_NUM | PDO::FETCH_UNIQUE, PDO::FETCH_BOTH | PDO::FETCH_UNIQUE,
            ], true) ? array_key_last($first) : null;

            $rank = data_get($first, 'LARAVEL_ROW') !== null ? 'LARAVEL_ROW' : 'laravel_row';
            foreach ($result as $key => $row) {
                if (is_object($row)) {
                    unset($row->$rank);
                } elseif (is_array($row) && (isset($row[$rank]) || is_int($position))) {
                    unset($row[$rank]);
                    if (is_int($position)) {
                        unset($row[$position]);
                    }
                    $result[$key] = $row;
                }
            }
        }

        return parent::applyAfterQueryCallbacks($result);
    }
}
