<?php

declare(strict_types=1);

namespace App\Services\Auth\Providers;

use App\Exceptions\OtpDeliveryUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class TwilioVerifyOtpDeliveryProvider
{
    public function serviceSid(): string
    {
        $service = (string) config('malon.twilio.verify_service_sid');

        if (preg_match('/^VA[0-9a-f]{32}$/iD', $service) !== 1
            || preg_match('/^AC[0-9a-f]{32}$/iD', (string) config('malon.twilio.account_sid')) !== 1
            || (string) config('malon.twilio.auth_token') === '') {
            throw new OtpDeliveryUnavailable;
        }

        return $service;
    }

    public function initiate(string $phone, string $service): ?string
    {
        try {
            $response = $this->client()->post("https://verify.twilio.com/v2/Services/{$service}/Verifications", [
                'To' => '+91'.$phone,
                'Channel' => 'sms',
            ]);
        } catch (ConnectionException) {
            return null;
        }

        $reference = $response->json('sid');

        return $response->successful()
            && $response->json('status') === 'pending'
            && $response->json('service_sid') === $service
            && $response->json('to') === '+91'.$phone
            && $response->json('channel') === 'sms'
            && is_string($reference) && preg_match('/^VE[0-9a-f]{32}$/iD', $reference) === 1
                ? $reference
                : null;
    }

    public function check(string $phone, string $service, string $reference, string $code): bool
    {
        try {
            $response = $this->client()->post("https://verify.twilio.com/v2/Services/{$service}/VerificationCheck", [
                'VerificationSid' => $reference,
                'Code' => $code,
            ]);
        } catch (ConnectionException) {
            return false;
        }

        return $response->successful()
            && $response->json('status') === 'approved'
            && $response->json('sid') === $reference
            && $response->json('service_sid') === $service
            && $response->json('to') === '+91'.$phone
            && $response->json('channel') === 'sms';
    }

    private function client(): PendingRequest
    {
        return Http::withBasicAuth((string) config('malon.twilio.account_sid'), (string) config('malon.twilio.auth_token'))
            ->asForm()->withoutRedirecting()->connectTimeout(3)->timeout(8);
    }
}
