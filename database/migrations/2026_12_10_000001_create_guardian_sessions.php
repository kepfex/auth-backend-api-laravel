<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guardian_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guardian_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('generation');
            $table->dateTime('expires_at')->index();
        });

        Schema::create('guardian_refresh_tokens', function (Blueprint $table) {
            $table->char('digest', 64)->primary();
            $table->foreignUuid('session_id')->constrained('guardian_sessions')->cascadeOnDelete();
            $table->unsignedInteger('generation');
            $table->unique(['session_id', 'generation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guardian_refresh_tokens');
        Schema::dropIfExists('guardian_sessions');
    }
};
