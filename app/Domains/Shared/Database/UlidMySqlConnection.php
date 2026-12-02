<?php

namespace App\Domains\Shared\Database;

use Illuminate\Database\MySqlConnection;

final class UlidMySqlConnection extends MySqlConnection
{
    protected function getDefaultSchemaGrammar()
    {
        return new UlidMySqlSchemaGrammar($this);
    }
}
