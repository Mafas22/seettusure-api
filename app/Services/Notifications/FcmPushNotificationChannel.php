<?php

namespace App\Services\Notifications;

use App\Contracts\NotificationChannelInterface;
use App\Models\User;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Laravel\Firebase\Facades\Firebase;
use Throwable;

class FcmPushNotificationChannel implements NotificationChannelInterface
{
    public function channelName(): string
    {
        return 'push_fcm';
    }

    public function send(User $user, string $title, string $message, array $context = []): array
    {
        if (empty($user->fcm_token)) {
            return ['ok' => false, 'error' => 'No mobile push token registered on this device.'];
        }

        try {
            $fcm = CloudMessage::fromArray([
                'token' => $user->fcm_token,
                'notification' => [
                    'title' => $title,
                    'body' => $message,
                ],
                'data' => [
                    'group_id' => (string) ($context['group_id'] ?? ''),
                    'category' => (string) ($context['category'] ?? 'general'),
                ],
                'android' => [
                    'priority' => 'high',
                    'notification' => [
                        'channel_id' => 'seettu_alerts_v7',
                        'sound' => 'default',
                        'default_sound' => true,
                        'default_vibrate_timings' => true,
                        'visibility' => 'public',
                    ],
                ],
            ]);

            Firebase::messaging()->send($fcm);
            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
