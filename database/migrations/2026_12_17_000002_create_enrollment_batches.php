<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key')->unique();
            $table->string('type', 24);
            $table->string('status', 24)->default('draft');
            $table->foreignId('import_batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('source_grade_section_id')->nullable()->constrained('grade_sections')->restrictOnDelete();
            $table->foreignId('academic_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('grade_section_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('enrollment_date')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['created_by', 'status', 'academic_year_id']);
        });

        Schema::create('enrollment_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_enrollment_id')->nullable()->constrained('enrollments')->restrictOnDelete();
            $table->foreignId('grade_section_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('enrollment_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('decision', 24)->default('pending');
            $table->string('status', 24)->default('pending');
            $table->json('errors')->nullable();
            $table->timestamps();
            $table->unique(['enrollment_batch_id', 'student_id'], 'batch_student_unique');
            $table->index(['enrollment_batch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollment_batch_items');
        Schema::dropIfExists('enrollment_batches');
    }
};
