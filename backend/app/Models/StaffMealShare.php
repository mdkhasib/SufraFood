<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One person's part of a staff meal. */
class StaffMealShare extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'float'];
    }

    public function order()
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
