<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApprovalRule extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'levels' => 'array',
            'active' => 'boolean',
            'min_amount' => 'float',
            'max_amount' => 'float',
        ];
    }

    public function category()
    {
        return $this->belongsTo(RequestCategory::class, 'category_id');
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }
}
