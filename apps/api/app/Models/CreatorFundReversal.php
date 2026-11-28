<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreatorFundReversal extends Model
{
    protected $guarded = ['*'];

    protected $casts = [
        'reduction_micro_usd' => 'integer',
        'netted_micro_usd' => 'integer',
        'clawed_micro_usd' => 'integer',
        'unmatched_micro_usd' => 'integer',
    ];
}
