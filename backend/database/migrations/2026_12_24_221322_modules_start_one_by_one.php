<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * POS can start before stock: POS billing no longer needs the stock module.
 * Only POS stock deduction by recipe needs stock (and POS). Changes no switch, no data: only what depends on what.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('features')->where('key', 'pos.core')->update(['depends_on' => json_encode([])]);
        DB::table('features')->where('key', 'pos.recipe_deduction')->update(['depends_on' => json_encode(['pos.core', 'inventory.stock'])]);
    }

    public function down(): void
    {
        DB::table('features')->where('key', 'pos.core')->update(['depends_on' => json_encode(['inventory.stock'])]);
        DB::table('features')->where('key', 'pos.recipe_deduction')->update(['depends_on' => json_encode(['pos.core'])]);
    }
};
