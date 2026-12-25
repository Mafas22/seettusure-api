<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('early_exit_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 30)->default('pending'); // pending | approved | rejected | cancelled
            $table->text('reason')->nullable();
            $table->unsignedInteger('agreement_version')->default(1);
            $table->unsignedSmallInteger('notice_days_required')->default(0);
            $table->boolean('walkout_refund_allowed')->default(true);
            $table->unsignedSmallInteger('paid_periods')->default(0);
            $table->unsignedSmallInteger('remaining_periods')->default(0);
            $table->unsignedBigInteger('expected_cents')->default(0);
            $table->unsignedBigInteger('paid_cents')->default(0);
            $table->unsignedBigInteger('remaining_obligation_cents')->default(0);
            $table->unsignedBigInteger('late_fees_cents')->default(0);
            $table->unsignedBigInteger('penalty_cents')->default(0);
            $table->unsignedBigInteger('retained_in_group_cents')->default(0);
            $table->unsignedBigInteger('final_settlement_cents')->default(0);
            $table->date('payout_release_date')->nullable();
            $table->string('rule_applied', 255);
            $table->text('explanation');
            $table->json('breakdown')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('organizer_note', 500)->nullable();
            $table->timestamps();

            $table->index(['group_id', 'status']);
            $table->index(['group_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('early_exit_requests');
    }
};
