<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('penalty_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contribution_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('period_number')->nullable();
            $table->string('penalty_type', 40); // late_fee | overdue_fee | final_two_missed | early_exit
            $table->unsignedBigInteger('amount_cents')->default(0);
            $table->string('status', 30)->default('outstanding'); // outstanding | settled | waived
            $table->string('rule_applied', 255);
            $table->text('explanation');
            $table->unsignedInteger('agreement_version')->default(1);
            $table->timestamp('applied_at');
            $table->timestamp('settled_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution_note', 500)->nullable();
            $table->timestamps();

            $table->index(['group_id', 'user_id', 'penalty_type']);
            $table->index(['group_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('penalty_records');
    }
};
