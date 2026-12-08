<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Log;

class SafeNotificationDispatch
{
    /**
     * @param  array<string, mixed>  $contextData
     */
    public static function notify(mixed $notifiable, object $notification, string $context, array $contextData = []): void
    {
        try {
            $notifiable->notify($notification);
        } catch (\Throwable $exception) {
            Log::warning("Legacy notification dispatch failed: {$context}", array_merge($contextData, [
                'exception' => $exception->getMessage(),
            ]));
        }
    }
}
