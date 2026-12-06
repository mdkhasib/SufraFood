<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A member's number on a bill means one of two things:
 *  SELF  — the owner / partner / member is eating: they get a discount and the commission;
 *  GUEST — their friends or family are eating: the guests get a (smaller) discount and the member gets the commission.
 * Each has its own discount % and commission %, for all food or per menu category, per member type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commission_rules', function (Blueprint $t) {
            $t->string('applies_to', 8)->default('GUEST')->after('category'); // SELF, GUEST
            $t->decimal('discount_percent', 5, 2)->default(0)->after('percent');
        });
        Schema::table('commission_rules', function (Blueprint $t) {
            $t->dropUnique(['member_type', 'category']);
            $t->unique(['member_type', 'category', 'applies_to']);
        });
        Schema::table('pos_orders', function (Blueprint $t) {
            $t->string('referral_mode', 8)->nullable()->after('referral_phone'); // SELF, GUEST
            $t->decimal('member_discount', 12, 2)->default(0)->after('discount'); // part of "discount" that came from the member rate
        });
    }

    public function down(): void
    {
        Schema::table('pos_orders', fn (Blueprint $t) => $t->dropColumn(['referral_mode', 'member_discount']));
        Schema::table('commission_rules', function (Blueprint $t) {
            $t->dropUnique(['member_type', 'category', 'applies_to']);
            $t->unique(['member_type', 'category']);
        });
        Schema::table('commission_rules', fn (Blueprint $t) => $t->dropColumn(['applies_to', 'discount_percent']));
    }
};
