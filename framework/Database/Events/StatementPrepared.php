<?php

namespace Arknox\Database\Events;

class StatementPrepared
{
    /**
     * Create a new event instance.
     *
     * @param  \Arknox\Database\Connection  $connection  The database connection instance.
     * @param  \PDOStatement  $statement  The PDO statement.
     */
    public function __construct(
        public $connection,
        public $statement,
    ) {
    }
}
