<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_days', function (Blueprint $table) {
            $table->dateTime('closed_at')->nullable();
            $table->string('closure_source', 24)->nullable();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->index(['date', 'closed_at'], 'attendance_days_date_closed_index');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_days', function (Blueprint $table) {
            $table->dropIndex('attendance_days_date_closed_index');
            $table->dropForeign(['closed_by_user_id']);
            $table->dropColumn(['closed_by_user_id', 'closure_source', 'closed_at']);
        });
    }
};
