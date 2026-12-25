<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disputes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 40); // contribution | penalty | payout | payment_verification
            $table->string('reference_label', 120)->nullable();
            $table->string('subject', 180);
            $table->text('description');
            $table->string('status', 30)->default('open'); // open | under_review | resolved | dismissed
            $table->text('organizer_response')->nullable();
            $table->text('resolution_summary')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['group_id', 'status']);
            $table->index(['group_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disputes');
    }
};
