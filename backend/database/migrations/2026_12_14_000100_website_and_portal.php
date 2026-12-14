<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What the Sufra Food and KK Catering websites need: brands, web profiles, cards, requests, letters, site keys. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brands', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 60)->unique();
            $t->string('name');
            $t->string('name_bn')->nullable();
            $t->string('logo')->nullable();
            $t->string('color', 7)->nullable();
            $t->string('website')->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::table('locations', fn (Blueprint $t) => $t->foreignId('brand_id')->nullable()->constrained('brands')->nullOnDelete());
        Schema::table('users', fn (Blueprint $t) => $t->boolean('must_change_password')->default(false));
        Schema::create('user_profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('slug', 80)->nullable()->unique();
            $t->string('title_2')->nullable();
            $t->foreignId('brand_id')->nullable()->constrained('brands')->nullOnDelete();
            $t->string('work_phone', 20)->nullable();
            $t->string('whatsapp', 20)->nullable();
            $t->string('work_email')->nullable();
            $t->string('portrait')->nullable();  // private disk, never the face-attendance photo
            $t->string('blood_group', 3)->nullable();
            $t->text('bio')->nullable();
            $t->text('bio_bn')->nullable();
            $t->boolean('show_on_website')->default(false);
            $t->string('web_group', 20)->nullable(); // board, management, brand_lead
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('digital_card')->default(true);
            $t->timestamps();
        });
        Schema::create('id_cards', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('type', 10); // STAFF_ID, VISITING, MEMBER
            $t->string('number', 30);
            $t->string('code', 24)->unique();
            $t->date('issued_at');
            $t->date('valid_until')->nullable();
            $t->string('status', 10)->default('ACTIVE'); // ACTIVE, CANCELLED (expired is worked out from the date)
            $t->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('cancelled_at')->nullable();
            $t->string('cancel_reason')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'status']);
        });
        Schema::create('profile_change_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10); // DETAIL, REPRINT
            $t->string('field', 30)->nullable();
            $t->string('value', 190)->nullable();
            $t->string('file')->nullable();
            $t->foreignId('id_card_id')->nullable()->constrained('id_cards')->nullOnDelete();
            $t->string('request_note', 300)->nullable();
            $t->string('status', 10)->default('PENDING'); // PENDING, APPROVED, REJECTED
            $t->string('note', 300)->nullable(); // HR's answer
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'user_id']);
        });
        Schema::create('letters', function (Blueprint $t) {
            $t->id();
            $t->string('reference', 30)->unique();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('recipient', 500)->nullable();
            $t->string('subject', 190);
            $t->string('language', 2)->default('en');
            $t->timestamps();
        });
        Schema::create('site_clients', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('key_hash', 64)->unique(); // sha256: the key itself is never stored
            $t->string('key_start', 12);
            $t->boolean('portal')->default(false); // may sign people in
            $t->boolean('active')->default(true);
            $t->string('refresh_url')->nullable();
            $t->text('refresh_secret')->nullable(); // encrypted
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });

        // the five brands on the company's cards and pad
        $brands = [
            ['kacchi-khanas', 'Kacchi Khanas', 'কাচ্চি খানাস', '#D62828', null],
            ['deshoj', 'Deshoj', 'দেশজ', '#9A3B1F', null],
            ['kk-catering', 'KK Catering', 'কেকে ক্যাটারিং', '#B34E2D', 'https://kkcateringbd.com'],
            ['biriyani-booth', 'Biriyani Booth', 'বিরিয়ানি বুথ', '#C8922D', null],
            ['dhakai-kabab', 'Dhakai Kabab', 'ঢাকাই কাবাব', '#8C2F1B', null],
        ];
        foreach ($brands as $i => [$slug, $name, $bn, $color, $web]) {
            DB::table('brands')->insert(['slug' => $slug, 'name' => $name, 'name_bn' => $bn, 'color' => $color, 'website' => $web,
                'sort' => ($i + 1) * 10, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        // an existing company: new roles, departments and permissions (a fresh install gets them from the seeder)
        if (DB::table('roles')->exists()) {
            $self = config('groupops.self_permissions');
            foreach (['sales_executive' => 'Sales Executive', 'marketing_executive' => 'Marketing Executive'] as $key => $name) {
                if (! DB::table('roles')->where('key', $key)->exists()) {
                    $id = DB::table('roles')->insertGetId(['key' => $key, 'name' => $name, 'tier' => 'T1', 'scope' => 'SELF', 'created_at' => now(), 'updated_at' => now()]);
                    foreach ($self as $p) {
                        DB::table('role_permissions')->updateOrInsert(['role_id' => $id, 'permission' => $p]);
                    }
                }
            }
            foreach (['Sales' => 'বিক্রয়', 'Marketing' => 'মার্কেটিং'] as $name => $bn) {
                if (! DB::table('departments')->where('name', $name)->exists()) {
                    DB::table('departments')->insert(['name' => $name, 'name_bn' => $bn, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            foreach (DB::table('roles')->get() as $role) {
                $perms = config('groupops.roles')[$role->key][3] ?? null;
                $perms = $perms === '*' ? ['cards.manage', 'letters.create', 'site.publish'] : array_intersect((array) $perms, ['cards.manage', 'letters.create', 'site.publish']);
                foreach ($perms as $p) {
                    DB::table('role_permissions')->updateOrInsert(['role_id' => $role->id, 'permission' => $p]);
                }
            }
        }
    }

    public function down(): void
    {
        foreach (['site_clients', 'letters', 'profile_change_requests', 'id_cards', 'user_profiles'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('must_change_password'));
        Schema::table('locations', fn (Blueprint $t) => $t->dropConstrainedForeignId('brand_id'));
        Schema::dropIfExists('brands');
    }
};
