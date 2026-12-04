<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['crop_seed_rate_regions', 'seed_price_regions', 'crop_seed_rates', 'seed_prices', 'seed_lots'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function down(): void
    {
        /** Structure only; dropped data cannot be restored without a backup. */
        foreach (['2026_11_08_043759_create_crop_seed_rates_table.php', '2026_11_07_114806_create_seed_prices_table.php',
            '2026_11_07_090122_create_seed_lots_table.php', '2026_11_08_043800_create_crop_seed_rate_regions_table.php',
            '2026_11_07_114807_create_seed_price_regions_table.php'] as $file) {
            (require __DIR__.'/'.$file)->up();
        }
    }
};
