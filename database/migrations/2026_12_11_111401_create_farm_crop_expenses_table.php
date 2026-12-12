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
        Schema::create('farm_crop_expenses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farm_crop_cycle_id')->constrained('farm_crop_cycles')->restrictOnDelete();
            $table->foreignId('activity_id')->nullable()->constrained('farm_crop_activities')->restrictOnDelete();
            $table->string('expense_category', 50);
            $table->decimal('amount', 12, 2);
            $table->date('expense_date');
            $table->text('notes')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['farm_crop_cycle_id', 'expense_date'], 'idx_expenses_cycle_date');
            $table->index(['activity_id'], 'idx_expenses_activity');
            $table->index(['farm_crop_cycle_id', 'expense_category'], 'idx_expenses_cycle_category');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('farm_crop_expenses');
    }
};
