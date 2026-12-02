<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A fixed asset (fridge, oven, AC, generator, furniture, vehicle …) with its barcode label and depreciation. */
class Asset extends Model
{
    protected $guarded = [];

    protected $casts = ['purchase_date' => 'date', 'disposed_at' => 'date', 'cost' => 'float', 'salvage_value' => 'float', 'accumulated' => 'float',
        'disposal_amount' => 'float', 'db_rate' => 'float', 'posted' => 'boolean'];

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function custodian()
    {
        return $this->belongsTo(User::class, 'custodian_id');
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function depreciations()
    {
        return $this->hasMany(AssetDepreciation::class)->orderBy('period');
    }

    public function movements()
    {
        return $this->hasMany(AssetMovement::class)->latest('id');
    }

    public function bookValue(): float
    {
        return round($this->cost - $this->accumulated, 2);
    }
}
