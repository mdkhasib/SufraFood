<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Brand extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'sort' => 'integer'];
    }

    public function branches()
    {
        return $this->hasMany(Location::class)->where('type', 'BRANCH')->where('active', true);
    }

    /** the uploaded logo, else the built-in one cut from the company pad */
    public function logoFile(): ?string
    {
        if ($this->logo && Storage::disk('public')->exists($this->logo)) {
            return Storage::disk('public')->path($this->logo);
        }
        $f = public_path('img/brands/'.$this->slug.'.png');

        return is_file($f) ? $f : null;
    }

    public function logoUrl(): ?string
    {
        if ($this->logo && Storage::disk('public')->exists($this->logo)) {
            return url('storage/'.$this->logo);
        }

        return $this->logoFile() ? url('img/brands/'.$this->slug.'.png') : null;
    }

    /** what the API sends inside a branch or a person */
    public function ref(): array
    {
        return ['slug' => $this->slug, 'name' => $this->name, 'name_bn' => $this->name_bn];
    }
}
