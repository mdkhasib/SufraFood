<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A branch can print its own logo on its POS bills (empty = the company logo). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('locations', 'bill_logo')) {
            Schema::table('locations', fn (Blueprint $t) => $t->string('bill_logo')->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('locations', fn (Blueprint $t) => $t->dropColumn('bill_logo'));
    }
};
