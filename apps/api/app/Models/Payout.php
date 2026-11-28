<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payout extends Model
{
    protected $guarded = [];
    protected $casts = [
        'amount_usd' => 'decimal:2',
        'fee_usd' => 'decimal:2',
        'exchange_rate' => 'decimal:6',
        'amount_local' => 'decimal:2',
        'attempt' => 'integer',
        'ledger_debit_id' => 'integer',
        'processed_at' => 'datetime',
    ];
    public function creator() { return $this->belongsTo(User::class, 'creator_id'); }
}
