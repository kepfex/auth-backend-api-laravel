<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key')->unique();
            $table->string('type', 32);
            $table->string('status', 24)->default('uploaded');
            $table->string('original_name');
            $table->string('private_path')->nullable();
            $table->char('file_hash', 64)->index();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->json('summary')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('purge_at')->nullable()->index();
            $table->timestamps();
            $table->index(['created_by', 'status', 'created_at']);
        });

        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained()->cascadeOnDelete();
            $table->string('sheet', 31);
            $table->unsignedInteger('row_number');
            $table->string('status', 24)->default('pending');
            $table->longText('encrypted_payload')->nullable();
            $table->json('errors')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
            $table->unique(['import_batch_id', 'sheet', 'row_number']);
            $table->index(['import_batch_id', 'status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('import_batches');
    }
};
