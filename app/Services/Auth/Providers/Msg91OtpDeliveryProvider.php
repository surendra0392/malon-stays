<?php

declare(strict_types=1);

namespace App\Services\Auth\Providers;

use App\Contracts\OtpDeliveryProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class Msg91OtpDeliveryProvider implements OtpDeliveryProvider
{
    public function send(string $phone, string $code, int $ttlMinutes): array
    {
        $authKey = (string) config('malon.notifications.channels.sms.auth_key', '');
        $senderId = (string) config('malon.notifications.channels.sms.sender_id', '');
        $templateId = (string) config('malon.notifications.channels.sms.otp_template_id', '');

        if ($authKey === '' || $templateId === '' || $senderId === '') {
            return ['success' => false, 'provider' => 'msg91', 'reference' => null, 'error' => 'SMS provider not configured.'];
        }

        $formattedPhone = '91'.$phone;

        try {
            $response = Http::withHeaders([
                'authkey' => $authKey,
                'accept' => 'application/json',
                'content-type' => 'application/json',
            ])->withoutRedirecting()->connectTimeout(3)->timeout(8)->post('https://control.msg91.com/api/v5/flow', [
                'template_id' => $templateId,
                'sender' => $senderId,
                'short_url' => 0,
                'recipients' => [['mobiles' => $formattedPhone, 'OTP' => $code]],
            ]);

            $requestId = $response->json('message');
            if ($response->successful() && $response->json('type') === 'success' && is_string($requestId)
                && preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $requestId) === 1) {

                return ['success' => true, 'provider' => 'msg91', 'reference' => (string) $requestId, 'error' => null];
            }

            return ['success' => false, 'provider' => 'msg91', 'reference' => null, 'error' => 'HTTP '.$response->status()];
        } catch (ConnectionException) {
            return ['success' => false, 'provider' => 'msg91', 'reference' => null, 'error' => 'Connection failed'];
        }
    }
}
