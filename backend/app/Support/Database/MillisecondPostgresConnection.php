<?php

namespace App\Support\Database;

use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Grammars\PostgresGrammar;

/**
 * Binds date values with milliseconds and a UTC offset. The default grammar truncates bindings to
 * whole seconds, which breaks comparisons between provider timestamps in the same second.
 */
class MillisecondPostgresConnection extends PostgresConnection
{
    protected function getDefaultQueryGrammar(): PostgresGrammar
    {
        return new class($this) extends PostgresGrammar
        {
            public function getDateFormat(): string
            {
                return 'Y-m-d H:i:s.vP';
            }
        };
    }
}
