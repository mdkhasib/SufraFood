<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Several staff can share one meal: each person's part is what comes out of their daily allowance. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('staff_meal_shares')) {
            Schema::create('staff_meal_shares', function (Blueprint $t) {
                $t->id();
                $t->foreignId('pos_order_id')->constrained('pos_orders')->cascadeOnDelete();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->decimal('amount', 10, 2);
                $t->unique(['pos_order_id', 'user_id']);
                $t->index('user_id');
            });
        }
        // meals already taken belonged to one person each (pos_orders.staff_user_id, not used from now on)
        foreach (DB::table('pos_orders')->whereNotNull('staff_user_id')->get(['id', 'staff_user_id', 'subtotal']) as $o) {
            DB::table('staff_meal_shares')->insertOrIgnore(['pos_order_id' => $o->id, 'user_id' => $o->staff_user_id, 'amount' => $o->subtotal]);
        }
        // the printed menu spells this one with ষ
        DB::table('items')->where('code', 'KK-301')->where('name_bn', 'মুরগির রোস্ট')->update(['name_bn' => 'মুরগির রোষ্ট']);
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_meal_shares');
    }
};
