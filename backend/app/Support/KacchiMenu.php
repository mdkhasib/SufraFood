<?php

namespace App\Support;

use App\Models\Item;
use App\Models\Location;
use App\Models\Recipe;
use App\Models\Stock;
use App\Services\ProductionService;
use App\Services\StockService;

/**
 * The Kacchi Khanas / Dhakai Kabab printed menu: sale items with their prices, the raw materials behind them,
 * a starting recipe for each dish and sample opening stock for the branches and the warehouse.
 * Safe to run again: anything already there (same code or name) is left as it is, and stock is only put
 * where there is none. Recipes and quantities are starting values — the kitchen should correct them, and a stock
 * count should replace the sample stock. No accounting entry is made for the sample stock.
 */
class KacchiMenu
{
    /** code => [name, Bangla, unit, price per unit, category, branch stock, reorder level] */
    public const RAW = [
        // already in the item list on most installs
        'RM-001' => ['Chinigura Rice', 'চিনিগুঁড়া চাল', 'kg', 140, 'Rice & grains', 30, 10],
        'RM-002' => ['Broiler Chicken', 'ব্রয়লার মুরগি', 'kg', 210, 'Meat & poultry', 30, 10],
        'RM-003' => ['Beef (bone-in)', 'গরুর মাংস', 'kg', 780, 'Meat & poultry', 20, 6],
        'RM-004' => ['Onion', 'পেঁয়াজ', 'kg', 90, 'Vegetables', 20, 6],
        'RM-005' => ['Ghee', 'ঘি', 'kg', 1400, 'Oil & ghee', 5, 2],
        'RM-006' => ['Yogurt', 'টক দই', 'kg', 220, 'Dairy & eggs', 10, 3],
        'RM-007' => ['Biryani Spice Mix', 'বিরিয়ানি মসলা', 'kg', 1800, 'Spices', 2, 0.5],
        'RM-008' => ['Soybean Oil', 'সয়াবিন তেল', 'L', 185, 'Oil & ghee', 20, 6],
        'RM-009' => ['Salt', 'লবণ', 'kg', 45, 'Spices', 8, 2],
        'RM-010' => ['Egg', 'ডিম', 'pc', 13, 'Dairy & eggs', 180, 60],
        'RM-011' => ['Mutton', 'খাসির মাংস', 'kg', 1150, 'Meat & poultry', 25, 8],
        'RM-012' => ['Potato', 'আলু', 'kg', 40, 'Vegetables', 30, 10],
        'RM-013' => ['Flour (Atta)', 'আটা', 'kg', 60, 'Rice & grains', 25, 8],
        'RM-014' => ['Masoor Dal', 'মসুর ডাল', 'kg', 120, 'Rice & grains', 10, 3],
        'RM-015' => ['Green Chili', 'কাঁচা মরিচ', 'kg', 160, 'Vegetables', 3, 1],
        'RM-016' => ['Sugar', 'চিনি', 'kg', 130, 'Grocery', 15, 5],
        'RM-017' => ['Milk', 'দুধ', 'L', 95, 'Dairy & eggs', 25, 8],
        'RM-018' => ['Tomato', 'টমেটো', 'kg', 80, 'Vegetables', 8, 2],
        // needed for this menu
        'RM-101' => ['Basmati Rice', 'বাসমতি চাল', 'kg', 320, 'Rice & grains', 40, 12],
        'RM-102' => ['Table Rice (Miniket)', 'ভাতের চাল', 'kg', 75, 'Rice & grains', 30, 10],
        'RM-103' => ['Chickpea Dal', 'ছোলার ডাল', 'kg', 110, 'Rice & grains', 8, 2],
        'RM-104' => ['Maida Flour', 'ময়দা', 'kg', 75, 'Rice & grains', 25, 8],
        'RM-105' => ['Butter', 'মাখন', 'kg', 900, 'Dairy & eggs', 4, 1],
        'RM-106' => ['Garlic', 'রসুন', 'kg', 220, 'Vegetables', 4, 1],
        'RM-107' => ['Ginger', 'আদা', 'kg', 260, 'Vegetables', 4, 1],
        'RM-108' => ['Red Amaranth (Lal Shak)', 'লাল শাক', 'kg', 50, 'Vegetables', 5, 1],
        'RM-109' => ['Spinach (Palong)', 'পালং শাক', 'kg', 60, 'Vegetables', 5, 1],
        'RM-110' => ['Malabar Spinach (Pui)', 'পুঁই শাক', 'kg', 50, 'Vegetables', 5, 1],
        'RM-111' => ['Mixed Vegetables', 'মিশ্র সবজি', 'kg', 60, 'Vegetables', 12, 4],
        'RM-112' => ['Flat Beans (Shim)', 'শিম', 'kg', 70, 'Vegetables', 4, 1],
        'RM-113' => ['Brinjal', 'বেগুন', 'kg', 70, 'Vegetables', 5, 1],
        'RM-114' => ['Dried Fish (Shutki)', 'শুঁটকি', 'kg', 900, 'Fish', 2, 0.5],
        'RM-115' => ['Fish (for bhorta)', 'ভর্তার মাছ', 'kg', 350, 'Fish', 4, 1],
        'RM-116' => ['Beef Shank & Bones (Nehari)', 'নেহারির হাড় ও পায়া', 'kg', 500, 'Meat & poultry', 15, 5],
        'RM-117' => ['Semolina (Suji)', 'সুজি', 'kg', 80, 'Grocery', 5, 1],
        'RM-118' => ['Almond', 'কাঠবাদাম', 'kg', 1100, 'Grocery', 2, 0.5],
        'RM-119' => ['Saffron', 'জাফরান', 'g', 350, 'Spices', 20, 5],
        'RM-120' => ['Tea Leaves', 'চা পাতা', 'kg', 450, 'Grocery', 2, 0.5],
        'RM-121' => ['Dried Plum (Alu Bukhara)', 'আলু বুখারা', 'kg', 700, 'Grocery', 3, 1],
        'RM-122' => ['Kebab & Meat Masala', 'কাবাব মসলা', 'kg', 1200, 'Spices', 3, 1],
        'RM-123' => ['Fresh Cream', 'ফ্রেশ ক্রিম', 'L', 600, 'Dairy & eggs', 4, 1],
        'RM-124' => ['Coriander & Mint', 'ধনে ও পুদিনা পাতা', 'kg', 150, 'Vegetables', 2, 0.5],
        'RM-125' => ['Mustard Oil', 'সরিষার তেল', 'L', 280, 'Oil & ghee', 8, 2],
        'RM-126' => ['Dry Red Chili', 'শুকনা মরিচ', 'kg', 450, 'Spices', 2, 0.5],
    ];

