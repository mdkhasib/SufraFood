<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\Attendance;
use App\Models\CommissionRule;
use App\Models\Item;
use App\Models\Location;
use App\Models\LocationPing;
use App\Models\MoneyAccount;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\AssetService;
use App\Services\MemberService;
use App\Services\PosService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * Extra demo data for the demo database only (Super Admin → Demo & production builds it): fixed assets with their
 * depreciation, owners / partners / vendors / premium members with discount + commission rates and a few referral
 * bills, and today's on-duty movement trails at Gulshan. Not part of the automated tests' data.
 */
class DemoExtrasSeeder extends Seeder
{
    public function run(): void
    {
        $sa = User::where('employee_code', 'SA-0001')->firstOrFail();
        auth()->setUser($sa);
        mt_srand(42);
        $this->assets($sa);
        $this->members($sa);
        $this->tracking();
        \App\Support\KacchiMenu::load();
        \App\Support\KacchiMenu::retireOldDemoDishes();
        auth()->forgetUser();
    }

    protected function loc(string $code): Location
    {
        return Location::where('code', $code)->firstOrFail();
    }

    protected function assets(User $sa): void
    {
        $cash = MoneyAccount::where('name', 'HO Main Cash')->value('id');
        $list = [
            // name, category, location, months ago, cost, life months, method, serial, pay
            ['Deep freezer 500 L', 'Refrigeration', 'BR-GUL', 14, 95000, 60, 'SL', 'WF-DF500-2231', 'OPENING'],
            ['Commercial gas oven (6 burner)', 'Kitchen equipment', 'BR-GUL', 14, 160000, 96, 'SL', 'GO6-88812', 'OPENING'],
            ['Split AC 2 ton', 'Electrical & AC', 'BR-GUL', 10, 115000, 72, 'SL', 'GR-24K-5521', 'OPENING'],
            ['POS terminal + printer', 'Electronics & IT', 'BR-GUL', 6, 42000, 36, 'DB', 'EP-T88-0912', (string) $cash],
            ['Dining set (4 seats) ×12', 'Furniture & fixtures', 'BR-DHN', 18, 240000, 120, 'SL', null, 'OPENING'],
            ['Upright chiller 2 door', 'Refrigeration', 'BR-DHN', 9, 78000, 60, 'SL', 'VT-2D-7781', 'OPENING'],
            ['Tandoor oven', 'Kitchen equipment', 'BR-UTT', 7, 65000, 84, 'SL', null, 'OPENING'],
            ['Walk-in cold room', 'Refrigeration', 'CK', 20, 850000, 120, 'SL', 'CR-12M3-001', 'OPENING'],
            ['Industrial mixer 40 L', 'Kitchen equipment', 'CK', 12, 120000, 84, 'SL', 'MX40-3321', 'OPENING'],
            ['Diesel generator 60 kVA', 'Generator & power', 'CK', 24, 1450000, 120, 'DB', 'PK-60-77812', 'OPENING'],
            ['Delivery van (Suzuki)', 'Vehicles', 'WH', 15, 1650000, 96, 'DB', 'DHAKA-METRO-NA-1234', 'OPENING'],
            ['Pallet racking', 'Furniture & fixtures', 'WH', 22, 180000, 120, 'SL', null, 'OPENING'],
            ['Laptop (accounts)', 'Electronics & IT', 'HO', 5, 85000, 36, 'SL', 'HP-840-G8-221', (string) $cash],
        ];
        $made = [];
        foreach ($list as [$name, $cat, $loc, $ago, $cost, $life, $method, $sn, $pay]) {
            $made[$name] = AssetService::create($sa, ['name' => $name, 'category' => $cat, 'location_id' => $this->loc($loc)->id, 'purchase_date' => now()->subMonths($ago)->startOfMonth()->addDays(4)->toDateString(),
                'cost' => $cost, 'salvage_value' => round($cost * 0.05), 'useful_life_months' => $life, 'method' => $method, 'db_rate' => 20, 'serial_no' => $sn, 'pay' => $pay,
                'custodian_id' => Location::where('code', $loc)->value('manager_id')]);
        }
        AssetService::runUpTo(now()->subMonth()->format('Y-m'));
        AssetService::setStatus($made['Upright chiller 2 door'], $sa, 'REPAIR', 'Compressor noise — sent to Walton service');
        AssetService::transfer($made['Industrial mixer 40 L'], $sa, $this->loc('BR-GUL')->id, null, 'Lent to Gulshan for the wedding season');
        AssetService::check($made['Deep freezer 500 L'], $sa, 'Yearly asset count — OK');
        AssetService::dispose($made['Laptop (accounts)'], $sa, 60000, (int) $cash, 'Sold to the IT vendor (replaced)');
    }

