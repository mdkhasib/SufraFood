<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A position the app sent while its owner was on duty (movement tracking). */
class LocationPing extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['outside' => 'boolean', 'created_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
