<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One bill received from the main server. Kept apart from this server's own sales, so it never touches stock or accounts. */
class BackupSale extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['data' => 'array', 'earlier' => 'array', 'sold_at' => 'datetime', 'total' => 'float', 'discount' => 'float', 'vat' => 'float'];
    }

    public function source()
    {
        return $this->belongsTo(BackupSource::class, 'backup_source_id');
    }
}
