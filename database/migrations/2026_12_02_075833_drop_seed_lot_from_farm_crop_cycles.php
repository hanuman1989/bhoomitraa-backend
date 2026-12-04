<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $count = DB::transaction(function (): int {
            $count = 0;
            foreach (DB::table('farm_crop_cycles')->whereNotNull('seed_lot_id')->orderBy('id')->lazyById() as $cycle) {
                $number = DB::table('seed_lots')->where('id', $cycle->seed_lot_id)->value('lot_number');
                if ($number === null) {
                    throw new RuntimeException('A crop references a missing seed lot. Resolve it before continuing.');
                }
                $line = 'Lot: '.$number;
                $notes = (string) $cycle->seed_notes;
                if (! in_array($line, preg_split('/\R/u', $notes), true)) {
                    DB::table('farm_crop_cycles')->where('id', $cycle->id)->update(['seed_notes' => $notes === '' ? $line : $notes."\n".$line]);
                    $count++;
                }
            }

            return $count;
        });
        Log::info('Seed lot notes preserved.', ['cycles_updated' => $count]);
        Schema::table('farm_crop_cycles', fn (Blueprint $table) => $table->dropForeign(['seed_lot_id']));
        if (Schema::hasIndex('farm_crop_cycles', 'farm_crop_cycles_seed_lot_id_foreign')) {
            Schema::table('farm_crop_cycles', fn (Blueprint $table) => $table->dropIndex('farm_crop_cycles_seed_lot_id_foreign'));
        }
        Schema::table('farm_crop_cycles', fn (Blueprint $table) => $table->dropColumn('seed_lot_id'));
    }

    public function down(): void
    {
        /** Structure only; dropped lot references cannot be restored without a backup. */
        Schema::table('farm_crop_cycles', fn (Blueprint $table) => $table->foreignId('seed_lot_id')->nullable()->constrained('seed_lots')->restrictOnDelete());
    }
};
