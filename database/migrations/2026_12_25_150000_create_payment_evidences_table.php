<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_evidences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contribution_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('period_number');
            $table->unsignedBigInteger('amount_cents')->default(0);
            $table->string('payment_method', 30)->default('bank_transfer'); // bank_transfer | cash | mobile_wallet | other
            $table->string('transaction_reference', 120)->nullable();
            $table->string('receipt_name', 255)->nullable();
            $table->string('receipt_mime', 100)->nullable();
            $table->string('receipt_path', 500)->nullable();
            $table->string('member_note', 500)->nullable();
            $table->string('status', 20)->default('pending'); // pending | accepted | rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();

            $table->index(['group_id', 'status']);
            $table->index(['group_id', 'user_id', 'period_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_evidences');
    }
};
