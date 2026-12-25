<?php

namespace App\Console\Commands;

use App\Models\Group;
use App\Models\ScheduledReport;
use App\Services\SeettuCalculator;
use Illuminate\Console\Command;

class GenerateScheduledReports extends Command
{
    protected $signature = 'seettu:generate-reports {--type=weekly : weekly or monthly}';
    protected $description = 'Automatically generate weekly or monthly Seettu financial reports and notify organisers.';

    public function handle(SeettuCalculator $calculator): int
    {
        $type = $this->option('type') === 'monthly' ? 'monthly' : 'weekly';
        $now = now();
        $from = $type === 'monthly' ? $now->copy()->startOfMonth() : $now->copy()->startOfWeek();
        $to = $now->copy();

        $groups = Group::where('status', 'active')
            ->with(['organizer', 'members', 'contributions', 'agreement'])
            ->get();

        $created = 0;
        foreach ($groups as $group) {
            $exists = ScheduledReport::where('group_id', $group->id)
                ->where('report_type', $type)
                ->where('is_automated', true)
                ->whereDate('period_start', $from->toDateString())
                ->exists();

            if ($exists) {
                continue;
            }

            $data = $calculator->periodicReportData($group, $from, $to);
            $evc = $data['expected_vs_collected'];

            ScheduledReport::create([
                'group_id' => $group->id,
                'generated_by' => null,
                'filter_member_id' => null,
                'report_type' => $type,
                'period_start' => $from->toDateString(),
                'period_end' => $to->toDateString(),
                'is_automated' => true,
                'expected_cents' => $evc['overall_expected_cents'],
                'collected_cents' => $evc['overall_collected_cents'],
                'outstanding_cents' => $evc['overall_outstanding_cents'],
                'penalties_cents' => $evc['overall_penalties_cents'],
                'overdue_count' => $evc['overdue_count'],
                'collection_rate_percent' => $data['performance']['collection_rate_percent'],
                'summary_data' => $data,
                'generated_at' => $now,
            ]);

            if ($group->organizer) {
                $label = ucfirst($type);
                $group->organizer->appNotifications()->create([
                    'group_id' => $group->id,
                    'title' => "{$label} Financial Report Ready",
                    'message' => "Your automated {$type} report for '{$group->name}' ({$from->toDateString()} to {$to->toDateString()}) is ready. Collected so far: Rs. "
                        . number_format($evc['overall_collected_cents'] / 100, 2) . '.',
                ]);
            }

            $created++;
        }

        $this->info("Generated {$created} automated {$type} report(s).");
        return self::SUCCESS;
    }
}
