<?php

namespace App\Services;

use App\Contracts\NotificationChannelInterface;
use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Services\Notifications\FcmPushNotificationChannel;
use App\Services\Notifications\InAppNotificationChannel;

class NotificationDispatcher
{
    public const CATEGORIES = [
        'payment_reminders' => [
            'label' => 'Payment Reminders',
            'description' => 'Reminders 3 days before, 1 day before, on due date, and overdue alerts.',
        ],
        'contributions' => [
            'label' => 'Contributions & Payment Proofs',
            'description' => 'When payments are confirmed or receipt proofs are accepted/rejected.',
        ],
        'penalties' => [
            'label' => 'Late Fees & Penalties',
            'description' => 'When a late fee or penalty is applied, cleared, or waived.',
        ],
        'agreements' => [
            'label' => 'Group Rules & Agreement Changes',
            'description' => 'When new rules are proposed, approved, or activated.',
        ],
        'early_exits' => [
            'label' => 'Early-Exit Requests',
            'description' => 'When a member submits an exit request or the organiser reviews it.',
        ],
        'settlements' => [
            'label' => 'Payout & Settlement Updates',
            'description' => 'End-of-agreement payout statements and settlement snapshots.',
        ],
        'disputes' => [
            'label' => 'Dispute Updates',
            'description' => 'When a dispute is reported, responded to, or resolved.',
        ],
        'reports' => [
            'label' => 'Weekly & Monthly Reports',
            'description' => 'When automated weekly or monthly financial reports are ready.',
        ],
    ];

    /** @var NotificationChannelInterface[] */
    private array $channels;

    public function __construct()
    {
        $this->channels = [
            new InAppNotificationChannel(),
            new FcmPushNotificationChannel(),
        ];
    }

    public function isEnabledForUser(int $userId, string $category): bool
    {
        if (! array_key_exists($category, self::CATEGORIES)) {
            return true;
        }
        $pref = NotificationPreference::where('user_id', $userId)
            ->where('category', $category)
            ->first();

        return $pref ? (bool) $pref->enabled : true;
    }

    /**
     * Dispatch a notification across registered channels with user preference checks,
     * duplicate prevention (via dedupeKey), and delivery history logging.
     */
    public function send(
        User $user,
        string $category,
        string $title,
        string $message,
        ?int $groupId = null,
        ?string $dedupeKey = null,
        bool $includePush = true
    ): array {
        if (! $this->isEnabledForUser((int) $user->id, $category)) {
            return ['sent' => 0, 'skipped' => 1, 'failed' => 0];
        }

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($this->channels as $channel) {
            $chName = $channel->channelName();
            if ($chName === 'push_fcm' && (! $includePush || empty($user->fcm_token))) {
                continue;
            }

            // Duplicate prevention
            if ($dedupeKey !== null) {
                $alreadySent = NotificationDelivery::where('dedupe_key', $dedupeKey)
                    ->where('channel', $chName)
                    ->where('status', 'sent')
                    ->exists();
                if ($alreadySent) {
                    $skipped++;
                    continue;
                }
            }

            $res = $channel->send($user, $title, $message, [
                'group_id' => $groupId,
                'category' => $category,
            ]);

            if ($res['ok']) {
                NotificationDelivery::create([
                    'user_id' => $user->id,
                    'group_id' => $groupId,
                    'category' => $category,
                    'channel' => $chName,
                    'dedupe_key' => $dedupeKey,
                    'title' => $title,
                    'message' => $message,
                    'status' => 'sent',
                    'attempts' => 1,
                    'sent_at' => now(),
                ]);
                $sent++;
            } else {
                NotificationDelivery::create([
                    'user_id' => $user->id,
                    'group_id' => $groupId,
                    'category' => $category,
                    'channel' => $chName,
                    'dedupe_key' => $dedupeKey,
                    'title' => $title,
                    'message' => $message,
                    'status' => 'failed',
                    'attempts' => 1,
                    'last_error' => substr((string) ($res['error'] ?? 'Delivery failed'), 0, 480),
                    'next_retry_at' => now()->addMinutes(15),
                ]);
                $failed++;
            }
        }

        return ['sent' => $sent, 'skipped' => $skipped, 'failed' => $failed];
    }

    /**
     * Retry failed notification deliveries (up to 3 attempts with backoff).
     */
    public function retryFailed(): array
    {
        $channelMap = [];
        foreach ($this->channels as $ch) {
            $channelMap[$ch->channelName()] = $ch;
        }

        $dueRetries = NotificationDelivery::where('status', 'failed')
            ->where('attempts', '<', 3)
            ->where(function ($q) {
                $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now());
            })
            ->with('user')
            ->limit(50)
            ->get();

        $succeeded = 0;
        $stillFailed = 0;

        foreach ($dueRetries as $delivery) {
            $channel = $channelMap[$delivery->channel] ?? null;
            if (! $channel || ! $delivery->user) {
                $delivery->update(['status' => 'skipped', 'last_error' => 'Channel or user unavailable']);
                continue;
            }

            $res = $channel->send($delivery->user, $delivery->title, $delivery->message, [
                'group_id' => $delivery->group_id,
                'category' => $delivery->category,
            ]);

            $attempts = $delivery->attempts + 1;
            if ($res['ok']) {
                $delivery->update([
                    'status' => 'sent',
                    'attempts' => $attempts,
                    'last_error' => null,
                    'sent_at' => now(),
                    'next_retry_at' => null,
                ]);
                $succeeded++;
            } else {
                $delivery->update([
                    'attempts' => $attempts,
                    'last_error' => substr((string) ($res['error'] ?? 'Retry failed'), 0, 480),
                    'next_retry_at' => $attempts < 3 ? now()->addMinutes($attempts * 30) : null,
                ]);
                $stillFailed++;
            }
        }

        return ['retried_ok' => $succeeded, 'retried_failed' => $stillFailed];
    }
}
