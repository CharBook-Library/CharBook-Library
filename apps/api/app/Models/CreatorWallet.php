<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreatorWallet extends Model
{
    protected $guarded = [];
    protected $casts = [
        'payouts_enabled' => 'boolean',
        'auto_payouts' => 'boolean',
        'earnings_carry_micro' => 'integer',
        'identity_verified_at' => 'datetime',
    ];
    public function user() { return $this->belongsTo(User::class); }
}
