<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guardian_sessions', function (Blueprint $table) {
            // Las sesiones anteriores mantienen su expiración fija original.
            $table->dateTime('absolute_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        // No dejar credenciales extendidas bajo la política anterior al rollback.
        // Solo se revocan las sesiones que usan la nueva política (y sus dispositivos).
        DB::table('guardian_sessions')->whereNotNull('absolute_expires_at')->delete();
        Schema::table('guardian_sessions', function (Blueprint $table) {
            $table->dropColumn('absolute_expires_at');
        });
    }
};
