<?php

declare(strict_types=1);

namespace App\Notifications\Owner;

use App\Models\OwnerVerificationApplication;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PartnerApplicationSubmittedNotification extends Notification implements ShouldQueue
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
        public readonly bool $isResubmission = false,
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
            ->subject($this->isResubmission
                ? "MalonStays Partner Application Resubmitted ({$reference})"
                : "MalonStays Partner Application Received ({$reference})")
            ->line($this->isResubmission
                ? "Your updated MalonStays partner verification application ({$reference}) has been received."
                : "Thank you for submitting your MalonStays partner verification application ({$reference}).")
            ->line('Our verification team will review your business profile, selected launch cities, and submitted documents.')
            ->action('View Application Status', route('owner.onboarding.status'))
            ->line('Partner verification approves your operator account before individual properties are onboarded in the next stage.');
    }
}
