<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guardian_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_guardian_id')->constrained('student_guardians')->cascadeOnDelete();
            $table->foreignId('attendance_mark_id')->constrained('attendance_marks')->cascadeOnDelete();
            $table->string('event');
            $table->dateTime('recorded_at');
            $table->dateTime('read_at')->nullable();
            $table->unique(['student_guardian_id', 'attendance_mark_id'], 'guardian_notice_once');
            $table->index(['student_guardian_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guardian_notices');
    }
};