    /** the printed menu: code => [name, Bangla, category, price, recipe for one serving (raw code => quantity)] */
    public static function menu(): array
    {
        $kacchi = ['RM-101' => 0.18, 'RM-011' => 0.18, 'RM-005' => 0.02, 'RM-006' => 0.03, 'RM-012' => 0.08, 'RM-007' => 0.006, 'RM-004' => 0.03];
        $borhani = ['RM-006' => 0.15, 'RM-016' => 0.015, 'RM-015' => 0.002, 'RM-009' => 0.002];
        $firni = ['RM-017' => 0.15, 'RM-001' => 0.015, 'RM-016' => 0.025];
        $sharbat = ['RM-017' => 0.2, 'RM-118' => 0.015, 'RM-016' => 0.025, 'RM-119' => 0.05];
        $jali = ['RM-002' => 0.07, 'RM-010' => 0.25, 'RM-122' => 0.003, 'RM-008' => 0.015];
        $roast = ['RM-002' => 0.22, 'RM-005' => 0.015, 'RM-006' => 0.03, 'RM-004' => 0.04];
        $kebab = ['RM-002' => 0.15, 'RM-006' => 0.03, 'RM-122' => 0.006, 'RM-008' => 0.01];
        $mix = function (array ...$parts) {
            $out = [];
            foreach ($parts as $p) {
                foreach ($p as $code => $q) {
                    $out[$code] = round(($out[$code] ?? 0) + $q, 3);
                }
            }

            return $out;
        };

        return [
            // সকালের নাস্তা
            'KK-101' => ['Nehari', 'নেহারি', 'Breakfast', 180, ['RM-116' => 0.25, 'RM-004' => 0.03, 'RM-122' => 0.008, 'RM-008' => 0.02]],
            'KK-102' => ['Chicken Soup', 'চিকেন সুপ', 'Breakfast', 160, ['RM-002' => 0.1, 'RM-010' => 1, 'RM-106' => 0.005, 'RM-009' => 0.004]],
            'KK-103' => ['Chana Dal', 'চনার ডাল', 'Breakfast', 30, ['RM-103' => 0.05, 'RM-004' => 0.01, 'RM-008' => 0.008]],
            'KK-104' => ['Potato Fry (Alu Bhaji)', 'আলু ভাজি', 'Breakfast', 30, ['RM-012' => 0.12, 'RM-004' => 0.015, 'RM-008' => 0.01]],
            'KK-105' => ['Vegetable Fry', 'সবজি ভাজি', 'Breakfast', 30, ['RM-111' => 0.12, 'RM-004' => 0.01, 'RM-008' => 0.01]],
            'KK-106' => ['Chicken Lotpoti', 'মুরগি লটপটি', 'Breakfast', 100, ['RM-002' => 0.12, 'RM-004' => 0.03, 'RM-008' => 0.02, 'RM-122' => 0.004]],
            'KK-107' => ['Dal Khashi (mutton dal)', 'ডাল খাশি', 'Breakfast', 180, ['RM-011' => 0.1, 'RM-014' => 0.04, 'RM-004' => 0.03, 'RM-008' => 0.02]],
            'KK-108' => ['Egg Fry / Poach', 'ডিম ভাজি / পোচ', 'Breakfast', 20, ['RM-010' => 1, 'RM-008' => 0.008]],
            'KK-109' => ['Halua', 'হালুয়া', 'Breakfast', 30, ['RM-117' => 0.03, 'RM-016' => 0.03, 'RM-005' => 0.008]],
            // পরোটা / রুটি / নান
            'KK-201' => ['Paratha', 'পরোটা', 'Paratha & Naan', 20, ['RM-104' => 0.07, 'RM-008' => 0.015]],
            'KK-202' => ['Tandoor Ruti', 'তন্দুর রুটি', 'Paratha & Naan', 20, ['RM-013' => 0.08]],
            'KK-203' => ['Soft Ruti (Siddho)', 'সিদ্ধ রুটি', 'Paratha & Naan', 20, ['RM-013' => 0.07]],
            'KK-204' => ['Regular Naan', 'রেগুলার নান', 'Paratha & Naan', 30, ['RM-104' => 0.09, 'RM-017' => 0.02]],
            'KK-205' => ['Butter Naan', 'বাটার নান', 'Paratha & Naan', 50, ['RM-104' => 0.09, 'RM-105' => 0.012]],
            'KK-206' => ['Garlic Naan', 'গারলিক নান', 'Paratha & Naan', 70, ['RM-104' => 0.09, 'RM-105' => 0.012, 'RM-106' => 0.008]],
            // অন্যান্য
            'KK-301' => ['Chicken Roast', 'মুরগির রোস্ট', 'Others', 150, $roast],
            'KK-302' => ['Chicken Jali Kabab', 'চিকেন জালি কাবাব', 'Others', 60, $jali],
            'KK-303' => ['Alu Bukhara Chutney', 'আলু বুখারা চাটনি', 'Others', 20, ['RM-121' => 0.015, 'RM-016' => 0.015]],
            // দুপুরের খাবার
            'KK-401' => ['Plain Rice', 'সাদা ভাত', 'Lunch', 50, ['RM-102' => 0.12]],
            'KK-402' => ['Dal', 'ডাল', 'Lunch', 20, ['RM-014' => 0.03, 'RM-008' => 0.005]],
            'KK-403' => ['Lal Shak', 'লাল শাক', 'Vegetables', 30, ['RM-108' => 0.15, 'RM-008' => 0.008, 'RM-106' => 0.003]],
            'KK-404' => ['Palong Shak', 'পালং শাক', 'Vegetables', 30, ['RM-109' => 0.15, 'RM-008' => 0.008, 'RM-106' => 0.003]],
            'KK-405' => ['Pui Shak', 'পুঁই শাক', 'Vegetables', 30, ['RM-110' => 0.15, 'RM-008' => 0.008, 'RM-106' => 0.003]],
            'KK-406' => ['Mixed Vegetable', 'মিক্স সবজি', 'Vegetables', 40, ['RM-111' => 0.15, 'RM-008' => 0.012]],
            'KK-411' => ['Alu Bhorta', 'আলু ভর্তা', 'Bhorta', 30, ['RM-012' => 0.1, 'RM-125' => 0.008, 'RM-126' => 0.002, 'RM-004' => 0.015]],
            'KK-412' => ['Tomato Bhorta', 'টমেটো ভর্তা', 'Bhorta', 30, ['RM-018' => 0.1, 'RM-125' => 0.008, 'RM-126' => 0.002, 'RM-004' => 0.015]],
            'KK-413' => ['Shim Bhorta', 'শিম ভর্তা', 'Bhorta', 30, ['RM-112' => 0.1, 'RM-125' => 0.008, 'RM-126' => 0.002, 'RM-004' => 0.015]],
            'KK-414' => ['Shutki Bhorta', 'শুঁটকি ভর্তা', 'Bhorta', 30, ['RM-114' => 0.015, 'RM-125' => 0.008, 'RM-126' => 0.004, 'RM-004' => 0.03]],
            'KK-415' => ['Fish Bhorta', 'মাছ ভর্তা', 'Bhorta', 30, ['RM-115' => 0.04, 'RM-125' => 0.008, 'RM-126' => 0.002, 'RM-004' => 0.015]],
            'KK-416' => ['Brinjal Bhorta', 'বেগুন ভর্তা', 'Bhorta', 30, ['RM-113' => 0.12, 'RM-125' => 0.008, 'RM-126' => 0.002, 'RM-004' => 0.015]],
            // গোশত
            'KK-501' => ['Beef Lal Bhuna', 'বিফ লাল ভুনা', 'Meat', 280, ['RM-003' => 0.2, 'RM-004' => 0.06, 'RM-008' => 0.03, 'RM-122' => 0.006]],
            'KK-502' => ['Beef Kala Bhuna', 'বিফ কালা ভুনা', 'Meat', 300, ['RM-003' => 0.22, 'RM-004' => 0.07, 'RM-125' => 0.035, 'RM-122' => 0.008]],
            'KK-503' => ['Chicken Jhal Fry', 'চিকেন ঝাল ফ্রাই', 'Meat', 180, ['RM-002' => 0.2, 'RM-015' => 0.015, 'RM-004' => 0.04, 'RM-008' => 0.025]],
            // কাচ্চি / বিরিয়ানি
            'KK-601' => ['Chinigura Polao', 'চিনিগুড়া পোলাও', 'Kacchi & Biryani', 120, ['RM-001' => 0.18, 'RM-005' => 0.02, 'RM-004' => 0.015]],
            'KK-602' => ['Beef Tehari (Half)', 'বিফ তেহারি হাফ', 'Kacchi & Biryani', 160, ['RM-001' => 0.12, 'RM-003' => 0.08, 'RM-125' => 0.02, 'RM-007' => 0.004, 'RM-004' => 0.03]],
            'KK-603' => ['Beef Tehari (Full)', 'বিফ তেহারি ফুল', 'Kacchi & Biryani', 260, ['RM-001' => 0.2, 'RM-003' => 0.14, 'RM-125' => 0.03, 'RM-007' => 0.006, 'RM-004' => 0.05]],
            'KK-604' => ['Basmati Kacchi', 'বাসমতি কাচ্চি', 'Kacchi & Biryani', 330, $kacchi],
            'KK-605' => ['Kacchi Khadok', 'কাচ্চি খাদক', 'Kacchi & Biryani', 540, ['RM-101' => 0.28, 'RM-011' => 0.32, 'RM-005' => 0.03, 'RM-006' => 0.05, 'RM-012' => 0.12, 'RM-007' => 0.01, 'RM-004' => 0.05]],
            'KK-606' => ['Package: Kacchi, Borhani, Firni', 'বাসমতি কাচ্চি, বোরহানি, ফিরনি', 'Kacchi Package', 460, $mix($kacchi, $borhani, $firni)],
            'KK-607' => ['Package: Kacchi, Badam Sharbat, Jali Kabab', 'বাসমতি কাচ্চি, বাদাম শরবত, জালি কাবাব', 'Kacchi Package', 470, $mix($kacchi, $sharbat, $jali)],
            'KK-608' => ['Package: Kacchi, Roast, Borhani, Jali Kabab', 'কাচ্চি, মুরগির রোস্ট, বোরহানি, জালি কাবাব', 'Kacchi Package', 590, $mix($kacchi, $roast, $borhani, $jali)],
            // কাবাব
            'KK-701' => ['Chicken Tangri Kabab', 'চিকেন টেংরি কাবাব', 'Kabab', 380, ['RM-002' => 0.35, 'RM-006' => 0.05, 'RM-122' => 0.01, 'RM-008' => 0.02]],
            'KK-702' => ['Chicken Kashmiri Boti Kabab', 'চিকেন কাশ্মীরি বটি কাবাব', 'Kabab', 200, $kebab],
            'KK-703' => ['Chicken Hariyali Kabab', 'চিকেন হারিয়ালি কাবাব', 'Kabab', 200, $mix($kebab, ['RM-124' => 0.02])],
            'KK-704' => ['Chicken Afghani Tandoori Kabab', 'চিকেন আফগানী তান্দুরি কাবাব', 'Kabab', 200, $mix($kebab, ['RM-123' => 0.02])],
            'KK-705' => ['Chicken Reshmi Kabab', 'চিকেন রেশমি কাবাব', 'Kabab', 200, $mix($kebab, ['RM-123' => 0.025])],
            'KK-706' => ['Chicken Malai Kabab', 'চিকেন মালাই কাবাব', 'Kabab', 250, $mix($kebab, ['RM-123' => 0.04])],
            'KK-707' => ['Chicken Chaap Masala', 'চিকেন চাপ মাসালা', 'Kabab', 170, ['RM-002' => 0.18, 'RM-122' => 0.006, 'RM-008' => 0.04]],
            'KK-708' => ['Chicken Grill (Quarter)', 'চিকেন গ্রিল কোয়ার্টার', 'Kabab', 130, ['RM-002' => 0.25, 'RM-122' => 0.005, 'RM-008' => 0.01]],
            'KK-709' => ['Chicken Grill (Half)', 'চিকেন গ্রিল হাফ', 'Kabab', 250, ['RM-002' => 0.5, 'RM-122' => 0.01, 'RM-008' => 0.02]],
            'KK-710' => ['Chicken Grill (Full)', 'চিকেন গ্রিল ফুল', 'Kabab', 500, ['RM-002' => 1.0, 'RM-122' => 0.02, 'RM-008' => 0.04]],
            'KK-711' => ['Beef Sheek Kabab', 'বিফ শিক কাবাব', 'Kabab', 220, ['RM-003' => 0.14, 'RM-004' => 0.03, 'RM-122' => 0.008]],
            // মিষ্টান্ন ও পানীয়
            'KK-801' => ['Zafrani Badam Sharbat', 'জাফরানি বাদাম শরবত', 'Sweets & Drinks', 90, $sharbat],
            'KK-802' => ['Borhani', 'বোরহানি', 'Sweets & Drinks', 70, $borhani],
            'KK-803' => ['Firni', 'ফিরনি', 'Sweets & Drinks', 70, $firni],
            'KK-804' => ['Tea', 'চা', 'Sweets & Drinks', 20, ['RM-120' => 0.003, 'RM-017' => 0.05, 'RM-016' => 0.012]],
        ];
    }

