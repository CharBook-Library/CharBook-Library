<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreatorFundShare extends Model
{
    protected $guarded = ['*'];

    protected $casts = [
        'micro_usd' => 'integer',
        'clawed_micro_usd' => 'integer',
    ];
}
