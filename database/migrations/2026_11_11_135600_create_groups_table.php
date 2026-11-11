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
    Schema::create('groups', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->foreignId('organizer_id')->constrained('users')->onDelete('cascade');
        $table->decimal('monthly_amount', 15, 2); // e.g., 10000.00 LKR
        $table->integer('duration_months'); // e.g., 10 months
        $table->string('status')->default('active'); // active, completed
        $table->timestamps();
    });
}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('groups');
    }
};
