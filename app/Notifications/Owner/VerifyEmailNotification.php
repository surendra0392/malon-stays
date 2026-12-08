<?php

declare(strict_types=1);

namespace App\Notifications\Owner;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\URL;

class VerifyEmailNotification extends VerifyEmail
{
    public function toMail($notifiable): MailMessage
    {
        $verificationUrl = $this->verificationUrl($notifiable);
        $name = isset($notifiable->name) ? (string) $notifiable->name : 'Property Host';

        return (new MailMessage)
            ->subject('Verify your MalonStays Partner email address')
            ->view(['html' => 'emails.transactional', 'text' => 'emails.transactional_text'], [
                'subject' => 'Verify your MalonStays Partner email address',
                'title' => 'Verify Partner Email Address',
                'body' => "Hello {$name},\n\nThank you for onboarding as a property partner on MalonStays.\n\nPlease verify your email address to proceed with property listing and partner verification.",
                'actionUrl' => $verificationUrl,
                'actionText' => 'Verify Partner Email',
                'mascotUrl' => url('/brand/malon/mascot/email-welcome.png'),
                'mascotAlt' => '',
                'details' => [
                    'Partner Email' => (string) $notifiable->getEmailForVerification(),
                    'Portal' => 'MalonStays Partner Network',
                ],
            ]);
    }

    protected function verificationUrl($notifiable): string
    {
        return URL::temporarySignedRoute(
            'owner.verification.verify',
            Carbon::now()->addMinutes((int) Config::get('auth.verification.expire', 60)),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ],
        );
    }
}
