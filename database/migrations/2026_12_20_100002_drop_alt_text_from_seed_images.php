<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seed_images', fn (Blueprint $table) => $table->dropColumn('alt_text'));
    }

    public function down(): void
    {
        /** Structure only; dropped alt text cannot be restored without a backup. */
        Schema::table('seed_images', fn (Blueprint $table) => $table->string('alt_text', 255)->nullable()->after('image_path'));
    }
};
