<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Referral commission: % of a bill's food (all food, or one menu category) for a member type. */
class CommissionRule extends Model
{
    protected $guarded = [];

    protected $casts = ['percent' => 'float', 'active' => 'boolean'];
}
