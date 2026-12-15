<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sales backup: the main server remembers what it has sent; the backup server keeps what it received. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $t) {
            $t->timestamp('backed_up_at')->nullable()->index();
        });

        Schema::create('backup_sources', function (Blueprint $t) {
            $t->id();
            $t->string('server_id', 64)->unique();
            $t->string('name')->nullable();
            $t->unsignedInteger('main_bills')->default(0);       // what the main server says it has
            $t->decimal('main_total', 16, 2)->default(0);
            $t->timestamp('last_at')->nullable();
            $t->timestamps();
        });

        Schema::create('backup_sales', function (Blueprint $t) {
            $t->id();
            $t->foreignId('backup_source_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('remote_id');
            $t->string('number', 60)->index();
            $t->string('status', 20);
            $t->string('order_type', 20)->nullable();
            $t->string('branch')->nullable();
            $t->string('cashier')->nullable();
            $t->decimal('discount', 14, 2)->default(0);
            $t->decimal('vat', 14, 2)->default(0);
            $t->decimal('total', 14, 2)->default(0);
            $t->timestamp('sold_at')->nullable()->index();
            $t->json('data');                                    // the whole bill, as the main server sent it
            $t->json('earlier')->nullable();                     // what it said before the main server changed it
            $t->timestamps();
            $t->unique(['backup_source_id', 'remote_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_sales');
        Schema::dropIfExists('backup_sources');
        Schema::table('pos_orders', function (Blueprint $t) {
            $t->dropIndex(['backed_up_at']);
            $t->dropColumn('backed_up_at');
        });
    }
};
