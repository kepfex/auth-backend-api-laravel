<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_closure_runs', function (Blueprint $table) {
            $table->id();
            $table->date('attendance_date');
            $table->foreignId('grade_section_id')->nullable()->constrained('grade_sections')->restrictOnDelete();
            $table->foreignId('executed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('source', 24);
            $table->string('status', 32);
            $table->dateTime('started_at', 3);
            $table->dateTime('finished_at', 3)->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            foreach (['total_enrollments', 'present_count', 'partial_count', 'absent_count',
                'skipped_count', 'review_count', 'failed_count'] as $counter) {
                $table->unsignedInteger($counter)->default(0);
            }
            $table->string('error_code', 64)->nullable();
            $table->index(['attendance_date', 'grade_section_id'], 'closure_date_room');
            $table->index(['status', 'started_at'], 'closure_status_start');
        });

        Schema::create('attendance_closure_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('attendance_closure_runs')->restrictOnDelete();
            // Identificadores históricos. Incluso una matrícula eliminada durante el lote debe poder auditarse.
            $table->unsignedBigInteger('enrollment_id');
            $table->unsignedBigInteger('grade_section_id');
            $table->string('outcome', 24);
            $table->string('reason', 64)->nullable();
            $table->boolean('requires_review')->default(false);
            $table->dateTime('recorded_at', 3);
            $table->unique(['run_id', 'enrollment_id'], 'closure_run_enrollment');
            $table->index(['run_id', 'outcome'], 'closure_run_outcome');
            $table->index(['enrollment_id', 'run_id'], 'closure_enrollment_history');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_closure_items');
        Schema::dropIfExists('attendance_closure_runs');
    }
};
