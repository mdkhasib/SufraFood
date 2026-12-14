<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** What the websites and the cards show about a person, apart from the HR record. */
class UserProfile extends Model
{
    public const GROUPS = ['board' => 'Board', 'management' => 'Management', 'brand_lead' => 'Brand lead'];

    public const BLOOD = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    protected $guarded = [];

    protected $attributes = ['digital_card' => true, 'show_on_website' => false, 'sort' => 0];

    protected function casts(): array
    {
        return ['show_on_website' => 'boolean', 'digital_card' => 'boolean', 'sort' => 'integer'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    /** the profile of a person, made with its web address the first time */
    public static function of(User $u): self
    {
        $p = static::firstOrNew(['user_id' => $u->id]);
        if (! $p->slug) {
            $base = Str::limit(Str::slug($u->name) ?: Str::slug($u->employee_code), 70, '');
            $slug = $base;
            for ($i = 2; static::where('slug', $slug)->exists(); $i++) {
                $slug = $base.'-'.$i;
            }
            $p->slug = $slug;
            $p->save();
        }

        return $p;
    }

    /** +8801XXXXXXXXX from any common way of writing a Bangladeshi mobile number, or null */
    public static function mobile(?string $raw): ?string
    {
        $d = User::normalizePhone((string) $raw);

        return preg_match('/^01[0-9]{9}$/', $d) ? '+88'.$d : null;
    }
}
