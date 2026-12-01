<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An employee asks accounts to pay out (part of) their wallet to bKash / Nagad / bank / cash. */
class WalletWithdrawal extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'float', 'decided_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function moneyAccount()
    {
        return $this->belongsTo(MoneyAccount::class);
    }
}
