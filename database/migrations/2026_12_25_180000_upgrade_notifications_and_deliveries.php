<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('app_notifications', 'category')) {
            Schema::table('app_notifications', function (Blueprint $table) {
                $table->string('category', 40)->default('general')->after('group_id');
            });
        }

        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 40);
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'category']);
        });

        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('group_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 40)->default('general');
            $table->string('channel', 30); // in_app | push_fcm | (future: whatsapp)
            $table->string('dedupe_key', 160)->nullable();
            $table->string('title', 255);
            $table->text('message');
            $table->string('status', 20)->default('pending'); // sent | failed | skipped
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('next_retry_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'next_retry_at']);
            $table->index(['dedupe_key', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('notification_preferences');
        if (Schema::hasColumn('app_notifications', 'category')) {
            Schema::table('app_notifications', function (Blueprint $table) {
                $table->dropColumn('category');
            });
        }
    }
};
