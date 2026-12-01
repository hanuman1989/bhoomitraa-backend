<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Soil Test report extraction (SRS v3.0): the reading state of a report on `soil_tests`, and where
 * each saved result came from on `soil_test_results`. Additive only: existing reports start as
 * `not_requested` and existing results as `legacy_unknown`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->string('extraction_status', 30)->default('not_requested')->after('report_files');
            $table->json('extraction_result')->nullable()->after('extraction_status');
            $table->string('extraction_model', 100)->nullable()->after('extraction_result');
            $table->string('extraction_error', 100)->nullable()->after('extraction_model');
            $table->dateTime('extracted_at', 6)->nullable()->after('extraction_error');
            $table->unsignedSmallInteger('extraction_attempts')->default(0)->after('extracted_at');
            $table->index(['extraction_status', 'updated_at']);
        });

        Schema::table('soil_test_results', function (Blueprint $table): void {
            $table->string('entry_source', 30)->default('legacy_unknown')->after('test_method');
            $table->json('source_reference')->nullable()->after('entry_source');
            $table->dateTime('confirmed_at', 6)->nullable()->after('source_reference');
        });
    }

    public function down(): void
    {
        Schema::table('soil_test_results', function (Blueprint $table): void {
            $table->dropColumn(['entry_source', 'source_reference', 'confirmed_at']);
        });

        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->dropIndex(['extraction_status', 'updated_at']);
        });
        Schema::table('soil_tests', function (Blueprint $table): void {
            $table->dropColumn(['extraction_status', 'extraction_result', 'extraction_model', 'extraction_error', 'extracted_at', 'extraction_attempts']);
        });
    }
};
