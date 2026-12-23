<?php

use App\Models\Agreement;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1)->after('group_id');
            $table->string('title')->default('Digital Seettu Agreement')->after('version');
            $table->string('status', 30)->default('active')->after('title'); // active | pending_approval | superseded | rejected
            $table->json('schedule_rules')->nullable()->after('status');
            $table->json('late_fee_rules')->nullable()->after('payout_rules');
            $table->text('change_note')->nullable()->after('walkout_rules');
            $table->char('terms_hash', 64)->nullable()->after('change_note');
            $table->foreignId('created_by')->nullable()->after('terms_hash')->constrained('users')->nullOnDelete();
            $table->timestamp('effective_at')->nullable()->after('created_by');
            $table->unique(['group_id', 'version']);
        });

        Schema::create('agreement_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agreement_id')->constrained('agreements')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('decision', 20)->default('accepted'); // accepted | rejected
            $table->string('comment', 500)->nullable();
            $table->timestamp('decided_at')->useCurrent();
            $table->timestamps();
            $table->unique(['agreement_id', 'user_id']);
        });

        // Backfill existing agreements to rich v1 format and record organiser acceptance
        $agreements = DB::table('agreements')->get();
        foreach ($agreements as $a) {
            $group = DB::table('groups')->where('id', $a->group_id)->first();
            if (! $group) {
                continue;
            }

            $isWeekly = ($group->frequency ?? 'monthly') === 'weekly';
            $scheduleRules = [
                'contribution_cents' => (int) $group->contribution_cents,
                'frequency' => $group->frequency ?? 'monthly',
                'duration_periods' => (int) $group->duration_months,
                'start_date' => $group->start_date,
                'end_date' => $group->end_date,
                'due_day_note' => $isWeekly
                    ? 'Due every 7 days starting from the group start date.'
                    : 'Due monthly on the start-date anniversary.',
            ];

            $existingPayout = json_decode($a->payout_rules ?? '{}', true) ?: [];
            $payoutRules = array_merge([
                'payout_type' => 'end_of_term',
                'require_all_dues_settled' => true,
                'payout_release_days' => 3,
                'conditions_note' => 'No early payouts. Every member receives final settlement at the end of the agreement term.',
            ], $existingPayout);

            $lateFeeRules = [
                'grace_days' => $isWeekly ? 2 : 5,
                'late_fee_percent' => 2.0,
            ];

            $existingPenalty = json_decode($a->penalty_rules ?? '{}', true) ?: [];
            $penaltyRules = [
                'policy' => $existingPenalty['policy'] ?? 'pct_unpaid',
                'amount' => (float) ($existingPenalty['amount'] ?? 5),
                'still_paid_at_end' => true,
            ];

            $walkoutRules = [
                'refund' => true,
                'walkout_penalty_policy' => 'same_as_default',
                'walkout_penalty_percent' => (float) ($penaltyRules['amount'] ?? 5),
                'notice_days' => 14,
                'payout_timing' => 'end_of_term',
            ];

            $hashPayload = json_encode([
                'group_id' => (int) $group->id,
                'version' => 1,
                'schedule_rules' => $scheduleRules,
                'payout_rules' => $payoutRules,
                'late_fee_rules' => $lateFeeRules,
                'penalty_rules' => $penaltyRules,
                'walkout_rules' => $walkoutRules,
            ], JSON_UNESCAPED_SLASHES);
            $termsHash = hash('sha256', $hashPayload);

            DB::table('agreements')->where('id', $a->id)->update([
                'version' => 1,
                'title' => 'Initial Seettu Agreement (v1)',
                'status' => 'active',
                'schedule_rules' => json_encode($scheduleRules),
                'payout_rules' => json_encode($payoutRules),
                'late_fee_rules' => json_encode($lateFeeRules),
                'penalty_rules' => json_encode($penaltyRules),
                'walkout_rules' => json_encode($walkoutRules),
                'change_note' => 'Initial agreement created with the group.',
                'terms_hash' => $termsHash,
                'created_by' => $group->organizer_id,
                'effective_at' => $a->created_at ?? now(),
            ]);

            DB::table('agreement_acceptances')->updateOrInsert(
                ['agreement_id' => $a->id, 'user_id' => $group->organizer_id],
                [
                    'decision' => 'accepted',
                    'comment' => 'Created and approved by organiser.',
                    'decided_at' => $a->created_at ?? now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agreement_acceptances');

        Schema::table('agreements', function (Blueprint $table) {
            $table->dropUnique(['group_id', 'version']);
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn([
                'version',
                'title',
                'status',
                'schedule_rules',
                'late_fee_rules',
                'change_note',
                'terms_hash',
                'effective_at',
            ]);
        });
    }
};
