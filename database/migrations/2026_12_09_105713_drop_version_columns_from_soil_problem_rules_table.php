<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soil_problem_rules', function (Blueprint $table) {
            $table->dropForeign(['previous_rule_id']);
            $table->dropUnique(['previous_rule_id']);
            $table->dropColumn(['previous_rule_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::table('soil_problem_rules', function (Blueprint $table) {
            $table->unsignedSmallInteger('version')->default(1);
            $table->foreignId('previous_rule_id')->nullable()->unique()
                ->constrained('soil_problem_rules')->restrictOnDelete();
        });
    }
};
