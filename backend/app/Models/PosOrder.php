<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PosOrder extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        // a bill that changes after it went to the backup server must go again
        static::updating(function (self $o) {
            if ($o->backed_up_at && $o->isDirty(['status', 'subtotal', 'discount', 'service_charge', 'vat', 'total', 'paid_at', 'void_reason', 'cashier_id'])) {
                $o->backed_up_at = null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'paid_at' => 'datetime', 'backed_up_at' => 'datetime',
            'kot_sent' => 'boolean',
            'shares_paid' => 'boolean', 'commission_paid' => 'boolean',
            'rider_assigned_at' => 'datetime',
            'ready_at' => 'datetime',
            'picked_up_at' => 'datetime',
            'delivered_at' => 'datetime',
            'rider_fee' => 'float',
            'cash_collected' => 'float',
            'subtotal' => 'float',
            'discount' => 'float',
            'service_charge' => 'float',
            'vat' => 'float',
            'total' => 'float',
        ];
    }

    /** staff meal: who ate it and each person's part */
    public function mealShares()
    {
        return $this->hasMany(StaffMealShare::class);
    }

    public function eaterNames(): string
    {
        return $this->mealShares->map(fn ($s) => $s->user?->name)->filter()->implode(', ');
    }

    public function lines()
    {
        return $this->hasMany(PosOrderLine::class);
    }

    public function payments()
    {
        return $this->hasMany(PosPayment::class);
    }

    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function rider()
    {
        return $this->belongsTo(User::class, 'rider_id');
    }

    public function riderAssigner()
    {
        return $this->belongsTo(User::class, 'rider_assigned_by');
    }

    public function isDelivery(): bool
    {
        return $this->order_type === 'DELIVERY' && $this->delivery_status !== null;
    }

    /** Amount the rider must collect from the customer (0 when already paid). */
    public function toCollect(): float
    {
        return $this->status === 'PAID' ? 0.0 : (float) $this->total;
    }

    public function mapsUrl(): ?string
    {
        $q = trim($this->delivery_address.' '.$this->delivery_area);

        return $q ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($q.', Dhaka') : null;
    }

    public function waiter()
    {
        return $this->belongsTo(User::class, 'waiter_id');
    }

    public function table()
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    /** the cashier's own discount (without the member discount) */
    public function manualDiscount(): float
    {
        return round(max(0, (float) $this->discount - (float) $this->member_discount), 2);
    }

    /** the member (owner, partner, vendor, premium) who referred this bill */
    public function referrer()
    {
        return $this->belongsTo(User::class, 'referral_user_id');
    }
}
