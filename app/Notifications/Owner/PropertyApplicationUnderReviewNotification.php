<?php

declare(strict_types=1);

namespace App\Notifications\Owner;

use App\Models\PropertyVerificationApplication;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PropertyApplicationUnderReviewNotification extends Notification implements ShouldQueue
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
        public readonly PropertyVerificationApplication $application,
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
        $this->application->loadMissing('property');
        $ref = $this->application->application_number;
        $name = $this->application->property->name;

        return (new MailMessage)
            ->subject("MalonStays Property Verification Under Review ({$ref})")
            ->line(sprintf('Property verification (%s) for "%s" is now under administrative review.', $ref, $name))
            ->action('Track Verification Progress', route('owner.properties.verification.show', $this->application->property_id))
            ->line('You will be notified once the review team approves, rejects, or requests clarification.');
    }
}
