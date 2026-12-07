<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ResidentialGenerationBatch extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['source' => 'array', 'resolved_rows' => 'array', 'report' => 'array', 'counts' => 'array', 'dependency_versions' => 'array', 'result' => 'array', 'expires_at' => 'datetime', 'applied_at' => 'datetime'];
}
