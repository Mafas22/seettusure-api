<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Models\ScheduledReport;
use App\Services\SeettuCalculator;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ScheduledReportController extends Controller
{
    /**
     * View live daily/weekly/monthly/custom report with member & group filters,
     * plus history of automatically generated & saved reports.
     */
    public function index(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions.ledgerEntry', 'agreement', 'organizer'])
            ->findOrFail($groupId);

        // Auto-ensure current week & current month automated reports exist for active groups
        $this->ensureCurrentAutomatedReports($group, $calculator);

        [$type, $from, $to] = $this->resolveRange($request);
        $memberId = $request->query('member_id') ? (int) $request->query('member_id') : null;
        if ($memberId && ! $group->members->contains('id', $memberId)) {
            $memberId = null;
        }

        $report = $calculator->periodicReportData($group, $from, $to, $memberId);

        $saved = ScheduledReport::where('group_id', $group->id)
            ->with(['generator:id,name', 'filterMember:id,name'])
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(fn (ScheduledReport $r) => [
                'id' => (int) $r->id,
                'report_type' => $r->report_type,
                'report_type_label' => ucfirst($r->report_type) . ' Report',
                'period_start' => $r->period_start,
                'period_end' => $r->period_end,
                'is_automated' => (bool) $r->is_automated,
                'filter_member_id' => $r->filter_member_id ? (int) $r->filter_member_id : null,
                'filter_member_name' => $r->filterMember?->name ?? 'All Members',
                'expected_cents' => (int) $r->expected_cents,
                'collected_cents' => (int) $r->collected_cents,
                'outstanding_cents' => (int) $r->outstanding_cents,
                'penalties_cents' => (int) $r->penalties_cents,
                'overdue_count' => (int) $r->overdue_count,
                'collection_rate_percent' => (float) $r->collection_rate_percent,
                'generated_by_name' => $r->is_automated ? 'Automatic Schedule' : ($r->generator?->name ?? 'Organiser'),
                'generated_at' => $r->generated_at?->format('Y-m-d H:i'),
            ])
            ->values();

        $myGroups = $user->groups()->select('groups.id', 'groups.name')->orderBy('groups.name')->get()
            ->map(fn ($g) => ['id' => (int) $g->id, 'name' => $g->name])
            ->values();

        return response()->json([
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'is_organizer' => $group->isOrganizedBy($user->id),
            'report_type' => $type,
            'report' => $report,
            'saved_reports' => $saved,
            'members' => $group->members->map(fn ($m) => ['id' => (int) $m->id, 'name' => $m->name])->values(),
            'groups' => $myGroups,
        ]);
    }

    /**
     * Save a generated daily/weekly/monthly/custom report and notify the organiser.
     */
    public function generate(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions.ledgerEntry', 'agreement', 'organizer'])
            ->findOrFail($groupId);

        $data = $request->validate([
            'type' => 'required|in:daily,weekly,monthly,custom',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'member_id' => 'nullable|integer',
        ]);

        [$type, $from, $to] = $this->resolveRange($request);
        $memberId = ! empty($data['member_id']) ? (int) $data['member_id'] : null;
        if ($memberId && ! $group->members->contains('id', $memberId)) {
            $memberId = null;
        }

        $reportData = $calculator->periodicReportData($group, $from, $to, $memberId);
        $evc = $reportData['expected_vs_collected'];

        $record = ScheduledReport::create([
            'group_id' => $group->id,
            'generated_by' => $user->id,
            'filter_member_id' => $memberId,
            'report_type' => $type,
            'period_start' => $from->toDateString(),
            'period_end' => $to->toDateString(),
            'is_automated' => false,
            'expected_cents' => $evc['overall_expected_cents'],
            'collected_cents' => $evc['overall_collected_cents'],
            'outstanding_cents' => $evc['overall_outstanding_cents'],
            'penalties_cents' => $evc['overall_penalties_cents'],
            'overdue_count' => $evc['overdue_count'],
            'collection_rate_percent' => $reportData['performance']['collection_rate_percent'],
            'summary_data' => $reportData,
            'generated_at' => now(),
        ]);

        if ($group->organizer) {
            $label = ucfirst($type);
            $group->organizer->appNotifications()->create([
                'group_id' => $group->id,
                'title' => "{$label} Financial Report Ready",
                'message' => "A {$type} financial report for '{$group->name}' ({$from->toDateString()} to {$to->toDateString()}) is ready to download.",
            ]);
        }

        return response()->json([
            'message' => ucfirst($type) . ' report saved and organiser notified.',
            'id' => (int) $record->id,
        ], 201);
    }

    /**
     * Download plain-English PDF for daily, weekly, monthly, or custom date-range report.
     */
    public function pdf(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions.ledgerEntry', 'agreement'])
            ->findOrFail($groupId);

        [$type, $from, $to] = $this->resolveRange($request);
        $memberId = $request->query('member_id') ? (int) $request->query('member_id') : null;
        if ($memberId && ! $group->members->contains('id', $memberId)) {
            $memberId = null;
        }

        $report = $calculator->periodicReportData($group, $from, $to, $memberId);

        $pdf = \App\Services\PdfLocalizer::loadView($request, 'pdf.automated_report', [
            'group' => $group,
            'reportTypeLabel' => ucfirst($type) . ' Financial Report',
            'report' => $report,
            'generatedAt' => now()->format('Y-m-d H:i'),
        ]);

        return $pdf->download("SeettuSure_{$type}_report_{$group->id}.pdf");
    }

    private function resolveRange(Request $request): array
    {
        $now = now();
        $type = (string) ($request->input('type', $request->query('type', 'monthly')));
        if (! in_array($type, ['daily', 'weekly', 'monthly', 'custom'], true)) {
            $type = 'monthly';
        }

        if ($type === 'custom' && $request->input('from') && $request->input('to')) {
            $from = Carbon::parse($request->input('from'))->startOfDay();
            $to = Carbon::parse($request->input('to'))->endOfDay();
            if ($to->lt($from)) {
                $to = $from->copy()->endOfDay();
            }
            return ['custom', $from, $to];
        }

        return match ($type) {
            'daily' => ['daily', $now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'weekly' => ['weekly', $now->copy()->startOfWeek(), $now->copy()->endOfDay()],
            default => ['monthly', $now->copy()->startOfMonth(), $now->copy()->endOfDay()],
        };
    }

    private function ensureCurrentAutomatedReports(Group $group, SeettuCalculator $calculator): void
    {
        if (($group->status ?? 'active') !== 'active') {
            return;
        }

        $now = now();
        $weekStart = $now->copy()->startOfWeek()->toDateString();
        $monthStart = $now->copy()->startOfMonth()->toDateString();

        // Single batched query instead of 2 per-type exists() queries
        $existingTypes = ScheduledReport::where('group_id', $group->id)
            ->where('is_automated', true)
            ->where(function ($q) use ($weekStart, $monthStart) {
                $q->where(fn ($w) => $w->where('report_type', 'weekly')->whereDate('period_start', $weekStart))
                  ->orWhere(fn ($m) => $m->where('report_type', 'monthly')->whereDate('period_start', $monthStart));
            })
            ->pluck('report_type')
            ->all();

        foreach (['weekly', 'monthly'] as $autoType) {
            if (in_array($autoType, $existingTypes, true)) {
                continue;
            }
            $from = $autoType === 'monthly' ? $now->copy()->startOfMonth() : $now->copy()->startOfWeek();
            if (true) {
                $data = $calculator->periodicReportData($group, $from, $now);
                $evc = $data['expected_vs_collected'];

                ScheduledReport::create([
                    'group_id' => $group->id,
                    'generated_by' => null,
                    'filter_member_id' => null,
                    'report_type' => $autoType,
                    'period_start' => $from->toDateString(),
                    'period_end' => $now->toDateString(),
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
                    $label = ucfirst($autoType);
                    $group->organizer->appNotifications()->create([
                        'group_id' => $group->id,
                        'title' => "{$label} Financial Report Ready",
                        'message' => "Your automated {$autoType} financial report for '{$group->name}' is ready to view and download.",
                    ]);
                }
            }
        }
    }
}
