<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 30)->default('server'); // server | client_independent
            $table->boolean('valid');
            $table->unsignedInteger('entry_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->char('head_hash', 64);
            $table->string('summary_note', 500)->nullable();
            $table->timestamp('verified_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_verifications');
    }
};
