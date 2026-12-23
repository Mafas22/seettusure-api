<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->string('frequency', 20)->default('monthly')->after('contribution_cents');
            $table->date('end_date')->nullable()->after('start_date');
        });

        Schema::table('group_user', function (Blueprint $table) {
            $table->string('participation_status', 20)->default('active')->after('role');
        });

        // Backfill start_date and end_date for any existing groups
        $groups = DB::table('groups')->get();
        foreach ($groups as $g) {
            $start = $g->start_date
                ? Carbon::parse($g->start_date)->startOfDay()
                : Carbon::parse($g->created_at)->startOfDay();
            $end = ($g->frequency ?? 'monthly') === 'weekly'
                ? $start->copy()->addWeeks((int) $g->duration_months)
                : $start->copy()->addMonthsNoOverflow((int) $g->duration_months);

            DB::table('groups')->where('id', $g->id)->update([
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('group_user', function (Blueprint $table) {
            $table->dropColumn('participation_status');
        });

        Schema::table('groups', function (Blueprint $table) {
            $table->dropColumn(['frequency', 'end_date']);
        });
    }
};
