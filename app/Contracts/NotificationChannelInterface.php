<?php

namespace App\Contracts;

use App\Models\User;

/**
 * Pluggable notification delivery channel interface.
 * New channels (e.g., WhatsApp, SMS, Email) can implement this interface
 * and be registered in NotificationDispatcher without redesigning the system.
 */
interface NotificationChannelInterface
{
    public function channelName(): string;

    /**
     * Send a notification to the given user.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function send(User $user, string $title, string $message, array $context = []): array;
}
