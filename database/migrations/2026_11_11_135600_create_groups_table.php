<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('organizer_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('contribution_cents'); // whole cents, never decimals
            $table->integer('duration_months'); // e.g. 10 months
            $table->string('status')->default('active'); // active | completed
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('groups');
    }
};