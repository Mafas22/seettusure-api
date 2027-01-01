<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add missing composite indexes for every filtered, searched, and sorted column
     * across groups, agreements, ledger, chat, notifications, keys, attestations, and proofs.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $statements = [
                'CREATE INDEX IF NOT EXISTS idx_group_user_user_role ON group_user (user_id, role)',
                'CREATE INDEX IF NOT EXISTS idx_group_user_user_group ON group_user (user_id, group_id)',
                'CREATE INDEX IF NOT EXISTS idx_groups_organizer_status ON groups (organizer_id, status)',
                'CREATE INDEX IF NOT EXISTS idx_agreements_group_status ON agreements (group_id, status)',
                'CREATE INDEX IF NOT EXISTS idx_member_keys_user_status ON member_keys (user_id, status)',
                'CREATE INDEX IF NOT EXISTS idx_ledger_entries_contribution ON ledger_entries (contribution_id)',
                'CREATE INDEX IF NOT EXISTS idx_ledger_verif_group_id ON ledger_verifications (group_id, id DESC)',
                'CREATE INDEX IF NOT EXISTS idx_pool_attest_group_id ON pool_attestations (group_id, id DESC)',
                'CREATE INDEX IF NOT EXISTS idx_payout_calc_group_id ON payout_calculations (group_id, id DESC)',
                'CREATE INDEX IF NOT EXISTS idx_chat_conv_user_group_upd ON chat_conversations (user_id, group_id, updated_at DESC)',
                'CREATE INDEX IF NOT EXISTS idx_chat_msg_conv_id ON chat_messages (chat_conversation_id, id)',
                'CREATE INDEX IF NOT EXISTS idx_app_notif_user_cat_created ON app_notifications (user_id, category, created_at DESC)',
                'CREATE INDEX IF NOT EXISTS idx_pay_evid_grp_usr_status_id ON payment_evidences (group_id, user_id, status, id DESC)',
            ];
            foreach ($statements as $sql) {
                DB::statement($sql);
            }
            return;
        }

        Schema::table('group_user', function (Blueprint $table) {
            $table->index(['user_id', 'role'], 'idx_group_user_user_role');
            $table->index(['user_id', 'group_id'], 'idx_group_user_user_group');
        });
        Schema::table('groups', function (Blueprint $table) {
            $table->index(['organizer_id', 'status'], 'idx_groups_organizer_status');
        });
        Schema::table('agreements', function (Blueprint $table) {
            $table->index(['group_id', 'status'], 'idx_agreements_group_status');
        });
        Schema::table('member_keys', function (Blueprint $table) {
            $table->index(['user_id', 'status'], 'idx_member_keys_user_status');
        });
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->index(['contribution_id'], 'idx_ledger_entries_contribution');
        });
        Schema::table('ledger_verifications', function (Blueprint $table) {
            $table->index(['group_id', 'id'], 'idx_ledger_verif_group_id');
        });
        Schema::table('pool_attestations', function (Blueprint $table) {
            $table->index(['group_id', 'id'], 'idx_pool_attest_group_id');
        });
        Schema::table('payout_calculations', function (Blueprint $table) {
            $table->index(['group_id', 'id'], 'idx_payout_calc_group_id');
        });
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->index(['user_id', 'group_id', 'updated_at'], 'idx_chat_conv_user_group_upd');
        });
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->index(['chat_conversation_id', 'id'], 'idx_chat_msg_conv_id');
        });
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->index(['user_id', 'category', 'created_at'], 'idx_app_notif_user_cat_created');
        });
        Schema::table('payment_evidences', function (Blueprint $table) {
            $table->index(['group_id', 'user_id', 'status', 'id'], 'idx_pay_evid_grp_usr_status_id');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $names = [
                'idx_group_user_user_role',
                'idx_group_user_user_group',
                'idx_groups_organizer_status',
                'idx_agreements_group_status',
                'idx_member_keys_user_status',
                'idx_ledger_entries_contribution',
                'idx_ledger_verif_group_id',
                'idx_pool_attest_group_id',
                'idx_payout_calc_group_id',
                'idx_chat_conv_user_group_upd',
                'idx_chat_msg_conv_id',
                'idx_app_notif_user_cat_created',
                'idx_pay_evid_grp_usr_status_id',
            ];
            foreach ($names as $name) {
                DB::statement("DROP INDEX IF EXISTS {$name}");
            }
            return;
        }

        Schema::table('group_user', function (Blueprint $table) {
            $table->dropIndex('idx_group_user_user_role');
            $table->dropIndex('idx_group_user_user_group');
        });
        Schema::table('groups', function (Blueprint $table) {
            $table->dropIndex('idx_groups_organizer_status');
        });
        Schema::table('agreements', function (Blueprint $table) {
            $table->dropIndex('idx_agreements_group_status');
        });
        Schema::table('member_keys', function (Blueprint $table) {
            $table->dropIndex('idx_member_keys_user_status');
        });
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropIndex('idx_ledger_entries_contribution');
        });
        Schema::table('ledger_verifications', function (Blueprint $table) {
            $table->dropIndex('idx_ledger_verif_group_id');
        });
        Schema::table('pool_attestations', function (Blueprint $table) {
            $table->dropIndex('idx_pool_attest_group_id');
        });
        Schema::table('payout_calculations', function (Blueprint $table) {
            $table->dropIndex('idx_payout_calc_group_id');
        });
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropIndex('idx_chat_conv_user_group_upd');
        });
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropIndex('idx_chat_msg_conv_id');
        });
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->dropIndex('idx_app_notif_user_cat_created');
        });
        Schema::table('payment_evidences', function (Blueprint $table) {
            $table->dropIndex('idx_pay_evid_grp_usr_status_id');
        });
    }
};
