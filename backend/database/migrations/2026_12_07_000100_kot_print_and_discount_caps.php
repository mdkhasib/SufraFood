<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Printed kitchen tickets (KOT): which bill lines were already printed, so a running table prints only its new items. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pos_order_lines', 'kot_printed_at')) {
            Schema::table('pos_order_lines', function (Blueprint $t) {
                $t->timestamp('kot_printed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pos_order_lines', 'kot_printed_at')) {
            Schema::table('pos_order_lines', fn (Blueprint $t) => $t->dropColumn('kot_printed_at'));
        }
    }
};
