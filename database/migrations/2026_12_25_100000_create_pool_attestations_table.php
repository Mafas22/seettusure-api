<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pool_attestations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ledger_entry_id')->constrained('ledger_entries')->restrictOnDelete();
            $table->unsignedSmallInteger('period_number');
            $table->unsignedBigInteger('recorded_pool_cents');
            $table->unsignedBigInteger('attested_pool_cents');
            $table->bigInteger('mismatch_cents')->default(0); // attested - recorded
            $table->string('status', 20)->default('confirmed'); // confirmed | mismatch
            $table->string('note', 500)->nullable();
            $table->timestamp('attested_at')->useCurrent();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pool_attestations');
    }
};
