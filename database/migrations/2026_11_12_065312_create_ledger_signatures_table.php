<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ledger_entry_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_key_id')->constrained()->restrictOnDelete();
            $table->string('role'); // member | organiser
            $table->text('signature'); // base64
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['ledger_entry_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_signatures');
    }
};