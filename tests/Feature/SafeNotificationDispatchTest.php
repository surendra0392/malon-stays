<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\SafeNotificationDispatch;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SafeNotificationDispatchTest extends TestCase
{
    public function test_notify_calls_notifiable_notify(): void
    {
        $notifiable = new class
        {
            public bool $called = false;

            public function notify(object $notification): void
            {
                $this->called = true;
            }
        };

        $notification = new \stdClass;

        SafeNotificationDispatch::notify($notifiable, $notification, 'test context');

        $this->assertTrue($notifiable->called);
    }

    public function test_notify_catches_throwable_and_logs_warning(): void
    {
        $notifiable = new class
        {
            public function notify(object $notification): void
            {
                throw new \RuntimeException('Queue unavailable');
            }
        };

        $notification = new \stdClass;

        Log::shouldReceive('warning')
            ->once()
            ->with('Legacy notification dispatch failed: test context', \Mockery::on(function (array $context): bool {
                return isset($context['exception']) && $context['exception'] === 'Queue unavailable';
            }));

        SafeNotificationDispatch::notify($notifiable, $notification, 'test context');

        $this->assertTrue(true);
    }
}
