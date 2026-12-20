<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Seeds are addressed by id and deleted for good. */
return new class extends Migration
{
    public function up(): void
    {
        // Soft-deleted rows would become live again once the column is gone, so they must be resolved first.
        $trashed = DB::table('seeds')->whereNotNull('deleted_at')->count();
        if ($trashed > 0) {
            throw new RuntimeException("$trashed soft-deleted seed(s) exist. Remove them with their translations, images and files before running this migration.");
        }
        Schema::table('seeds', fn (Blueprint $table) => $table->dropUnique(['slug']));
        Schema::table('seeds', fn (Blueprint $table) => $table->dropColumn(['slug', 'deleted_at']));
    }

    public function down(): void
    {
        /**
         * Structure only; dropped slugs cannot be restored, so the column comes back nullable. Making it NOT NULL
         * would need change(), which rebuilds the table on SQLite and loses the seed CHECK triggers.
         */
        Schema::table('seeds', function (Blueprint $table): void {
            $table->string('slug', 220)->nullable()->unique()->after('crop_variety_id');
            $table->dateTime('deleted_at', 6)->nullable()->after('updated_at');
        });
    }
};
