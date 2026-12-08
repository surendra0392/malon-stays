<?php

declare(strict_types=1);

namespace App\Notifications\Owner;

use App\Models\OwnerVerificationApplication;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PartnerApplicationUnderReviewNotification extends Notification implements ShouldQueue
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
            ->subject("MalonStays Partner Application Under Review ({$reference})")
            ->line("Your MalonStays partner application ({$reference}) is now under active review by our verification team.")
            ->action('Track Verification Progress', route('owner.onboarding.status'))
            ->line('We will notify you by email if any additional details are needed or when a decision is finalised.');
    }
}
