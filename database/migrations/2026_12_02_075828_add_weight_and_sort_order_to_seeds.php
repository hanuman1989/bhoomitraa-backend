<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('seeds')->whereNotNull('germination_reference_pct')->where(function (Builder $query): void {
            $query->where('germination_reference_pct', '<=', 0)->orWhere('germination_reference_pct', '>', 100);
        })->exists()) {
            throw new RuntimeException('Seed viability values require review before adding the final constraints.');
        }
        if (DB::table('seeds')->where('seeds_per_gram', '>', 0)->whereRaw('ROUND(1000.0 / seeds_per_gram, 3) <= 0')->exists()) {
            throw new RuntimeException('A seed weight would round to zero. Resolve it before continuing.');
        }
        Schema::table('seeds', function (Blueprint $table): void {
            $table->decimal('thousand_unit_weight_g', 14, 3)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
        });
        DB::table('seeds')->where('seeds_per_gram', '>', 0)->update(['thousand_unit_weight_g' => DB::raw('ROUND(1000.0 / seeds_per_gram, 3)')]);
    }

    public function down(): void
    {
        Schema::table('seeds', function (Blueprint $table): void {
            $table->dropColumn(['thousand_unit_weight_g', 'sort_order']);
        });
    }
};
