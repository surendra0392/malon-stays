<?php

declare(strict_types=1);

namespace Tests\Feature\Pwa;

use App\Models\Admin;
use App\Models\Owner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class PwaManifestAndServiceWorkerTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

    public function test_webmanifest_files_are_valid_json_and_point_to_existing_icons(): void
    {
        foreach (['manifest.webmanifest', 'site.webmanifest'] as $filename) {
            $path = public_path($filename);
            $this->assertFileExists($path);

            /** @var array<string, mixed> $manifest */
            $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame('/', $manifest['id']);
            $this->assertSame('MalonStays', $manifest['name']);
            $this->assertSame('MalonStays', $manifest['short_name']);
            $this->assertSame('/', $manifest['start_url']);
            $this->assertSame('/', $manifest['scope']);
            $this->assertSame('standalone', $manifest['display']);
            $this->assertSame('#2E2A26', $manifest['theme_color']);
            $this->assertSame('#F9F6F1', $manifest['background_color']);

            $icons = $manifest['icons'] ?? [];
            $this->assertIsArray($icons);
            $this->assertGreaterThanOrEqual(3, count($icons));

            foreach ($icons as $icon) {
                $src = ltrim((string) ($icon['src'] ?? ''), '/');
                $this->assertFileExists(public_path($src));

                $dimensions = @getimagesize(public_path($src));
                $this->assertIsArray($dimensions);

                if (($icon['sizes'] ?? null) === '192x192') {
                    $this->assertSame(192, $dimensions[0]);
                    $this->assertSame(192, $dimensions[1]);
                }

                if (($icon['sizes'] ?? null) === '512x512') {
                    $this->assertSame(512, $dimensions[0]);
                    $this->assertSame(512, $dimensions[1]);
                }
            }
        }
    }

    public function test_service_worker_and_offline_fallback_enforce_security_boundaries(): void
    {
        $swPath = public_path('sw.js');
        $offlinePath = public_path('offline.html');
        $htaccessPath = public_path('.htaccess');

        $this->assertFileExists($swPath);
        $this->assertFileExists($offlinePath);
        $this->assertFileExists($htaccessPath);

        $sw = (string) file_get_contents($swPath);
        $this->assertStringContainsString('/offline.html', $sw);
        $this->assertStringContainsString('X-Inertia', $sw);
        $this->assertStringContainsString("'/checkout'", $sw);
        $this->assertStringContainsString("'/payments'", $sw);
        $this->assertStringContainsString("'/owner'", $sw);
        $this->assertStringContainsString("'/admin'", $sw);
        $this->assertStringContainsString("'/login'", $sw);
        $this->assertStringContainsString("'/api'", $sw);
        $this->assertStringContainsString('SKIP_WAITING', $sw);
        $this->assertStringContainsString('CLEAR_USER_CACHES', $sw);
        $this->assertStringContainsString('pushsubscriptionchange', $sw);

        $offline = (string) file_get_contents($offlinePath);
        $this->assertStringContainsString('MalonStays', $offline);
        $this->assertStringContainsString('/pwa/icon-192x192.png', $offline);
        $this->assertStringContainsString("window.addEventListener('online'", $offline);

        $htaccess = (string) file_get_contents($htaccessPath);
        $this->assertStringContainsString('AddType application/manifest+json .webmanifest', $htaccess);
    }

    public function test_root_html_exposes_pwa_metadata_and_never_leaks_vapid_private_key(): void
    {
        Config::set('malon.notifications.channels.web_push.enabled', true);
        Config::set('malon.notifications.channels.web_push.vapid_public_key', 'BPublicTestVapidKeyExample1234567890');
        Config::set('malon.notifications.channels.web_push.vapid_private_key', 'SECRET_PRIVATE_VAPID_KEY_DO_NOT_LEAK');

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false);
        $response->assertSee('<meta name="mobile-web-app-capable" content="yes">', false);
        $response->assertSee('<meta name="apple-mobile-web-app-capable" content="yes">', false);
        $response->assertSee('BPublicTestVapidKeyExample1234567890', false);
        $response->assertDontSee('SECRET_PRIVATE_VAPID_KEY_DO_NOT_LEAK', false);
    }

    public function test_sensitive_and_authenticated_routes_receive_no_store_cache_headers(): void
    {
        $publicResponse = $this->get('/');
        $publicResponse->assertOk();
        $this->assertStringNotContainsString('no-store', (string) $publicResponse->headers->get('Cache-Control', ''));

        $loginResponse = $this->get('/login');
        $loginResponse->assertOk();
        $this->assertStringContainsString('no-store', (string) $loginResponse->headers->get('Cache-Control'));

        $customer = $this->createCustomer();
        $this->assertInstanceOf(User::class, $customer);

        $dashboardResponse = $this->actingAs($customer, 'web')->get('/dashboard');
        $dashboardResponse->assertOk();
        $this->assertStringContainsString('no-store', (string) $dashboardResponse->headers->get('Cache-Control'));

        $owner = $this->createPartner();
        $this->assertInstanceOf(Owner::class, $owner);

        $ownerDashboard = $this->actingAs($owner, 'owner')->get('/owner/dashboard');
        $ownerDashboard->assertOk();
        $this->assertStringContainsString('no-store', (string) $ownerDashboard->headers->get('Cache-Control'));

        $admin = $this->createAdminUser();
        $this->assertInstanceOf(Admin::class, $admin);

        $adminLogin = $this->get('/admin/login');
        $adminLogin->assertOk();
        $this->assertStringContainsString('no-store', (string) $adminLogin->headers->get('Cache-Control'));
    }
}
