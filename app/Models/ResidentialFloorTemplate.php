<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ResidentialFloorTemplate extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['positions' => 'array', 'version' => 'integer'];
}
