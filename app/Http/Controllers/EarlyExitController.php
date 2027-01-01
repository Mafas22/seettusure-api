<?php

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\EarlyExitRequest;
use App\Models\PenaltyRecord;
use App\Services\AppCache;
use App\Services\SeettuCalculator;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Laravel\Firebase\Facades\Firebase;

class EarlyExitController extends Controller
{
    /**
     * Show early-exit rules, member's live settlement estimate, pending requests,
     * and complete settlement history.
     */
    public function index(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members:id,name', 'contributions', 'agreement'])
            ->findOrFail($groupId);

        $isOrganizer = $group->isOrganizedBy($user->id);
        $pStatus = $group->pivot->participation_status ?? 'active';

        $myPreview = $calculator->earlyExitPreview($group, (int) $user->id);

        $requests = EarlyExitRequest::where('group_id', $group->id)
            ->with(['user:id,name', 'reviewer:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $myPending = $requests->first(fn ($r) => (int) $r->user_id === (int) $user->id && $r->status === 'pending');

        $canRequest = true;
        $cannotRequestReason = null;
        if ($isOrganizer) {
            $canRequest = false;
            $cannotRequestReason = 'As the group organiser, you cannot submit an early-exit request for your own group.';
        } elseif ($pStatus !== 'active') {
            $canRequest = false;
            $cannotRequestReason = 'Your membership in this group is already marked as ' . ucfirst($pStatus) . '.';
        } elseif (($group->status ?? 'active') !== 'active') {
            $canRequest = false;
            $cannotRequestReason = 'This group is not currently active.';
        } elseif ($myPending) {
            $canRequest = false;
            $cannotRequestReason = 'You already have an early-exit request waiting for organiser review.';
        }

        $formatted = $requests->map(fn (EarlyExitRequest $r) => $this->formatRequest($r))->values();
        $pendingRequests = $formatted->where('status', 'pending')->values();

        return response()->json([
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'is_organizer' => $isOrganizer,
            'current_user_id' => (int) $user->id,
            'my_participation_status' => $pStatus,
            'can_request_exit' => $canRequest,
            'cannot_request_reason' => $cannotRequestReason,
            'rules_summary' => [
                'agreement_version' => $myPreview['agreement_version'],
                'notice_days_required' => $myPreview['notice_days_required'],
                'walkout_refund_allowed' => $myPreview['walkout_refund_allowed'],
                'walkout_penalty_percent' => $myPreview['walkout_penalty_percent'],
                'walkout_policy_label' => $myPreview['walkout_policy_label'],
                'payout_release_date' => $myPreview['payout_release_date'],
                'rule_summary_text' => $myPreview['walkout_refund_allowed']
                    ? "If you leave early, all money you already paid stays inside the group until the agreement ends. A {$myPreview['walkout_penalty_percent']}% penalty ({$myPreview['walkout_policy_label']}) and any late fees are deducted, and the remaining balance is released on {$myPreview['payout_release_date']}. Notice required: {$myPreview['notice_days_required']} day(s)."
                    : "If you leave early, all money you already contributed is kept by the group according to the agreement (no refund). Notice required: {$myPreview['notice_days_required']} day(s).",
            ],
            'my_preview' => $myPreview,
            'pending_requests' => $pendingRequests,
            'history' => $formatted,
        ]);
    }

    /**
     * Submit an early-exit request (member only).
     */
    public function store(Request $request, $groupId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members', 'contributions', 'agreement', 'organizer'])
            ->findOrFail($groupId);

        if ($group->isOrganizedBy($user->id)) {
            return response()->json([
                'message' => 'The group organiser cannot submit an early-exit request.',
            ], 422);
        }

        $pStatus = $group->pivot->participation_status ?? 'active';
        if ($pStatus !== 'active') {
            return response()->json([
                'message' => 'Your membership is not currently active.',
            ], 422);
        }

        $alreadyPending = EarlyExitRequest::where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->exists();

        if ($alreadyPending) {
            return response()->json([
                'message' => 'You already have a pending early-exit request awaiting review.',
            ], 422);
        }

        $data = $request->validate([
            'reason' => 'required|string|min:5|max:1000',
        ]);

        $preview = $calculator->earlyExitPreview($group, (int) $user->id);

        $exitRequest = EarlyExitRequest::create([
            'group_id' => $group->id,
            'user_id' => $user->id,
            'status' => 'pending',
            'reason' => trim($data['reason']),
            'agreement_version' => $preview['agreement_version'],
            'notice_days_required' => $preview['notice_days_required'],
            'walkout_refund_allowed' => $preview['walkout_refund_allowed'],
            'paid_periods' => $preview['paid_periods'],
            'remaining_periods' => $preview['remaining_periods'],
            'expected_cents' => $preview['expected_cents'],
            'paid_cents' => $preview['paid_cents'],
            'remaining_obligation_cents' => $preview['remaining_obligation_cents'],
            'late_fees_cents' => $preview['late_fees_cents'],
            'penalty_cents' => $preview['penalty_cents'],
            'retained_in_group_cents' => $preview['retained_in_group_cents'],
            'final_settlement_cents' => $preview['final_settlement_cents'],
            'payout_release_date' => $preview['payout_release_date'],
            'rule_applied' => $preview['rule_applied'],
            'explanation' => $preview['explanation'],
            'breakdown' => $preview['breakdown'],
        ]);

        if ($group->organizer) {
            $reqTitle = 'Early-Exit Request Received';
            $reqBody = "{$user->name} requested an early exit from '{$group->name}'. Paid so far: Rs. "
                . number_format($preview['paid_cents'] / 100, 2) . ". Please review the request.";
            $group->organizer->appNotifications()->create([
                'group_id' => $group->id,
                'title' => $reqTitle,
                'message' => $reqBody,
            ]);
            $this->sendPush($group->organizer->fcm_token, $reqTitle, $reqBody, [
                'type' => 'early_exit_request',
                'group_id' => (string) $group->id,
            ]);
        }

        AppCache::invalidateGroup((int) $group->id);

        return response()->json([
            'message' => 'Early-exit request submitted for organiser review.',
            'request' => $this->formatRequest($exitRequest->load(['user:id,name', 'reviewer:id,name'])),
        ], 201);
    }

    /**
     * Organiser reviews a pending early-exit request (approve or reject).
     */
    public function review(Request $request, $groupId, $exitId, SeettuCalculator $calculator)
    {
        $user = $request->user();
        $group = $user->groups()
            ->with(['members', 'contributions', 'agreement', 'organizer'])
            ->findOrFail($groupId);

        if (! $group->isOrganizedBy($user->id)) {
            return response()->json([
                'message' => 'Only the group organiser can review early-exit requests.',
            ], 403);
        }

        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'note' => 'nullable|string|max:500',
        ]);

        $exitRequest = EarlyExitRequest::where('group_id', $group->id)
            ->with('user')
            ->findOrFail($exitId);

        if ($exitRequest->status !== 'pending') {
            return response()->json([
                'message' => 'This early-exit request has already been reviewed.',
            ], 422);
        }

        DB::transaction(function () use ($group, $user, $exitRequest, $data, $calculator) {
            if ($data['decision'] === 'approved') {
                // Recompute fresh settlement numbers at approval time
                $fresh = $calculator->earlyExitPreview($group, (int) $exitRequest->user_id);

                $exitRequest->update([
                    'status' => 'approved',
                    'agreement_version' => $fresh['agreement_version'],
                    'notice_days_required' => $fresh['notice_days_required'],
                    'walkout_refund_allowed' => $fresh['walkout_refund_allowed'],
                    'paid_periods' => $fresh['paid_periods'],
                    'remaining_periods' => $fresh['remaining_periods'],
                    'expected_cents' => $fresh['expected_cents'],
                    'paid_cents' => $fresh['paid_cents'],
                    'remaining_obligation_cents' => $fresh['remaining_obligation_cents'],
                    'late_fees_cents' => $fresh['late_fees_cents'],
                    'penalty_cents' => $fresh['penalty_cents'],
                    'retained_in_group_cents' => $fresh['retained_in_group_cents'],
                    'final_settlement_cents' => $fresh['final_settlement_cents'],
                    'payout_release_date' => $fresh['payout_release_date'],
                    'rule_applied' => $fresh['rule_applied'],
                    'explanation' => $fresh['explanation'],
                    'breakdown' => $fresh['breakdown'],
                    'reviewed_by' => $user->id,
                    'reviewed_at' => now(),
                    'organizer_note' => $data['note'] ?? null,
                ]);

                // Mark member as exited so they stop contributing and settlement uses walk-out rules
                $group->members()->updateExistingPivot($exitRequest->user_id, [
                    'participation_status' => 'exited',
                ]);

                // Record early-exit penalty in Penalty History if applicable
                if ($fresh['penalty_cents'] > 0) {
                    PenaltyRecord::create([
                        'group_id' => $group->id,
                        'user_id' => $exitRequest->user_id,
                        'penalty_type' => 'early_exit',
                        'amount_cents' => (int) $fresh['penalty_cents'],
                        'status' => 'outstanding',
                        'rule_applied' => $fresh['rule_applied'],
                        'explanation' => $fresh['explanation'],
                        'agreement_version' => $fresh['agreement_version'],
                        'applied_at' => now(),
                    ]);
                }
            } else {
                $exitRequest->update([
                    'status' => 'rejected',
                    'reviewed_by' => $user->id,
                    'reviewed_at' => now(),
                    'organizer_note' => $data['note'] ?? null,
                ]);
            }
        });

        $exitRequest->refresh();

        if ($exitRequest->user) {
            if ($data['decision'] === 'approved') {
                $msg = $exitRequest->walkout_refund_allowed
                    ? "Your early-exit request in '{$group->name}' was approved. Paid money stays in the group until agreement end; your final settlement of Rs. "
                        . number_format($exitRequest->final_settlement_cents / 100, 2)
                        . " will be released on {$exitRequest->payout_release_date}."
                    : "Your early-exit request in '{$group->name}' was approved. Per the agreement, prior payments of Rs. "
                        . number_format($exitRequest->paid_cents / 100, 2)
                        . " remain in the group pool.";
            } else {
                $msg = "Your early-exit request in '{$group->name}' was declined by the organiser."
                    . (! empty($data['note']) ? " Note: {$data['note']}" : '');
            }

            $notifTitle = $data['decision'] === 'approved' ? 'Early Exit Approved' : 'Early Exit Declined';
            $exitRequest->user->appNotifications()->create([
                'group_id' => $group->id,
                'title' => $notifTitle,
                'message' => $msg,
            ]);
            $this->sendPush($exitRequest->user->fcm_token, $notifTitle, $msg, [
                'type' => 'early_exit_decision',
                'group_id' => (string) $group->id,
            ]);
        }

        // Notify every member in the group AND the organiser immediately when a member exits (batched insert)
        if ($data['decision'] === 'approved') {
            $exitedName = $exitRequest->user?->name ?? 'A member';
            $groupTitle = 'Member Exited Seettu';
            $groupBody = "{$exitedName} has exited from '{$group->name}'.";

            $recipients = $group->members;
            if ($group->organizer && ! $recipients->contains('id', $group->organizer->id)) {
                $recipients = $recipients->push($group->organizer);
            }

            $now = now();
            $rows = [];
            foreach ($recipients as $recipient) {
                if ((int) $recipient->id === (int) $exitRequest->user_id) {
                    continue;
                }
                $rows[] = [
                    'user_id' => $recipient->id,
                    'group_id' => $group->id,
                    'category' => 'exit_request',
                    'title' => $groupTitle,
                    'message' => $groupBody,
                    'is_read' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $this->sendPush($recipient->fcm_token, $groupTitle, $groupBody, [
                    'type' => 'member_exited',
                    'group_id' => (string) $group->id,
                ]);
            }
            if (! empty($rows)) {
                AppNotification::insert($rows);
            }
        }

        AppCache::invalidateGroup((int) $group->id, $data['decision'] === 'approved');

        return response()->json([
            'message' => $data['decision'] === 'approved'
                ? 'Early-exit request approved and settlement statement generated.'
                : 'Early-exit request declined.',
            'request' => $this->formatRequest($exitRequest->load(['user:id,name', 'reviewer:id,name'])),
        ]);
    }

    /**
     * Member cancels their own still-pending early-exit request.
     */
    public function cancel(Request $request, $groupId, $exitId)
    {
        $user = $request->user();
        $group = $user->groups()->findOrFail($groupId);

        $exitRequest = EarlyExitRequest::where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->findOrFail($exitId);

        if ($exitRequest->status !== 'pending') {
            return response()->json([
                'message' => 'Only a pending request can be cancelled.',
            ], 422);
        }

        $exitRequest->update(['status' => 'cancelled']);
        AppCache::invalidateGroup((int) $group->id);

        return response()->json([
            'message' => 'Early-exit request cancelled.',
        ]);
    }

    /**
     * Download plain-English Early-Exit Settlement Statement PDF.
     */
    public function statementPdf(Request $request, $groupId, $exitId)
    {
        $user = $request->user();
        $group = $user->groups()->findOrFail($groupId);

        $exitRequest = EarlyExitRequest::where('group_id', $group->id)
            ->with(['user:id,name,email', 'reviewer:id,name'])
            ->findOrFail($exitId);

        if (! $group->isOrganizedBy($user->id) && (int) $exitRequest->user_id !== (int) $user->id) {
            return response()->json([
                'message' => 'You can only download your own settlement statement.',
            ], 403);
        }

        $pdf = \App\Services\PdfLocalizer::loadView($request, 'pdf.early_exit_statement', [
            'group' => $group,
            'exit' => $exitRequest,
            'generatedAt' => now()->format('Y-m-d H:i'),
        ]);

        return $pdf->download('SeettuSure_Early_Exit_Statement_' . $exitRequest->id . '.pdf');
    }

    private function sendPush(?string $fcmToken, string $title, string $body, array $data = []): void
    {
        if (! $fcmToken) {
            return;
        }
        try {
            $fcm = CloudMessage::fromArray([
                'token' => $fcmToken,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'data' => $data,
                'android' => [
                    'priority' => 'high',
                    'notification' => [
                        'channel_id' => 'seettu_alerts_v7',
                        'sound' => 'default',
                        'default_sound' => true,
                        'default_vibrate_timings' => true,
                        'visibility' => 'public',
                        'tag' => 'seettu_exit_' . uniqid(),
                    ],
                ],
            ]);
            Firebase::messaging()->send($fcm);
        } catch (\Throwable $e) {
            \Log::warning('EarlyExit FCM Push Error: ' . $e->getMessage());
        }
    }

    private function formatRequest(EarlyExitRequest $r): array
    {
        $statusLabel = match ($r->status) {
            'approved' => 'Approved',
            'rejected' => 'Declined',
            'cancelled' => 'Cancelled',
            default => 'Waiting for Review',
        };

        return [
            'id' => (int) $r->id,
            'group_id' => (int) $r->group_id,
            'user_id' => (int) $r->user_id,
            'member_name' => $r->user?->name ?? 'Member',
            'status' => $r->status,
            'status_label' => $statusLabel,
            'reason' => $r->reason,
            'agreement_version' => (int) $r->agreement_version,
            'notice_days_required' => (int) $r->notice_days_required,
            'walkout_refund_allowed' => (bool) $r->walkout_refund_allowed,
            'paid_periods' => (int) $r->paid_periods,
            'remaining_periods' => (int) $r->remaining_periods,
            'expected_cents' => (int) $r->expected_cents,
            'paid_cents' => (int) $r->paid_cents,
            'remaining_obligation_cents' => (int) $r->remaining_obligation_cents,
            'late_fees_cents' => (int) $r->late_fees_cents,
            'penalty_cents' => (int) $r->penalty_cents,
            'retained_in_group_cents' => (int) $r->retained_in_group_cents,
            'final_settlement_cents' => (int) $r->final_settlement_cents,
            'payout_release_date' => $r->payout_release_date,
            'rule_applied' => $r->rule_applied,
            'explanation' => $r->explanation,
            'breakdown' => $r->breakdown ?? [],
            'reviewed_by_name' => $r->reviewer?->name,
            'reviewed_at' => $r->reviewed_at?->format('Y-m-d H:i'),
            'organizer_note' => $r->organizer_note,
            'created_at' => $r->created_at?->format('Y-m-d H:i'),
        ];
    }
}
