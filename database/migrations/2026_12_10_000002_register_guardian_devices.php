<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guardian_sessions', function (Blueprint $table) {
            $table->char('installation_hash', 64)->nullable()->unique();
        });
        Schema::create('guardian_push_devices', function (Blueprint $table) {
            $table->foreignUuid('session_id')->primary()->constrained('guardian_sessions')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->text('fcm_token');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guardian_push_devices');
        Schema::table('guardian_sessions', function (Blueprint $table) {
            $table->dropUnique(['installation_hash']);
            $table->dropColumn('installation_hash');
        });
    }
};
