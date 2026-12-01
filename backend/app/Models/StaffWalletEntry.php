<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of an employee's wallet: + profit share, − withdrawal. */
class StaffWalletEntry extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'float'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
