<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('sequence');
            $table->string('entry_type'); // contribution | correction | checkpoint | attestation
            $table->foreignId('contribution_id')->nullable()->constrained()->restrictOnDelete();
            $table->text('canonical_record'); // the exact text that was hashed and signed
            $table->char('record_hash', 64)->unique();
            $table->char('prev_hash', 64);
            $table->timestamp('created_at')->useCurrent(); // no updated_at: rows never change
            $table->unique(['group_id', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};