<?php

use App\Models\Location;
use App\Support\KacchiMenu;
use Illuminate\Database\Migrations\Migration;

/**
 * Puts the printed menu (dishes, raw materials, recipes, sample stock) on an existing installation and switches
 * the old placeholder dishes off. A new empty database (tests, first install) has no branches yet and is skipped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Location::where('type', 'BRANCH')->exists()) {
            return;
        }
        KacchiMenu::load();
        KacchiMenu::retireOldDemoDishes();
    }

    public function down(): void
    {
        // nothing is removed: sales and stock history may already use these items
    }
};
