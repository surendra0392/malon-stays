<?php

use App\Actions\Payments\ReconcilePaymentRefund;
use App\Services\Payments\CashfreeEasySplitService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('malon:expire-reservations')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('malon:send-notification-reminders')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('malon:recover-notification-deliveries')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('malon:publish-scheduled-content')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('malon:rewards:process-expiry')->dailyAt('00:05')->withoutOverlapping()->onOneServer();
Schedule::command('malon:rewards:qualify-pending')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('malon:poll-push-receipts')->everyTenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('malon:kyc:maintain')->everyTenMinutes()->withoutOverlapping()->onOneServer();

$paymentRecoveryEnabled = fn (): bool => app(ReconcilePaymentRefund::class)->gatewayMode() !== null;
$easySplitRecoveryEnabled = fn (): bool => app(CashfreeEasySplitService::class)->canSplit();

foreach ([
    'malon:reconcile-payment-events' => $paymentRecoveryEnabled,
    'malon:reconcile-refunds' => $paymentRecoveryEnabled,
    'malon:reconcile-settlements' => $easySplitRecoveryEnabled,
    'malon:process-account-deletion-requests' => true,
] as $command => $enabled) {
    Schedule::command($command)
        ->everyTenMinutes()
        ->withoutOverlapping()
        ->onOneServer()
        ->when($enabled)
        ->runInBackground()
        ->onFailure(fn () => Log::warning('Scheduled command finished with unresolved work.', ['command' => $command]));
}
