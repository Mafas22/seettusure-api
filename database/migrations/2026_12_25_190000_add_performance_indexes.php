<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add composite database indexes for high-traffic queries (dashboard, ledger, notifications, contributions).
     */
    public function up(): void
    {
        Schema::table('contributions', function (Blueprint $table) {
            $table->index(['group_id', 'user_id', 'period_number'], 'idx_contrib_group_user_period');
            $table->index(['group_id', 'confirmed_at'], 'idx_contrib_group_confirmed');
        });

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->index(['group_id', 'sequence'], 'idx_ledger_group_seq');
        });

        Schema::table('app_notifications', function (Blueprint $table) {
            $table->index(['user_id', 'is_read', 'created_at'], 'idx_notif_user_read_created');
        });

        Schema::table('group_user', function (Blueprint $table) {
            $table->index(['group_id', 'participation_status'], 'idx_group_user_status');
        });
    }

    public function down(): void
    {
        Schema::table('contributions', function (Blueprint $table) {
            $table->dropIndex('idx_contrib_group_user_period');
            $table->dropIndex('idx_contrib_group_confirmed');
        });
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropIndex('idx_ledger_group_seq');
        });
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->dropIndex('idx_notif_user_read_created');
        });
        Schema::table('group_user', function (Blueprint $table) {
            $table->dropIndex('idx_group_user_status');
        });
    }
};
