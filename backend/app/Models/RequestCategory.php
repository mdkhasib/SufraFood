<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A company's own kind of request under a base type, e.g. "AC repair" or "Generator service" under Repair — each can have its own approval flow. */
class RequestCategory extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'allow_advance' => 'boolean'];
    }

    public function label(): string
    {
        return app()->getLocale() === 'bn' && $this->name_bn ? $this->name_bn : $this->name;
    }
}
