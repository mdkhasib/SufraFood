<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** ৳ per portion of a pushed product: to the waiter who took the order, and to each role at the branch. */
class ProfitShareRule extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['role_amounts' => 'array', 'active' => 'boolean', 'waiter_amount' => 'float'];
    }

    public function item()
    {
        return $this->belongsTo(Item::class);
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }
}
