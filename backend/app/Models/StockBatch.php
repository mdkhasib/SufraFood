<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A cooked / received lot of a product with an expiry date (labels are printed from it). */
class StockBatch extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['produced_at' => 'datetime', 'expires_at' => 'datetime', 'qty' => 'float', 'expiry_alerted' => 'boolean'];
    }

    public function item()
    {
        return $this->belongsTo(Item::class);
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** hours left (negative = expired) */
    public function hoursLeft(): ?int
    {
        return $this->expires_at ? (int) floor(now()->diffInMinutes($this->expires_at, false) / 60) : null;
    }

    public function state(): string
    {
        if ($this->status !== 'ACTIVE') {
            return $this->status;
        }
        $h = $this->hoursLeft();

        return $h === null ? 'OK' : ($h < 0 ? 'EXPIRED' : ($h <= 24 * max(1, (int) \App\Support\Features::setting('expiry.alert_days', 2)) ? 'SOON' : 'OK'));
    }
}
