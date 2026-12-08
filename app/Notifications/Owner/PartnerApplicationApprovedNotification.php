<?php

declare(strict_types=1);

namespace App\Notifications\Owner;

use App\Models\OwnerVerificationApplication;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PartnerApplicationApprovedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function __construct(
        public readonly OwnerVerificationApplication $application,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $reference = $this->application->application_number;

        return (new MailMessage)
            ->subject("MalonStays Partner Account Approved ({$reference})")
            ->line("Congratulations! Your MalonStays partner verification application ({$reference}) has been approved.")
            ->line('Your partner account status is now Active and authorised for property onboarding once property listing opens.')
            ->action('View Partner Dashboard', route('owner.dashboard'))
            ->line('Individual properties, rooms, beds, and food packages remain subject to separate property verification before going live.');
    }
}
