<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** "Can we switch shifts on Tuesday?" — colleague agrees, branch manager approves, the rosters are exchanged. */
class ShiftSwap extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'target_date' => 'date',
            'decided_at' => 'datetime',
        ];
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function target()
    {
        return $this->belongsTo(User::class, 'target_id');
    }

    public function manager()
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
