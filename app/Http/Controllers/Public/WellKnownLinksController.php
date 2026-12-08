<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class WellKnownLinksController extends Controller
{
    public function appleAppSiteAssociation(): JsonResponse
    {
        $appleAppId = trim((string) config('malon.app_links.apple_app_id', ''));
        if ($appleAppId === '') {
            return response()->json([
                'message' => 'Apple Universal Links association is not yet configured (MALON_APPLE_APP_ID missing).',
            ], 404);
        }

        $paths = [
            '/properties/*',
            '/stays/*',
            '/reservations/*',
            '/owner/*',
            '/customer/*',
            '/my-support/*',
            '/support/tickets/*',
            '/support-tickets/*',
            '/rewards/*',
            '/r/*',
            '/help',
            '/legal/*',
            '/identity-verification*',
            '/settings/*',
        ];

        return response()->json([
            'applinks' => [
                'apps' => [],
                'details' => [
                    [
                        'appIDs' => [$appleAppId],
                        'components' => array_map(
                            static fn (string $path): array => ['/' => $path],
                            $paths
                        ),
                    ],
                ],
            ],
        ]);
    }

    public function assetLinks(): JsonResponse
    {
        $package = trim((string) config('malon.app_links.android_package', 'com.malonstays.app.dev'));
        /** @var list<string> $fingerprints */
        $fingerprints = config('malon.app_links.android_sha256_fingerprints', []);

        if ($package === '' || $fingerprints === []) {
            return response()->json([
                'message' => 'Android App Links fingerprints are not yet configured (MALON_ANDROID_SHA256_FINGERPRINTS missing).',
            ], 404);
        }

        return response()->json([
            [
                'relation' => ['delegate_permission/common.handle_all_urls'],
                'target' => [
                    'namespace' => 'android_app',
                    'package_name' => $package,
                    'sha256_cert_fingerprints' => $fingerprints,
                ],
            ],
        ]);
    }
}
