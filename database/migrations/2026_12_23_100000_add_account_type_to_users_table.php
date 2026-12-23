<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('account_type', 20)->default('member')->after('phone');
        });

        // Any existing user who already organises a group becomes an organizer account automatically
        DB::table('users')
            ->whereIn('id', DB::table('groups')->select('organizer_id'))
            ->update(['account_type' => 'organizer']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('account_type');
        });
    }
};
