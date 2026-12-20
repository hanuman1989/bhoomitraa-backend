<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Optional source of a recommendation; a source in use cannot be deleted (as in soil_test_standards). */
    public function up(): void
    {
        Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
            $table->foreignId('knowledge_source_id')->nullable()->after('irrigation_condition')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fertilizer_recommendations', function (Blueprint $table): void {
            $table->dropForeign(['knowledge_source_id']);
            $table->dropColumn('knowledge_source_id');
        });
    }
};
