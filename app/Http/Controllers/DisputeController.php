<?php

namespace App\Http\Controllers;

use App\Models\Dispute;
use App\Services\AppCache;
use Illuminate\Http\Request;

class DisputeController extends Controller
{
    public const CATEGORIES = [
        'contribution' => 'Contribution Dispute',
        'penalty' => 'Penalty Dispute',
        'payout' => 'Payout Calculation Dispute',
        'payment_verification' => 'Payment Proof Decision',
    ];

    /**
     * List all disputes and dispute history for a group.
     */
    public function index(Request $request, $groupId)
    {
        $user = $request->user();
        $group = $user->groups()->findOrFail($groupId);
        $isOrganizer = $group->isOrganizedBy($user->id);

        $disputes = Dispute::where('group_id', $group->id)
            ->with(['user:id,name', 'resolver:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $formatted = $disputes->map(fn (Dispute $d) => $this->formatDispute($d))->values();
        $activeList = $formatted->filter(fn ($d) => in_array($d['status'], ['open', 'under_review'], true))->values();

        return response()->json([
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'is_organizer' => $isOrganizer,
            'current_user_id' => (int) $user->id,
            'summary' => [
                'total' => $formatted->count(),
                'open' => $formatted->where('status', 'open')->count(),
                'under_review' => $formatted->where('status', 'under_review')->count(),
                'resolved' => $formatted->where('status', 'resolved')->count(),
                'dismissed' => $formatted->where('status', 'dismissed')->count(),
            ],
            'active_disputes' => $activeList,
            'history' => $formatted,
        ]);
    }

    /**
     * Member reports a new dispute (contribution, penalty, payout, or payment verification).
     */
    public function store(Request $request, $groupId)
    {
        $user = $request->user();
        $group = $user->groups()->with('organizer')->findOrFail($groupId);

        $data = $request->validate([
            'category' => 'required|string|in:contribution,penalty,payout,payment_verification',
            'reference_label' => 'nullable|string|max:120',
            'subject' => 'required|string|min:4|max:180',
            'description' => 'required|string|min:10|max:2000',
        ]);

        $dispute = Dispute::create([
            'group_id' => $group->id,
            'user_id' => $user->id,
            'category' => $data['category'],
            'reference_label' => ! empty($data['reference_label']) ? trim($data['reference_label']) : null,
            'subject' => trim($data['subject']),
            'description' => trim($data['description']),
            'status' => 'open',
        ]);

        $catLabel = self::CATEGORIES[$data['category']] ?? 'Group Dispute';
        if (! $group->isOrganizedBy($user->id) && $group->organizer) {
            $group->organizer->appNotifications()->create([
                'group_id' => $group->id,
                'title' => 'New Dispute Reported',
                'message' => "{$user->name} reported a {$catLabel} in '{$group->name}': \"{$dispute->subject}\".",
            ]);
        }

        AppCache::invalidateGroup((int) $group->id);

        return response()->json([
            'message' => 'Your dispute has been submitted to the organiser.',
            'dispute' => $this->formatDispute($dispute->load(['user:id,name', 'resolver:id,name'])),
        ], 201);
    }

    /**
     * Organiser responds to a dispute and optionally records a final resolution.
     */
    public function respond(Request $request, $groupId, $disputeId)
    {
        $user = $request->user();
        $group = $user->groups()->findOrFail($groupId);

        if (! $group->isOrganizedBy($user->id)) {
            return response()->json([
                'message' => 'Only the group organiser can respond to or resolve disputes.',
            ], 403);
        }

        $data = $request->validate([
            'status' => 'required|in:under_review,resolved,dismissed',
            'organizer_response' => 'required|string|min:4|max:2000',
            'resolution_summary' => 'required_if:status,resolved,dismissed|nullable|string|min:4|max:2000',
        ]);

        $dispute = Dispute::where('group_id', $group->id)
            ->with('user')
            ->findOrFail($disputeId);

        $isClosing = in_array($data['status'], ['resolved', 'dismissed'], true);

        $dispute->update([
            'status' => $data['status'],
            'organizer_response' => trim($data['organizer_response']),
            'resolution_summary' => ! empty($data['resolution_summary']) ? trim($data['resolution_summary']) : $dispute->resolution_summary,
            'resolved_by' => $user->id,
            'responded_at' => now(),
            'resolved_at' => $isClosing ? now() : null,
        ]);

        if ($dispute->user) {
            $statusTitle = match ($data['status']) {
                'resolved' => 'Dispute Resolved',
                'dismissed' => 'Dispute Closed',
                default => 'Organiser Responded to Dispute',
            };
            $msg = "Your dispute \"{$dispute->subject}\" in '{$group->name}' was updated: {$dispute->organizer_response}";
            if ($isClosing && ! empty($dispute->resolution_summary)) {
                $msg .= " Resolution: {$dispute->resolution_summary}";
            }

            $dispute->user->appNotifications()->create([
                'group_id' => $group->id,
                'title' => $statusTitle,
                'message' => $msg,
            ]);
        }

        AppCache::invalidateGroup((int) $group->id);

        return response()->json([
            'message' => $isClosing
                ? 'Dispute resolution recorded and member notified.'
                : 'Response sent to member.',
            'dispute' => $this->formatDispute($dispute->load(['user:id,name', 'resolver:id,name'])),
        ]);
    }

    private function formatDispute(Dispute $d): array
    {
        $statusLabel = match ($d->status) {
            'under_review' => 'Under Review',
            'resolved' => 'Resolved',
            'dismissed' => 'Closed / Not Upheld',
            default => 'Open',
        };

        return [
            'id' => (int) $d->id,
            'user_id' => (int) $d->user_id,
            'member_name' => $d->user?->name ?? 'Member',
            'category' => $d->category,
            'category_label' => self::CATEGORIES[$d->category] ?? 'Group Dispute',
            'reference_label' => $d->reference_label,
            'subject' => $d->subject,
            'description' => $d->description,
            'status' => $d->status,
            'status_label' => $statusLabel,
            'organizer_response' => $d->organizer_response,
            'resolution_summary' => $d->resolution_summary,
            'resolved_by_name' => $d->resolver?->name,
            'responded_at' => $d->responded_at?->format('Y-m-d H:i'),
            'resolved_at' => $d->resolved_at?->format('Y-m-d H:i'),
            'created_at' => $d->created_at?->format('Y-m-d H:i'),
        ];
    }
}
