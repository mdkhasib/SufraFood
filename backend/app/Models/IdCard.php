<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IdCard extends Model
{
    public const TYPES = ['STAFF_ID' => 'Staff ID card', 'VISITING' => 'Visiting card', 'MEMBER' => 'Member card'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['issued_at' => 'date', 'valid_until' => 'date', 'cancelled_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** ACTIVE, EXPIRED or CANCELLED as of now */
    public function state(): string
    {
        if ($this->status !== 'ACTIVE') {
            return 'CANCELLED';
        }

        return $this->valid_until && $this->valid_until->lt(today()) ? 'EXPIRED' : 'ACTIVE';
    }

    /** would a guard be right to accept this card? */
    public function isValid(): bool
    {
        $u = $this->user;

        return $this->state() === 'ACTIVE' && $u && $u->status === 'ACTIVE' && ($this->type !== 'MEMBER' || $u->member_type);
    }
}
