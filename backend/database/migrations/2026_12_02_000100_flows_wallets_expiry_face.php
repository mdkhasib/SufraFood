<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * December upgrade:
 *  - approval flow designer: named flows per request type / category, step kinds (approve, advance payment),
 *    conditions, and a closing step (requester / role / person / location head) — plus custom request categories
 *  - requisitions: advance payment to a shop, closing step, warehouse hub (branch → warehouse → central kitchen → branch)
 *  - expiry: items with a shelf life, batches with production / expiry dates, printable labels
 *  - waiter app orders: who took the order, cashier sends the KOT
 *  - profit share on pushed products, staff wallets, withdrawals to bKash / Nagad / bank
 *  - recurring tasks for teams / roles / all branches, every N months; shift swap approvals
 *  - face attendance (enrolled profile photo, kiosk) and per-role attendance methods
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------- approval flows ----------
        Schema::create('request_categories', function (Blueprint $t) {
            $t->id();
            $t->string('base_type'); // FOOD_ORDER, RAW_MATERIAL, SUPPLIES, EQUIPMENT, REPAIR, PURCHASE, TRANSFER
            $t->string('name');
            $t->string('name_bn')->nullable();
            $t->boolean('allow_advance')->default(false);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::table('approval_rules', function (Blueprint $t) {
            $t->string('name')->nullable()->after('id');
            $t->foreignId('category_id')->nullable()->after('request_type')->constrained('request_categories')->nullOnDelete();
            $t->string('close_by')->nullable()->after('sla_minutes'); // null = closes by itself; requester, role, user, location_manager, fulfiller
            $t->string('close_value')->nullable()->after('close_by');
            $t->boolean('active')->default(true)->after('close_value');
        });
        Schema::table('approval_steps', function (Blueprint $t) {
            $t->string('kind')->default('APPROVE')->after('level'); // APPROVE, ADVANCE
            $t->string('label')->nullable()->after('kind');
        });

        // ---------- requisitions: advance, closing, category ----------
        Schema::table('requisitions', function (Blueprint $t) {
            $t->foreignId('category_id')->nullable()->after('type')->constrained('request_categories')->nullOnDelete();
            $t->decimal('advance_amount', 12, 2)->nullable(); // asked for (e.g. repair shop wants an advance)
            $t->string('advance_note')->nullable();
            $t->decimal('advance_paid', 12, 2)->nullable();
            $t->timestamp('advance_paid_at')->nullable();
            $t->foreignId('advance_paid_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('advance_money_account_id')->nullable()->constrained('money_accounts')->nullOnDelete();
            $t->string('advance_ref')->nullable();
            $t->string('close_by')->nullable(); // copied from the flow when it starts
            $t->string('close_value')->nullable();
            $t->decimal('final_amount', 12, 2)->nullable();
            $t->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('closed_at')->nullable();
            $t->string('close_note')->nullable();
        });

        // ---------- expiry ----------
        Schema::table('items', function (Blueprint $t) {
            $t->boolean('has_expiry')->default(false);
            $t->unsignedInteger('shelf_life_hours')->nullable(); // e.g. 24 for cooked food, 4320 for 6 months
        });
        Schema::create('stock_batches', function (Blueprint $t) {
            $t->id();
            $t->string('batch_no')->unique();
            $t->foreignId('location_id')->constrained()->cascadeOnDelete();
            $t->foreignId('item_id')->constrained()->cascadeOnDelete();
            $t->decimal('qty', 14, 3)->default(0);
            $t->dateTime('produced_at');
            $t->dateTime('expires_at')->nullable();
            $t->string('source')->default('LABEL'); // LABEL, PRODUCTION, PURCHASE
            $t->string('ref_type')->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->string('status')->default('ACTIVE'); // ACTIVE, FINISHED, DISCARDED
            $t->boolean('expiry_alerted')->default(false);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['location_id', 'status', 'expires_at']);
        });

        // ---------- waiter orders, profit share, wallets ----------
        Schema::table('pos_orders', function (Blueprint $t) {
            $t->foreignId('waiter_id')->nullable()->after('cashier_id')->constrained('users')->nullOnDelete(); // who took the order
            $t->boolean('kot_sent')->default(true)->after('status'); // waiter-app orders wait for the cashier to send the KOT
            $t->boolean('shares_paid')->default(false);
        });
        Schema::create('profit_share_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained()->cascadeOnDelete(); // a sale (menu) item being pushed
            $t->foreignId('location_id')->nullable()->constrained()->nullOnDelete(); // null = every branch
            $t->decimal('waiter_amount', 10, 2)->default(0); // ৳ per portion to whoever took the order
            $t->json('role_amounts')->nullable(); // {role_key: ৳ per portion to each person of that role on duty}
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('staff_wallet_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->decimal('amount', 12, 2); // + earned, − withdrawn
            $t->string('type'); // SHARE, WITHDRAWAL, REVERSAL, ADJUSTMENT
            $t->string('ref_type')->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->string('note')->nullable();
            $t->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->index(['user_id', 'created_at']);
        });
        Schema::create('wallet_withdrawals', function (Blueprint $t) {
            $t->id();
            $t->string('number')->unique();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->decimal('amount', 12, 2);
            $t->string('method'); // BKASH, NAGAD, BANK, CASH
            $t->string('account_no')->nullable();
            $t->string('status')->default('PENDING'); // PENDING, PAID, REJECTED, CANCELLED
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->foreignId('money_account_id')->nullable()->constrained('money_accounts')->nullOnDelete();
            $t->string('reference')->nullable(); // TrxID of the payout
            $t->string('note')->nullable();
            $t->timestamps();
        });

        // ---------- people: payout accounts, face ----------
        Schema::table('users', function (Blueprint $t) {
            $t->string('payout_bkash', 20)->nullable();
            $t->string('payout_nagad', 20)->nullable();
            $t->string('payout_bank')->nullable();
            $t->string('photo')->nullable(); // enrolled face photo
            $t->json('face_signature')->nullable(); // face measurements from the enrolment photo
            $t->string('face_status')->default('NONE'); // NONE, PENDING, VERIFIED, REJECTED
            $t->foreignId('face_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('face_verified_at')->nullable();
        });
        Schema::table('attendances', function (Blueprint $t) {
            $t->string('in_photo')->nullable();
            $t->decimal('face_score', 5, 3)->nullable();
            $t->foreignId('kiosk_user_id')->nullable()->constrained('users')->nullOnDelete(); // whose phone took the face attendance
        });

        // ---------- recurring tasks: teams, roles, every N months ----------
        Schema::table('task_templates', function (Blueprint $t) {
            $t->foreignId('team_id')->nullable()->after('team_lead_id')->constrained('teams')->nullOnDelete();
            $t->string('role_key')->nullable()->after('team_id'); // every person with this role (at the location, or every branch)
            $t->string('assign_mode')->default('PERSON')->after('role_key'); // PERSON, TEAM_LEAD, TEAM_ONE, TEAM_ALL, ROLE
            $t->string('scope')->default('LOCATION')->after('assign_mode'); // LOCATION, ALL_BRANCHES
            $t->unsignedInteger('every_months')->nullable()->after('weekdays'); // MONTHLY: every 1, 3, 6 … months
            $t->unsignedTinyInteger('day_of_month')->nullable()->after('every_months');
            $t->date('start_date')->nullable()->after('day_of_month');
            $t->string('due_times')->nullable()->after('due_time'); // extra times the same day, e.g. "22:00"
        });
        Schema::table('task_templates', function (Blueprint $t) {
            $t->foreignId('location_id')->nullable()->change();
        });

        // ---------- shift swaps ----------
        Schema::table('shift_swaps', function (Blueprint $t) {
            $t->date('target_date')->nullable()->after('date'); // swap days with the colleague's shift on another day (same day if empty)
            $t->foreignId('manager_id')->nullable()->after('target_id')->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note')->nullable();
        });
        Schema::table('rosters', function (Blueprint $t) {
            $t->boolean('boss_notified')->default(false)->after('no_show_notified');
        });

        // new ledger accounts
        foreach ([['1310', 'Supplier Advances', 'ASSET'], ['2400', 'Staff Wallets (profit share)', 'LIABILITY'], ['6600', 'Staff Profit Share', 'EXPENSE']] as [$code, $name, $type]) {
            // only on a live database (a fresh install gets them from the seeder's chart of accounts)
            if (Schema::hasTable('accounts') && DB::table('accounts')->exists() && ! DB::table('accounts')->where('code', $code)->exists()) {
                DB::table('accounts')->insert(['code' => $code, 'name' => $name, 'type' => $type, 'system' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('rosters', fn (Blueprint $t) => $t->dropColumn('boss_notified'));
        Schema::table('shift_swaps', function (Blueprint $t) {
            $t->dropConstrainedForeignId('manager_id');
            $t->dropConstrainedForeignId('decided_by');
            $t->dropColumn(['target_date', 'decided_at', 'decision_note']);
        });
        Schema::table('task_templates', function (Blueprint $t) {
            $t->dropConstrainedForeignId('team_id');
            $t->dropColumn(['role_key', 'assign_mode', 'scope', 'every_months', 'day_of_month', 'start_date', 'due_times']);
        });
        Schema::table('attendances', function (Blueprint $t) {
            $t->dropConstrainedForeignId('kiosk_user_id');
            $t->dropColumn(['in_photo', 'face_score']);
        });
        Schema::table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('face_verified_by');
            $t->dropColumn(['payout_bkash', 'payout_nagad', 'payout_bank', 'photo', 'face_signature', 'face_status', 'face_verified_at']);
        });
        Schema::dropIfExists('wallet_withdrawals');
        Schema::dropIfExists('staff_wallet_entries');
        Schema::dropIfExists('profit_share_rules');
        Schema::table('pos_orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('waiter_id');
            $t->dropColumn(['kot_sent', 'shares_paid']);
        });
        Schema::dropIfExists('stock_batches');
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn(['has_expiry', 'shelf_life_hours']));
        Schema::table('requisitions', function (Blueprint $t) {
            foreach (['category_id', 'advance_paid_by', 'advance_money_account_id', 'closed_by'] as $fk) {
                $t->dropConstrainedForeignId($fk);
            }
            $t->dropColumn(['advance_amount', 'advance_note', 'advance_paid', 'advance_paid_at', 'advance_ref', 'close_by', 'close_value', 'final_amount', 'closed_at', 'close_note']);
        });
        Schema::table('approval_steps', fn (Blueprint $t) => $t->dropColumn(['kind', 'label']));
        Schema::table('approval_rules', function (Blueprint $t) {
            $t->dropConstrainedForeignId('category_id');
            $t->dropColumn(['name', 'close_by', 'close_value', 'active']);
        });
        Schema::dropIfExists('request_categories');
    }
};
