<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CoinPackage extends Model
{
    public const RECOMMENDED = [
        ['name' => 'Puñado', 'coins' => 100, 'bonus_coins' => 0, 'price_usd' => '0.99', 'sort' => 1],
        ['name' => 'Bolsa', 'coins' => 200, 'bonus_coins' => 10, 'price_usd' => '1.99', 'sort' => 2],
        ['name' => 'Cofre', 'coins' => 500, 'bonus_coins' => 50, 'price_usd' => '4.99', 'sort' => 3],
        ['name' => 'Baúl', 'coins' => 1000, 'bonus_coins' => 150, 'price_usd' => '9.99', 'sort' => 4],
        ['name' => 'Tesoro', 'coins' => 2000, 'bonus_coins' => 400, 'price_usd' => '19.99', 'sort' => 5],
        ['name' => 'Bóveda', 'coins' => 5000, 'bonus_coins' => 1250, 'price_usd' => '49.99', 'sort' => 6],
    ];

    protected $guarded = [];
    protected $casts = ['is_active' => 'boolean', 'price_usd' => 'decimal:2'];
}
