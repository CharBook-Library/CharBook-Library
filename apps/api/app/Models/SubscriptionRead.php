<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionRead extends Model
{
    protected $guarded = ['*'];

    protected $casts = [
        'weight_coins' => 'integer',
    ];
}
