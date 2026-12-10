<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Staff meals: a daily food allowance per role, and kitchen orders that are not sales. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'meal_allowance')) {
            Schema::table('roles', fn (Blueprint $t) => $t->decimal('meal_allowance', 10, 2)->nullable()); // null = company default, 0 = no staff meal
        }
        if (! Schema::hasColumn('pos_orders', 'staff_user_id')) {
            Schema::table('pos_orders', function (Blueprint $t) {
                $t->foreignId('staff_user_id')->nullable()->constrained('users')->nullOnDelete(); // who ate (status STAFF)
                $t->index(['staff_user_id', 'created_at']);
            });
        }
        if (Schema::hasTable('accounts') && DB::table('accounts')->exists() && ! DB::table('accounts')->where('code', '6620')->exists()) {
            DB::table('accounts')->insert(['code' => '6620', 'name' => 'Staff Meals', 'type' => 'EXPENSE', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $t) {
            $t->dropIndex(['staff_user_id', 'created_at']);
            $t->dropConstrainedForeignId('staff_user_id');
        });
        Schema::table('roles', fn (Blueprint $t) => $t->dropColumn('meal_allowance'));
    }
};
