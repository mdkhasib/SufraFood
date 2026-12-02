<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An error the mobile app ran into (camera, face scan, …), sent so the Super Admin can see what happened on the phone. */
class AppError extends Model
{
    protected $guarded = [];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
