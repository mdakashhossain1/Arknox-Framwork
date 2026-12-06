<?php

namespace Arknox\Database\Concerns;

use Arknox\Support\Collection;

trait ExplainsQueries
{
    /**
     * Explains the query.
     *
     * @return \Arknox\Support\Collection
     */
    public function explain()
    {
        $sql = $this->toSql();

        $bindings = $this->getBindings();

        $explanation = $this->getConnection()->select('EXPLAIN '.$sql, $bindings);

        return new Collection($explanation);
    }
}
