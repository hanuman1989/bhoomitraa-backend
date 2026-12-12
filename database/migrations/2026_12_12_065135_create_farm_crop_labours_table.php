<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('farm_crop_labours', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('farm_crop_cycle_id')->constrained('farm_crop_cycles')->restrictOnDelete();
            $table->foreignId('activity_id')->nullable()->constrained('farm_crop_activities')->restrictOnDelete();
            $table->foreignId('labour_contact_id')->nullable()->constrained('labour_contacts')->restrictOnDelete();
            $table->foreignId('farm_crop_expense_id')->unique()->constrained('farm_crop_expenses')->restrictOnDelete();
            $table->date('work_date');
            $table->text('notes')->nullable();
            $table->index(['farm_crop_cycle_id', 'work_date']);
            $table->index('activity_id');
            $table->index(['labour_contact_id', 'work_date']);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('farm_crop_labours');
    }
};
