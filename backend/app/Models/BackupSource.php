<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A main server that sends its sales here (this installation is its backup server). */
class BackupSource extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['last_at' => 'datetime', 'main_total' => 'float'];
    }

    public function sales()
    {
        return $this->hasMany(BackupSale::class);
    }
}
