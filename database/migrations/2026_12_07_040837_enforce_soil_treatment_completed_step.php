<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CONSTRAINT = 'chk_soil_treatments_completed_step';

    /**
     * A completed soil treatment has saved every wizard step, so its completed_step is 5. Rows marked
     * completed outside the wizard kept a lower step, which reopened "Save all four data steps" on
     * Review & Save. Repair them, then let the database refuse that state.
     */
    public function up(): void
    {
        DB::table('soil_treatments')->where('setup_status', 'completed')->where('completed_step', '<>', 5)->update(['completed_step' => 5]);

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE soil_treatments ADD CONSTRAINT '.self::CONSTRAINT." CHECK (setup_status <> 'completed' OR completed_step = 5)");

            return;
        }
        foreach (['INSERT', 'UPDATE'] as $operation) {
            DB::unprepared('CREATE TRIGGER '.self::CONSTRAINT.'_'.strtolower($operation).' BEFORE '.$operation.' ON soil_treatments FOR EACH ROW'
                ." WHEN NOT (NEW.setup_status <> 'completed' OR NEW.completed_step = 5)"
                ." BEGIN SELECT RAISE(ABORT, 'A completed soil treatment must have completed_step 5.'); END");
        }
    }

    /** Drops the constraint only; repaired rows keep completed_step 5. */
    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE soil_treatments DROP CONSTRAINT '.self::CONSTRAINT);

            return;
        }
        foreach (['insert', 'update'] as $operation) {
            DB::unprepared('DROP TRIGGER IF EXISTS '.self::CONSTRAINT.'_'.$operation);
        }
    }
};