    protected function members(User $sa): void
    {
        // the MD and the GM are owners too
        User::whereIn('employee_code', ['E-1001', 'E-1002'])->update(['member_type' => 'OWNER']);
        $people = [
            ['Abdul Malek', '01911100001', 'OWNER'], ['Rokeya Begum', '01911100002', 'OWNER'], ['Jahangir Alam', '01911100003', 'OWNER'],
            ['Shamsul Huda', '01911100004', 'OWNER'], ['Nurjahan Akter', '01911100005', 'OWNER'], ['Faruk Ahmed', '01911100006', 'PARTNER'],
            ['Laila Arjumand', '01911100007', 'PARTNER'], ['Modina Spices (Haroon)', '01911100008', 'VENDOR'], ['Tahmina Rahman', '01911100009', 'PREMIUM'],
            ['Zakir Hossain', '01911100010', 'PREMIUM'],
        ];
        foreach ($people as [$name, $phone, $type]) {
            MemberService::upsert(['name' => $name, 'mobile' => $phone, 'type' => $type], $sa);
        }
        // discount + commission, for the member eating (SELF) and for their friends & family (GUEST)
        $rates = [
            'OWNER' => ['SELF' => [null => [10, 3], 'Dessert' => [20, 0], 'Drinks' => [15, 0]], 'GUEST' => [null => [5, 5], 'Dessert' => [0, 10]]],
            'PARTNER' => ['SELF' => [null => [8, 2]], 'GUEST' => [null => [5, 4]]],
            'VENDOR' => ['SELF' => [null => [5, 0]], 'GUEST' => [null => [3, 3]]],
            'PREMIUM' => ['SELF' => [null => [7, 0]], 'GUEST' => [null => [3, 2]]],
        ];
        foreach ($rates as $type => $modes) {
            foreach ($modes as $mode => $cats) {
                foreach ($cats as $cat => [$d, $c]) {
                    CommissionRule::updateOrCreate(['member_type' => $type, 'category' => $cat === '' ? null : $cat, 'applies_to' => $mode], ['discount_percent' => $d, 'percent' => $c, 'active' => true]);
                }
            }
        }
        MemberService::flush();

        // a few referral bills at Gulshan, paid
        $cashier = User::where('employee_code', 'E-2011')->firstOrFail();
        $cash = PaymentMethod::where('name', 'Cash')->value('id');
        $menu = Item::where('type', 'MENU')->where('active', true)->get();
        $shift = PosService::currentShift($cashier) ?? PosService::openShift($cashier, 3000);
        foreach ([['01911100001', 'SELF'], ['01911100001', 'GUEST'], ['01911100002', 'GUEST'], ['01911100006', 'SELF'], ['01911100009', 'GUEST'], ['01700000001', 'SELF']] as [$phone, $mode]) {
            $lines = $menu->random(3)->map(fn ($i) => ['item_id' => $i->id, 'qty' => mt_rand(1, 3)])->values()->all();
            $o = PosService::createOrder($cashier, ['order_type' => mt_rand(0, 1) ? 'DINE_IN' : 'TAKEAWAY', 'referral' => $phone, 'referral_mode' => $mode, 'lines' => $lines]);
            PosService::pay($o, $cashier, [['payment_method_id' => $cash, 'amount' => ceil($o->total)]]);
        }
        PosService::closeShift($shift->fresh(), $cashier, (float) ($shift->fresh()->opening_cash + \App\Models\PosPayment::whereHas('order', fn ($q) => $q->where('cashier_shift_id', $shift->id))->sum('amount')));
    }

    /** today at Gulshan: everyone on duty inside the zone, one waiter outside for 25 minutes (supervisor told) */
    protected function tracking(): void
    {
        $loc = $this->loc('BR-GUL');
        $deg = fn (float $m) => $m / 111320;
        $on = Attendance::whereDate('date', today())->where('location_id', $loc->id)->whereNotNull('check_in_at')->whereNull('check_out_at')->pluck('user_id');
        $away = User::where('employee_code', 'E-2012')->first(); // a waiter
        if ($away && ! $on->contains($away->id)) {
            Attendance::updateOrCreate(['user_id' => $away->id, 'date' => today()->toDateString()], ['location_id' => $loc->id, 'check_in_at' => now()->subHours(2), 'status' => 'PRESENT', 'method' => 'SELF']);
            $on->push($away->id);
        }
        foreach (User::whereIn('id', $on)->get() as $u) {
            $out = $away && $u->id === $away->id;
            for ($m = 90; $m >= 0; $m -= 5) {
                $far = $out && $m <= 25 ? 120 + (25 - $m) * 6 : mt_rand(2, 25);
                $a = mt_rand(0, 359) * M_PI / 180;
                LocationPing::create(['user_id' => $u->id, 'location_id' => $loc->id, 'lat' => $loc->lat + $deg($far * cos($a)), 'lng' => $loc->lng + $deg($far * sin($a)),
                    'accuracy' => 12, 'distance_m' => $far, 'outside' => $out && $m <= 25, 'created_at' => now()->subMinutes($m)]);
            }
            $u->forceFill(['track_last_at' => now(), 'track_last_m' => $out ? 270 : 10] + ($out ? ['track_away_since' => now()->subMinutes(25), 'track_alerted_at' => now()->subMinutes(10)] : []))->save();
        }
        if ($away) {
            \App\Services\Notifier::send(\App\Services\TrackingService::supervisors($away, $loc), '📍 '.$away->name.' is away from '.$loc->name, 'Waiter · 15 min outside · 210 m from the branch (zone '.$loc->floor_radius_m.' m)', 'warning', '/tracking?location='.$loc->id.'&user='.$away->id);
        }
    }
}
