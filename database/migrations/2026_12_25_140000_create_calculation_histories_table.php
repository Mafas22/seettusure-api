<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calculation_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('calculation_type', 40)->default('full_summary'); // full_summary | settlement | walkout | simulation
            $table->unsignedInteger('agreement_version')->default(1);
            $table->boolean('validated_against_agreement')->default(true);
            $table->unsignedBigInteger('total_contributions_cents')->default(0);
            $table->unsignedBigInteger('outstanding_balance_cents')->default(0);
            $table->unsignedBigInteger('total_penalties_cents')->default(0);
            $table->unsignedBigInteger('total_payout_cents')->default(0);
            $table->string('summary_note', 500)->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['group_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calculation_histories');
    }
};
