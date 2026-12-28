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
            $table->string('member_code', 20)->nullable()->unique()->after('id');
        });

        // Backfill a unique User ID (e.g. SS-482913) for all existing users
        $existingIds = DB::table('users')->whereNull('member_code')->pluck('id');
        foreach ($existingIds as $id) {
            do {
                $code = 'SS-' . str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            } while (DB::table('users')->where('member_code', $code)->exists());

            DB::table('users')->where('id', $id)->update(['member_code' => $code]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['member_code']);
            $table->dropColumn('member_code');
        });
    }
};
