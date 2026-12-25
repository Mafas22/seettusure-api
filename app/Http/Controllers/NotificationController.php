<?php

namespace App\Http\Controllers;

use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Services\NotificationDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $category = $request->query('category');
        $status = $request->query('status'); // unread | read

        $query = $user->appNotifications()->orderByDesc('created_at')->orderByDesc('id');
        if ($category && $category !== 'all') {
            $query->where('category', $category);
        }
        if ($status === 'unread') {
            $query->where('is_read', false);
        } elseif ($status === 'read') {
            $query->where('is_read', true);
        }

        $notifications = $query->take(80)->get();
        $unreadCount = $user->appNotifications()->where('is_read', false)->count();

        // User notification preferences for all categories
        $savedPrefs = NotificationPreference::where('user_id', $user->id)
            ->pluck('enabled', 'category');

        $preferences = [];
        foreach (NotificationDispatcher::CATEGORIES as $key => $meta) {
            $preferences[] = [
                'category' => $key,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'enabled' => $savedPrefs->has($key) ? (bool) $savedPrefs[$key] : true,
            ];
        }

        // Delivery history (Feature 22)
        $deliveries = NotificationDelivery::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->take(50)
            ->get()
            ->map(fn (NotificationDelivery $d) => [
                'id' => (int) $d->id,
                'category' => $d->category,
                'category_label' => NotificationDispatcher::CATEGORIES[$d->category]['label'] ?? 'General',
                'channel' => $d->channel,
                'channel_label' => $d->channel === 'push_fcm' ? 'Mobile Push' : 'In-App Alert',
                'title' => $d->title,
                'message' => $d->message,
                'status' => $d->status,
                'status_label' => match ($d->status) {
                    'sent' => 'Delivered',
                    'failed' => 'Retrying',
                    default => 'Skipped',
                },
                'attempts' => (int) $d->attempts,
                'sent_at' => $d->sent_at?->format('Y-m-d H:i') ?? $d->created_at?->format('Y-m-d H:i'),
            ])
            ->values();

        return response()->json([
            'notifications' => $notifications,
            'unread_count' => $unreadCount,
            'preferences' => $preferences,
            'deliveries' => $deliveries,
        ]);
    }

    public function markAsRead(Request $request, $id)
    {
        $notification = $request->user()->appNotifications()->findOrFail($id);
        $notification->update(['is_read' => true]);

        return response()->json(['message' => 'Marked as read.']);
    }

    public function markAllAsRead(Request $request)
    {
        $request->user()->appNotifications()->where('is_read', false)->update(['is_read' => true]);

        return response()->json(['message' => 'All notifications marked as read.']);
    }

    public function updatePreferences(Request $request)
    {
        $validCategories = array_keys(NotificationDispatcher::CATEGORIES);
        $data = $request->validate([
            'category' => 'required|string|in:' . implode(',', $validCategories),
            'enabled' => 'required|boolean',
        ]);

        NotificationPreference::updateOrCreate(
            [
                'user_id' => $request->user()->id,
                'category' => $data['category'],
            ],
            [
                'enabled' => (bool) $data['enabled'],
            ]
        );

        $label = NotificationDispatcher::CATEGORIES[$data['category']]['label'];

        return response()->json([
            'message' => $data['enabled']
                ? "{$label} alerts turned on."
                : "{$label} alerts turned off.",
        ]);
    }

    public function runReminders(Request $request)
    {
        Artisan::call('seettu:send-reminders');
        $output = trim(Artisan::output());

        return response()->json([
            'message' => $output !== '' ? $output : 'Payment reminders checked.',
        ]);
    }

    public function updateToken(Request $request)
    {
        $request->validate(['fcm_token' => 'required|string']);
        $request->user()->update(['fcm_token' => $request->fcm_token]);
        return response()->json(['message' => 'Token updated.']);
    }
}
