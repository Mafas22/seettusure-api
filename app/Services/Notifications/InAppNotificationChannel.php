<?php

namespace App\Services\Notifications;

use App\Contracts\NotificationChannelInterface;
use App\Models\User;
use Throwable;

class InAppNotificationChannel implements NotificationChannelInterface
{
    public function channelName(): string
    {
        return 'in_app';
    }

    public function send(User $user, string $title, string $message, array $context = []): array
    {
        try {
            $user->appNotifications()->create([
                'group_id' => $context['group_id'] ?? null,
                'category' => $context['category'] ?? 'general',
                'title' => $title,
                'message' => $message,
            ]);
            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
