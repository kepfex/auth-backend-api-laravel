<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_day_id')->constrained('attendance_days')->restrictOnDelete();
            $table->foreignId('item_id')->constrained('attendance_closure_items')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('actor');
            $table->string('reason', 500);
            $table->string('event');
            $table->string('previous_status', 24);
            $table->string('result_status', 24);
            $table->json('previous_mark')->nullable();
            $table->json('result_mark');
            $table->dateTime('created_at');
            $table->index(['attendance_day_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_corrections');
    }
};
