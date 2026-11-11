<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
{
    Schema::create('contributions', function (Blueprint $table) {
        $table->id();
        $table->foreignId('group_id')->constrained()->onDelete('cascade');
        $table->foreignId('user_id')->constrained()->onDelete('cascade');
        $table->integer('month_number'); 
        $table->decimal('amount', 15, 2);
        $table->string('status')->default('pending'); // pending, confirmed, late
        
        // Research Contribution 1 Fields (Cryptographic Ledger)
        $table->string('record_hash')->unique(); // SHA-256 of this record
        $table->string('previous_hash')->nullable(); // Hash of the previous record
        $table->text('signature'); // Ed25519 signature from the member
        $table->text('public_key'); // The member's public key at time of signing

        $table->timestamps();
    });
}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contributions');
    }
};
