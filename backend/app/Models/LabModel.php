<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Base model for lab tables: millisecond, timezone-aware timestamps stored in UTC.
 */
abstract class LabModel extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.vP';

    protected $guarded = [];
}
