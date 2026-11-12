<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('period_number');
            $table->date('due_date');
            $table->unsignedBigInteger('amount_cents');
            $table->string('status')->default('unpaid'); // unpaid | submitted | confirmed | rejected
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['group_id', 'user_id', 'period_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contributions');
    }
};