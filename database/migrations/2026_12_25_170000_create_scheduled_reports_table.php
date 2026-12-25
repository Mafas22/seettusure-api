<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('filter_member_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('report_type', 20); // daily | weekly | monthly | custom
            $table->date('period_start');
            $table->date('period_end');
            $table->boolean('is_automated')->default(false);
            $table->unsignedBigInteger('expected_cents')->default(0);
            $table->unsignedBigInteger('collected_cents')->default(0);
            $table->unsignedBigInteger('outstanding_cents')->default(0);
            $table->unsignedBigInteger('penalties_cents')->default(0);
            $table->unsignedInteger('overdue_count')->default(0);
            $table->decimal('collection_rate_percent', 5, 1)->default(0);
            $table->json('summary_data')->nullable();
            $table->timestamp('generated_at');
            $table->timestamps();

            $table->index(['group_id', 'report_type', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_reports');
    }
};
