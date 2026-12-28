<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_evidences', function (Blueprint $table) {
            $table->text('signature')->nullable();
            $table->string('signed_at', 40)->nullable();
            $table->text('canonical_record')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_evidences', function (Blueprint $table) {
            $table->dropColumn(['signature', 'signed_at', 'canonical_record']);
        });
    }
};
