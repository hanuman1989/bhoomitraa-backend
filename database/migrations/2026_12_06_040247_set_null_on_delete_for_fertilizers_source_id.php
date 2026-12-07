<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A fertilizer's knowledge source is optional: deleting the source clears the reference instead of
 * blocking the delete. The column itself (nullable, unsigned big integer, indexed) is unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceSourceForeignKey(nullOnDelete: true);
    }

    public function down(): void
    {
        $this->replaceSourceForeignKey(nullOnDelete: false);
    }

    private function replaceSourceForeignKey(bool $nullOnDelete): void
    {
        Schema::table('fertilizers', fn (Blueprint $table) => $table->dropForeign(['source_id']));
        Schema::table('fertilizers', function (Blueprint $table) use ($nullOnDelete): void {
            $foreign = $table->foreign('source_id')->references('id')->on('knowledge_sources');
            $nullOnDelete ? $foreign->nullOnDelete() : $foreign->restrictOnDelete();
        });
        $this->restoreSqlitePackTriggers();
    }

    /** SQLite rebuilds the table to change a foreign key, which drops its triggers; MySQL keeps its CHECK constraint. */
    private function restoreSqlitePackTriggers(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }
        foreach (['INSERT', 'UPDATE'] as $operation) {
            DB::unprepared('CREATE TRIGGER IF NOT EXISTS chk_fertilizer_pack_'.strtolower($operation).' BEFORE '.$operation.' ON fertilizers FOR EACH ROW WHEN NEW.reference_pack_quantity IS NOT NULL AND NEW.reference_pack_quantity <= 0 BEGIN SELECT RAISE(ABORT, \'Pack quantity must be positive.\'); END');
        }
    }
};
