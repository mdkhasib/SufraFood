<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssetDepreciation extends Model
{
    protected $guarded = [];

    protected $casts = ['amount' => 'float', 'book_value' => 'float'];

    public function asset()
    {
        return $this->belongsTo(Asset::class);
    }
}
