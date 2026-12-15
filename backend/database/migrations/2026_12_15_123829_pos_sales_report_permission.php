<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** POS branch sales report: every role that already sees management reports or the accounts gets it. */
return new class extends Migration
{
    public function up(): void
    {
        $roles = DB::table('role_permissions')->whereIn('permission', ['reports.management', 'acc.view'])->distinct()->pluck('role_id');
        $have = DB::table('role_permissions')->where('permission', 'pos.report')->pluck('role_id')->all();
        foreach ($roles->diff($have) as $id) {
            DB::table('role_permissions')->insert(['role_id' => $id, 'permission' => 'pos.report']);
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', 'pos.report')->delete();
    }
};