    /** the ten placeholder dishes of the first demo menu, replaced by this one */
    public const OLD_DEMO_DISHES = [
        'MN-001' => 'Chicken Biryani', 'MN-002' => 'Beef Tehari', 'MN-003' => 'Mutton Kacchi', 'MN-004' => 'Chicken Rezala', 'MN-005' => 'Butter Naan',
        'MN-006' => 'Borhani', 'MN-007' => 'Dal Tadka', 'MN-008' => 'Chicken Tikka', 'MN-009' => 'French Fries', 'MN-010' => 'Firni',
    ];

    /** @return array{raw:int,dishes:int,stock:int} what was added */
    public static function load(): array
    {
        $added = ['raw' => 0, 'dishes' => 0, 'stock' => 0];

        $raw = [];
        foreach (self::RAW as $code => [$name, $bn, $unit, $price, $category, , $reorder]) {
            // an item the company already has (same code, or same name) is used as it is
            $item = Item::where('code', $code)->whereIn('type', Item::STOCK_TYPES)->first()
                ?? Item::whereIn('type', Item::STOCK_TYPES)->where('name', $name)->first();
            if (! $item) {
                $item = Item::create(['code' => Item::where('code', $code)->exists() ? $code.'-K' : $code, 'name' => $name, 'name_bn' => $bn, 'type' => 'RAW',
                    'category' => $category, 'unit' => $unit, 'buy_unit' => $unit, 'buy_factor' => 1, 'last_price' => $price, 'reorder_level' => $reorder, 'active' => true]);
                $added['raw']++;
            }
            $raw[$code] = $item;
        }

        foreach (self::menu() as $code => [$name, $bn, $category, $price, $lines]) {
            if (Item::where('code', $code)->exists()) {
                continue;
            }
            $dish = Item::create(['code' => $code, 'name' => $name, 'name_bn' => $bn, 'type' => 'MENU', 'category' => $category, 'unit' => 'plate',
                'sale_price' => $price, 'production_at' => 'BRANCH', 'active' => true]);
            $recipe = Recipe::create(['item_id' => $dish->id, 'yield_qty' => 1]);
            foreach ($lines as $rawCode => $qty) {
                $recipe->lines()->create(['item_id' => $raw[$rawCode]->id, 'qty' => $qty]);
            }
            $dish->update(['last_price' => ProductionService::recipeCost($dish)]);
            $added['dishes']++;
        }

        // sample opening stock where there is none: every branch, and five times as much in the warehouse
        foreach (Location::whereIn('type', ['BRANCH', 'WAREHOUSE'])->where('active', true)->get() as $loc) {
            $times = $loc->type === 'WAREHOUSE' ? 5 : 1;
            foreach (self::RAW as $code => [, , , , , $qty]) {
                $item = $raw[$code];
                if ((float) Stock::where('location_id', $loc->id)->where('item_id', $item->id)->value('qty') > 0) {
                    continue;
                }
                StockService::move($loc->id, $item->id, $qty * $times, 'OPENING', null, null, 'Menu opening stock (sample)');
                $added['stock']++;
            }
        }

        return $added;
    }

    public static function retireOldDemoDishes(): int
    {
        $n = 0;
        foreach (self::OLD_DEMO_DISHES as $code => $name) {
            $n += Item::where('type', 'MENU')->where('code', $code)->where('name', $name)->update(['active' => false]);
        }

        return $n;
    }
}
