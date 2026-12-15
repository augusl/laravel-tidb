<?php

namespace Colopl\TiDB\Query;

use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use LogicException;

class Grammar extends MySqlGrammar
{
    public function useLegacyGroupLimit(BaseBuilder $query)
    {
        // TiDB's MySQL compatibility version does not describe its window support.
        return false;
    }

    public function compileSelect(BaseBuilder $query)
    {
        if (! $query->groupLimit) {
            return parent::compileSelect($query);
        }

        // Laravel puts LIMIT inside the window, reuses the group offset for
        // paging and skips UNION compilation. These operations need an outer query.
        if ($query->limit !== null || $query->aggregate || $query->unions) {
            throw new LogicException('Use fromSub() on the groupLimit() query before applying first(), a global limit, pagination, an aggregate or a union.');
        }

        // DISTINCT includes laravel_row. It is constant only for a single rank.
        if ($query->distinct && $query->groupLimit['value'] > 1) {
            throw new LogicException('Apply distinct() to the projected columns of a fromSub() query around groupLimit().');
        }

        // Our builder reorders bindings without mutation. A plain Laravel
        // builder relies on the compiler moving them on the original instance.
        return parent::compileSelect($query instanceof Builder ? clone $query : $query);
    }

    /** @param array<string, mixed> $values */
    public function compileUpdate(BaseBuilder $query, array $values)
    {
        if ($query->groupLimit) {
            throw new LogicException('An update would ignore groupLimit(). Select the target keys first.');
        }

        return parent::compileUpdate($query, $values);
    }

    public function compileDelete(BaseBuilder $query)
    {
        if ($query->groupLimit) {
            throw new LogicException('A delete would ignore groupLimit(). Select the target keys first.');
        }

        return parent::compileDelete($query);
    }
}
