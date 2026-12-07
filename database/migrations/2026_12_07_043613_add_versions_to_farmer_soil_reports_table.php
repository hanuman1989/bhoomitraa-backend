<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Soil Reports become versioned: "Update report" adds a new revision and keeps the previous one,
     * marked superseded. Exactly one version per assessment is current (`current_slot = 1`); superseded
     * versions have NULL there, which a unique index allows any number of times.
     */
    public function up(): void
    {
        Schema::table('farmer_soil_reports', function (Blueprint $table): void {
            $table->unsignedSmallInteger('revision')->default(1)->after('farm_crop_cycle_id');
            $table->unsignedTinyInteger('current_slot')->nullable()->after('revision');
            $table->dateTime('superseded_at', 6)->nullable()->after('current_slot');
            $table->char('content_hash', 64)->nullable()->after('snapshot');
        });
        DB::table('farmer_soil_reports')->select(['id', 'snapshot'])->chunkById(100, function ($reports): void {
            foreach ($reports as $report) {
                DB::table('farmer_soil_reports')->where('id', $report->id)
                    ->update(['current_slot' => 1, 'content_hash' => $this->hash(json_decode($report->snapshot, true, 512, JSON_THROW_ON_ERROR))]);
            }
        });
        Schema::table('farmer_soil_reports', function (Blueprint $table): void {
            $table->char('content_hash', 64)->nullable(false)->change();
        });
        // The new keys start with the assessment id, so they back its foreign key before the old key is dropped.
        Schema::table('farmer_soil_reports', function (Blueprint $table): void {
            $table->unique(['farmer_soil_assessment_id', 'current_slot'], 'uq_farmer_soil_report_current');
            $table->unique(['farmer_soil_assessment_id', 'revision'], 'uq_farmer_soil_report_revision');
        });
        Schema::table('farmer_soil_reports', function (Blueprint $table): void {
            $table->dropUnique('farmer_soil_reports_farmer_soil_assessment_id_unique');
        });
    }

    /** Possible only while every assessment still has a single report. */
    public function down(): void
    {
        $versioned = DB::table('farmer_soil_reports')->select('farmer_soil_assessment_id')
            ->groupBy('farmer_soil_assessment_id')->havingRaw('COUNT(*) > 1')->exists();
        if ($versioned) {
            throw new RuntimeException('Cannot roll back farmer_soil_reports versions: some assessments have more than one report version. '
                .'Delete the superseded versions (current_slot IS NULL) first.');
        }
        Schema::table('farmer_soil_reports', function (Blueprint $table): void {
            $table->unique('farmer_soil_assessment_id');
        });
        Schema::table('farmer_soil_reports', function (Blueprint $table): void {
            $table->dropUnique('uq_farmer_soil_report_revision');
            $table->dropUnique('uq_farmer_soil_report_current');
        });
        Schema::table('farmer_soil_reports', function (Blueprint $table): void {
            $table->dropColumn(['revision', 'current_slot', 'superseded_at', 'content_hash']);
        });
    }

    /**
     * The same canonical hash as SoilReportBuilder::canonicalHash(), copied so this migration never
     * changes with application code: keys sorted at every level, list order kept.
     *
     * @param  array<array-key, mixed>  $snapshot
     */
    private function hash(array $snapshot): string
    {
        $canonical = function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) {
                return $value;
            }
            $value = array_map($canonical, $value);
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return $value;
        };

        return hash('sha256', json_encode($canonical($snapshot), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
};
