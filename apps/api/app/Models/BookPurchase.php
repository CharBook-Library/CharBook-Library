<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookPurchase extends Model
{
    protected $guarded = [];

    protected $casts = [
        'price_coins' => 'integer',
        'coins_premium_spent' => 'integer',
        'coins_reward_spent' => 'integer',
    ];

    public function user() { return $this->belongsTo(User::class); }
    public function book() { return $this->belongsTo(Book::class); }
}
