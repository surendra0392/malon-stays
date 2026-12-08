<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

class GenerateVapidKeysCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'malon:generate-vapid-keys {--json : Output generated VAPID keys as JSON}';

    /**
     * @var string
     */
    protected $description = 'Generate P-256 VAPID key pair compatible with MalonStays WebPushChannel.';

    public function handle(): int
    {
        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);

        if ($key === false) {
            $this->error('Unable to generate P-256 EC key pair via OpenSSL.');

            return self::FAILURE;
        }

        $details = openssl_pkey_get_details($key);
        $ec = is_array($details) ? ($details['ec'] ?? null) : null;

        if (! is_array($ec) || ! isset($ec['x'], $ec['y'], $ec['d'])) {
            $this->error('Unable to extract EC public/private coordinates.');

            return self::FAILURE;
        }

        $x = str_pad((string) $ec['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad((string) $ec['y'], 32, "\x00", STR_PAD_LEFT);
        $d = str_pad((string) $ec['d'], 32, "\x00", STR_PAD_LEFT);

        $publicKey = rtrim(strtr(base64_encode("\x04".$x.$y), '+/', '-_'), '=');
        $privateKey = rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
        $subject = (string) config('malon.notifications.channels.web_push.vapid_subject', 'mailto:notifications@malonstays.com');

        if ((bool) $this->option('json')) {
            $this->line(json_encode([
                'VAPID_PUBLIC_KEY' => $publicKey,
                'VAPID_PRIVATE_KEY' => $privateKey,
                'VAPID_SUBJECT' => $subject,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->line("VAPID_PUBLIC_KEY={$publicKey}");
        $this->line("VAPID_PRIVATE_KEY={$privateKey}");
        $this->line("VAPID_SUBJECT={$subject}");
        $this->warn('Store VAPID_PRIVATE_KEY securely in environment secrets; never commit live keys.');

        return self::SUCCESS;
    }
}
