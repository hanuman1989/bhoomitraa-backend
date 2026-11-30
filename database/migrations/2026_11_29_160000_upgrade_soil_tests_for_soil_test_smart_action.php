<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Moves the legacy `soil_tests` table (one column per nutrient, a single report file) to the Soil
 * Test smart action schema (SRS §11–12): report and sample metadata in `soil_tests`, one row per
 * measured parameter in `soil_test_results`.
 *
 * Existing rows keep their ids, dates, lab details, files and review metadata. Each stored nutrient
 * becomes a result row with its original value and unit; a unit that cannot be read stays NULL and
 * is never guessed. Legacy rows never recorded where the sample came from, so their area is unknown.
 */
return new class extends Migration
{
    /** The legacy nutrient columns, which are also the new parameter codes. */
    private const PARAMETERS = ['soil_ph', 'electrical_conductivity', 'organic_carbon', 'nitrogen', 'phosphorus', 'potassium',
        'sulphur', 'zinc', 'iron', 'copper', 'manganese', 'boron'];

    /** Legacy unit text (the former config `farm_crops.soil_measurement_units`) → unit code. */
    private const UNITS = ['pH' => 'unitless', 'percent' => 'percent', 'dS/m' => 'ds_m', 'mS/cm' => 'ms_cm', 'g/kg' => 'g_kg',
        'kg/ha' => 'kg_ha', 'mg/kg' => 'mg_kg', 'ppm' => 'ppm'];

    public function up(): void
    {
        // The key to soil_tests is added last (below): SQLite rebuilds soil_tests while its columns
        // change, which would otherwise cascade-delete the copied results.
        Schema::create('soil_test_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('soil_test_id');
            $table->string('parameter_code', 50);
            $table->string('reported_value', 100);
            $table->decimal('numeric_value', 16, 6)->nullable();
            $table->string('qualifier', 10)->nullable();
            $table->string('unit_code', 30)->nullable();
            $table->string('reporting_basis', 80)->nullable();
            $table->string('test_method', 150)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['soil_test_id', 'parameter_code']);
            $table->index('parameter_code');
        });

        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->string('area_scope', 20)->default('unknown')->after('farm_crop_cycle_id');
            $table->json('area_snapshot')->nullable()->after('area_scope');
            $table->string('sample_reference', 100)->nullable()->after('report_number');
            $table->decimal('sample_depth_from_cm', 8, 2)->unsigned()->nullable()->after('sample_reference');
            $table->decimal('sample_depth_to_cm', 8, 2)->unsigned()->nullable()->after('sample_depth_from_cm');
            $table->json('report_files')->nullable()->after('sample_depth_to_cm');
            $table->foreignId('reviewed_by')->nullable()->after('verification_status')->constrained('admin_users')->restrictOnDelete();
            $table->dateTime('reviewed_at', 6)->nullable()->after('reviewed_by');
            $table->text('review_note')->nullable()->after('reviewed_at');
        });
        // The test date may be unknown; the upload date is never used in its place.
        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->date('test_date')->nullable()->change();
        });

        DB::table('soil_tests')->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                $this->copyLegacyRow($row);
            }
        });

        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->dropForeign(['verified_by']);
            $table->dropForeign(['farm_crop_cycle_id']);
        });
        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->dropColumn([...self::PARAMETERS, 'measurement_units', 'report_file', 'sample_depth_cm', 'verified_by', 'verified_at']);
        });
        // A report belongs to the farm: deleting its original crop keeps the report (SRS §11.1).
        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->foreign('farm_crop_cycle_id')->references('id')->on('farm_crop_cycles')->nullOnDelete();
            $table->index(['farm_id', 'test_date']);
            $table->index(['verification_status', 'created_at']);
        });
        Schema::table('soil_test_results', function (Blueprint $table): void {
            $table->foreign('soil_test_id')->references('id')->on('soil_tests')->cascadeOnDelete();
        });
    }

    /**
     * Restores the legacy columns and copies back what they can hold: plain numbers with their
     * unit, the first report file, the deepest sample depth and the review metadata. Qualified or
     * text results, a basis or method, and extra files have no legacy column and are dropped.
     */
    public function down(): void
    {
        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->decimal('sample_depth_cm', 8, 2)->nullable()->after('report_number');
            $previous = 'sample_depth_cm';
            foreach (self::PARAMETERS as $parameter) {
                $table->decimal($parameter, 14, 4)->nullable()->after($previous);
                $previous = $parameter;
            }
            $table->json('measurement_units')->nullable()->after('boron');
            $table->string('report_file', 500)->nullable()->after('measurement_units');
            $table->foreignId('verified_by')->nullable()->after('verification_status')->constrained('admin_users')->nullOnDelete();
            $table->dateTime('verified_at', 6)->nullable()->after('verified_by');
        });

        $units = array_flip(self::UNITS);
        DB::table('soil_tests')->orderBy('id')->chunkById(100, function ($rows) use ($units): void {
            foreach ($rows as $row) {
                $results = DB::table('soil_test_results')->where('soil_test_id', $row->id)->where('qualifier', 'eq')->get();
                $files = json_decode($row->report_files ?? 'null', true) ?: [];
                DB::table('soil_tests')->where('id', $row->id)->update([
                    ...$results->mapWithKeys(fn ($result): array => [$result->parameter_code => $result->numeric_value])->all(),
                    'measurement_units' => $results->isEmpty() ? null : json_encode($results
                        ->mapWithKeys(fn ($result): array => [$result->parameter_code => $units[$result->unit_code] ?? null])->filter()->all()),
                    'report_file' => $files[0]['storage_key'] ?? null,
                    'sample_depth_cm' => $row->sample_depth_to_cm ?? $row->sample_depth_from_cm,
                    'verified_by' => $row->reviewed_by,
                    'verified_at' => $row->reviewed_at,
                ]);
            }
        });

        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->dropForeign(['reviewed_by']);
            $table->dropForeign(['farm_crop_cycle_id']);
            $table->dropIndex(['farm_id', 'test_date']);
            $table->dropIndex(['verification_status', 'created_at']);
        });
        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->dropColumn(['area_scope', 'area_snapshot', 'sample_reference', 'sample_depth_from_cm', 'sample_depth_to_cm',
                'report_files', 'reviewed_by', 'reviewed_at', 'review_note']);
        });
        // test_date stays nullable: a report saved without a date has no value to restore.
        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->foreign('farm_crop_cycle_id')->references('id')->on('farm_crop_cycles')->restrictOnDelete();
        });
        Schema::dropIfExists('soil_test_results');
    }

    private function copyLegacyRow(object $row): void
    {
        $units = json_decode($row->measurement_units ?? 'null', true) ?: [];
        $results = [];
        foreach (self::PARAMETERS as $parameter) {
            if ($row->$parameter === null) {
                continue;
            }
            // pH has no unit by definition; any other unit is only what the legacy row recorded.
            $unit = $parameter === 'soil_ph' ? 'unitless' : (self::UNITS[$units[$parameter] ?? ''] ?? null);
            $results[] = ['soil_test_id' => $row->id, 'parameter_code' => $parameter, 'reported_value' => $this->plainNumber((string) $row->$parameter),
                'numeric_value' => $row->$parameter, 'qualifier' => 'eq', 'unit_code' => $unit,
                'created_at' => $row->created_at, 'updated_at' => $row->updated_at];
        }
        if ($results !== []) {
            DB::table('soil_test_results')->insert($results);
        }

        DB::table('soil_tests')->where('id', $row->id)->update([
            'report_files' => $row->report_file === null ? null : json_encode([$this->fileRef($row->report_file)]),
            'sample_depth_to_cm' => $row->sample_depth_cm,
            'reviewed_by' => $row->verified_by,
            'reviewed_at' => $row->verified_at,
        ]);
    }

    /** The stored decimal without trailing zeros, e.g. "7.4000" → "7.4". */
    private function plainNumber(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /** @return array{id: string, storage_key: string, mime_type: ?string, size: ?int, name: string} */
    private function fileRef(string $path): array
    {
        $disk = Storage::disk(config('farm_crops.soil_reports_disk', 'private'));
        $exists = $disk->exists($path);

        return ['id' => (string) Str::uuid(), 'storage_key' => $path, 'mime_type' => $exists ? $disk->mimeType($path) : null,
            'size' => $exists ? $disk->size($path) : null, 'name' => basename($path)];
    }
};
