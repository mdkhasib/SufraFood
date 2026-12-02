<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fixed assets (register, depreciation, transfers, disposal, barcode labels), commission members (owners, partners,
 * vendors, premium members) with referral commission on POS sales, app error reports, and the new permissions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('account_type', 12)->default('STAFF')->after('status'); // STAFF, MEMBER (sees only wallet + referral sales)
            $t->string('member_type', 30)->nullable()->after('account_type'); // OWNER, PARTNER, VENDOR, PREMIUM … (staff can be owners too)
            $t->index('member_type');
        });
        Schema::table('pos_orders', function (Blueprint $t) {
            $t->foreignId('referral_user_id')->nullable()->after('waiter_id')->constrained('users')->nullOnDelete();
            $t->string('referral_phone', 20)->nullable()->after('referral_user_id');
            $t->boolean('commission_paid')->default(false);
        });
        Schema::create('commission_rules', function (Blueprint $t) {
            $t->id();
            $t->string('member_type', 30);
            $t->string('category')->nullable(); // menu category; null = all food
            $t->decimal('percent', 5, 2)->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['member_type', 'category']);
        });

        Schema::create('assets', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();
            $t->string('name');
            $t->string('category')->nullable();
            $t->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('custodian_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
            $t->string('serial_no')->nullable();
            $t->date('purchase_date');
            $t->decimal('cost', 14, 2);
            $t->decimal('salvage_value', 14, 2)->default(0);
            $t->unsignedInteger('useful_life_months')->default(60);
            $t->string('method', 4)->default('SL'); // SL straight line, DB declining balance
            $t->decimal('db_rate', 5, 2)->nullable(); // % a year for declining balance
            $t->decimal('accumulated', 14, 2)->default(0);
            $t->string('last_period', 7)->nullable(); // YYYY-MM of the last depreciation
            $t->boolean('posted')->default(false); // cost is in the ledger (1500)
            $t->string('status')->default('ACTIVE'); // ACTIVE, REPAIR, DISPOSED, LOST
            $t->date('disposed_at')->nullable();
            $t->decimal('disposal_amount', 14, 2)->nullable();
            $t->string('disposal_note')->nullable();
            $t->string('photo')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['location_id', 'status']);
        });
        Schema::create('asset_depreciations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('asset_id')->constrained()->cascadeOnDelete();
            $t->string('period', 7);
            $t->decimal('amount', 14, 2);
            $t->decimal('book_value', 14, 2);
            $t->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->unique(['asset_id', 'period']);
        });
        Schema::create('asset_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('asset_id')->constrained()->cascadeOnDelete();
            $t->string('type'); // ADD, TRANSFER, CUSTODIAN, REPAIR, BACK, DISPOSE, LOST, CHECK
            $t->foreignId('from_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $t->foreignId('to_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('note')->nullable();
            $t->timestamps();
        });

        Schema::create('app_errors', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('where', 60);
            $t->text('message');
            $t->string('device')->nullable();
            $t->string('app_version', 20)->nullable();
            $t->timestamps();
        });

        // ledger accounts (a fresh install gets them from the chart of accounts)
        foreach ([['1500', 'Fixed Assets', 'ASSET'], ['1590', 'Accumulated Depreciation', 'ASSET'], ['4900', 'Other Income (asset sales)', 'INCOME'],
            ['6610', 'Referral Commission', 'EXPENSE'], ['6700', 'Depreciation', 'EXPENSE']] as [$code, $name, $type]) {
            if (DB::table('accounts')->exists() && ! DB::table('accounts')->where('code', $code)->exists()) {
                DB::table('accounts')->insert(['code' => $code, 'name' => $name, 'type' => $type, 'system' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        // new permissions for the existing roles (as in config/groupops.php)
        $new = ['pos.table_waiters', 'assets.view', 'assets.manage', 'members.manage'];
        foreach (DB::table('roles')->get(['id', 'key']) as $role) {
            $perms = config('groupops.roles')[$role->key][3] ?? null;
            if ($perms === null) {
                continue;
            }
            foreach ($new as $p) {
                if ($perms === '*' || in_array($p, (array) $perms, true)) {
                    DB::table('role_permissions')->updateOrInsert(['role_id' => $role->id, 'permission' => $p]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('permission', ['pos.table_waiters', 'assets.view', 'assets.manage', 'members.manage'])->delete();
        Schema::dropIfExists('app_errors');
        Schema::dropIfExists('asset_movements');
        Schema::dropIfExists('asset_depreciations');
        Schema::dropIfExists('assets');
        Schema::dropIfExists('commission_rules');
        Schema::table('pos_orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('referral_user_id');
            $t->dropColumn(['referral_phone', 'commission_paid']);
        });
        Schema::table('users', function (Blueprint $t) {
            $t->dropIndex(['member_type']);
            $t->dropColumn(['account_type', 'member_type']);
        });
    }
};
