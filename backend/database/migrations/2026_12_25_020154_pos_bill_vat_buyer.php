<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Buyer details for the VAT tax invoice (Mushak-6.3): a company that asks for a VAT challan gives its name, BIN and
 * address. Only adds empty columns; no data is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $t) {
            $t->string('buyer_name')->nullable();
            $t->string('buyer_bin', 30)->nullable();
            $t->string('buyer_address')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $t) {
            $t->dropColumn(['buyer_name', 'buyer_bin', 'buyer_address']);
        });
    }
};
