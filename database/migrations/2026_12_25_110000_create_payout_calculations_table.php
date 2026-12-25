<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payout_calculations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('calculated_by')->constrained('users')->cascadeOnDelete();
            $table->string('calculation_type', 30)->default('projection'); // projection | final_settlement
            $table->unsignedInteger('agreement_version')->default(1);
            $table->string('group_status', 20)->default('active');
            $table->unsignedSmallInteger('current_period')->default(1);
            $table->string('penalty_policy', 40)->default('pct_unpaid');
            $table->decimal('penalty_percent', 5, 2)->default(5.00);
            $table->unsignedBigInteger('total_paid_cents')->default(0);
            $table->unsignedBigInteger('total_late_fees_cents')->default(0);
            $table->unsignedBigInteger('total_penalties_cents')->default(0);
            $table->unsignedBigInteger('total_payout_cents')->default(0);
            $table->json('snapshot');
            $table->string('note', 500)->nullable();
            $table->timestamp('calculated_at')->useCurrent();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_calculations');
    }
};
