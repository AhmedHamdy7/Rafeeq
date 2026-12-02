<?php

namespace App\Domains\Shared\Database;

use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Fluent;

final class UlidMySqlSchemaGrammar extends MySqlGrammar
{
    public const int ULID_LENGTH = 26;

    protected function typeChar(Fluent $column)
    {
        if ((int) $column->length === self::ULID_LENGTH && $column->charset === null && $column->collation === null) {
            $column->charset = 'ascii';
            $column->collation = 'ascii_bin';
        }

        return parent::typeChar($column);
    }
}
