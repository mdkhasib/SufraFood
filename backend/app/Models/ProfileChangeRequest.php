<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProfileChangeRequest extends Model
{
    /** field => label */
    public const FIELDS = ['name' => 'Name', 'name_bn' => 'Name (বাংলা)', 'title' => 'Title', 'title_2' => 'Second title', 'work_phone' => 'Work phone',
        'whatsapp' => 'WhatsApp', 'work_email' => 'Work email', 'blood_group' => 'Blood group', 'portrait' => 'Portrait photo'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function card()
    {
        return $this->belongsTo(IdCard::class, 'id_card_id');
    }
}
