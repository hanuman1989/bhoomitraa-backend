<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('farm_crop_expense_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farm_crop_expense_id')->constrained('farm_crop_expenses')->cascadeOnDelete();
            $table->string('image', 500);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->index(['farm_crop_expense_id', 'sort_order'], 'idx_expense_attachments_expense_sort');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('farm_crop_expense_attachments');
    }
};
