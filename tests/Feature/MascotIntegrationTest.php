<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\Customer\ResetPasswordNotification;
use App\Notifications\Customer\VerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

class MascotIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_registered_web_mascot_assets_exist_with_matching_dimensions(): void
    {
        $registryPath = resource_path('js/config/mascot-assets.ts');
        $this->assertFileExists($registryPath);

        $registry = (string) file_get_contents($registryPath);
        preg_match_all(
            "/src:\s*'(\/brand\/malon\/mascot\/[^']+\.webp)'\s*,\s*width:\s*(\d+)\s*,\s*height:\s*(\d+)/s",
            $registry,
            $matches,
            PREG_SET_ORDER
        );

        $this->assertCount(30, $matches, 'Expected 30 curated web mascot assets in mascot-assets.ts.');

        foreach ($matches as $match) {
            $relPath = ltrim($match[1], '/');
            $expectedWidth = (int) $match[2];
            $expectedHeight = (int) $match[3];
            $fullPath = public_path($relPath);

            $this->assertFileExists($fullPath);
            $this->assertGreaterThan(1024, filesize($fullPath));

            $imageInfo = @getimagesize($fullPath);
            $this->assertIsArray($imageInfo, "Invalid WebP metadata for {$relPath}");
            $this->assertSame($expectedWidth, $imageInfo[0], "Width mismatch for {$relPath}");
            $this->assertSame($expectedHeight, $imageInfo[1], "Height mismatch for {$relPath}");
        }

        foreach (['brand/malon/mascot/email-welcome.png', 'brand/malon/mascot/email-approved.png'] as $emailAsset) {
            $emailFullPath = public_path($emailAsset);
            $this->assertFileExists($emailFullPath);
            $emailInfo = @getimagesize($emailFullPath);
            $this->assertIsArray($emailInfo);
            $this->assertSame(192, $emailInfo[0]);
            $this->assertSame(128, $emailInfo[1]);
        }
    }

    public function test_offline_page_and_service_worker_precache_offline_mascot_and_keep_security_exclusions(): void
    {
        $offlineHtml = (string) file_get_contents(public_path('offline.html'));
        $swJs = (string) file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString('/brand/malon/mascot/offline.webp', $offlineHtml);
        $this->assertStringNotContainsStringIgnoringCase('razorpay', $offlineHtml);
        $this->assertStringContainsString('MalonStays', $offlineHtml);
        $this->assertStringContainsString('/brand/malon/logos/logo-light.png', $offlineHtml);

        $this->assertStringContainsString('/brand/malon/mascot/offline.webp', $swJs);
        foreach (["'/checkout'", "'/payments'", "'/owner'", "'/admin'", "'/login'", "'/api'"] as $excluded) {
            $this->assertStringContainsString($excluded, $swJs);
        }
    }

    public function test_lightweight_blade_error_templates_render_mascot_assets_without_app_bundle(): void
    {
        $expectedErrorAssets = [
            'errors.404' => '/brand/malon/mascot/error-not-found.webp',
            'errors.500' => '/brand/malon/mascot/error-server.webp',
            'errors.403' => '/brand/malon/mascot/error-server.webp',
            'errors.419' => '/brand/malon/mascot/error-server.webp',
            'errors.429' => '/brand/malon/mascot/error-server.webp',
            'errors.503' => '/brand/malon/mascot/error-server.webp',
        ];

        foreach ($expectedErrorAssets as $viewName => $expectedSrc) {
            $html = View::make($viewName, ['exception' => null])->render();

            $this->assertStringContainsString($expectedSrc, $html);
            $this->assertStringContainsString('MalonStays', $html);
            $this->assertStringContainsString('Space for Every Story.', $html);
        }
    }

    public function test_public_and_portal_auth_pages_respond_cleanly_without_legacy_references(): void
    {
        foreach ([
            '/',
            '/about',
            '/how-it-works',
            '/contact',
            '/faqs',
            '/blog',
            '/become-a-partner',
            '/search?q=nonexistentmalonstay999',
            '/search?category=hostels-pg',
            '/search?category=co-living',
            '/search?category=homestays',
            '/search?food_meals=breakfast,lunch,dinner',
            '/login',
            '/register',
            '/owner/login',
        ] as $route) {
            $response = $this->get($route);
            $response->assertOk();
            $this->assertStringContainsString('MalonStays', (string) $response->getContent());
        }
    }

    public function test_lifestyle_stories_use_verified_search_filter_parameters(): void
    {
        $src = (string) file_get_contents(resource_path('js/components/public/lifestyle-stories-section.tsx'));

        $this->assertStringNotContainsString('stay_type', $src);
        $this->assertStringNotContainsString('food_included', $src);
        $this->assertStringContainsString("category: 'hostels-pg'", $src);
        $this->assertStringContainsString("category: 'co-living'", $src);
        $this->assertStringContainsString("category: 'homestays'", $src);
        $this->assertStringContainsString('food_meals=breakfast,lunch,dinner', $src);
        $this->assertStringContainsString("duration_type: 'weekly'", $src);
        $this->assertStringContainsString("duration_type: 'monthly'", $src);
    }

    public function test_welcome_emails_include_lightweight_mascot_while_password_resets_remain_clean(): void
    {
        $user = User::factory()->unverified()->create();

        $verifyHtml = (new VerifyEmailNotification)->toMail($user)->render();
        $this->assertStringContainsString('/brand/malon/mascot/email-welcome.png', $verifyHtml);
        $this->assertStringContainsString('width="96"', $verifyHtml);

        $resetHtml = (new ResetPasswordNotification('sample-reset-token'))->toMail($user)->render();
        $this->assertStringNotContainsString('/brand/malon/mascot/', $resetHtml);
    }

    public function test_portal_auth_shell_and_admin_pages_exclude_customer_partner_mascots(): void
    {
        $portalShell = (string) file_get_contents(resource_path('js/components/portal-auth-shell.tsx'));

        $this->assertStringContainsString("portal !== 'admin'", $portalShell);
        $this->assertStringContainsString('MalonStays Partner Operations', $portalShell);
        $this->assertStringContainsString('MalonStays Internal Operations', $portalShell);

        $adminFiles = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('js/pages/admin'))
        );
        foreach ($adminFiles as $file) {
            if ($file->isFile() && in_array($file->getExtension(), ['ts', 'tsx'], true)) {
                $content = (string) file_get_contents($file->getPathname());
                $this->assertStringNotContainsString('MascotIllustration', $content, $file->getPathname());
                $this->assertStringNotContainsString('/brand/malon/mascot/', $content, $file->getPathname());
            }
        }
    }

    public function test_reservation_detail_and_web_mobile_mascots_stay_semantically_aligned(): void
    {
        $resShow = (string) file_get_contents(resource_path('js/pages/reservations/show.tsx'));
        $this->assertStringContainsString('resolveBookingLifecycleMascot', $resShow);
        $this->assertStringContainsString('requiresRefundReview', $resShow);

        $webRegistry = (string) file_get_contents(resource_path('js/config/mascot-assets.ts'));
        $mobRegistry = (string) file_get_contents(base_path('apps/mobile/src/config/mascotAssets.ts'));
        preg_match_all("/assetRelPath:\s*'assets\/mascot\/([^']+)\.png'/", $mobRegistry, $mobMatches);

        $this->assertGreaterThanOrEqual(20, count($mobMatches[1]));
        foreach ($mobMatches[1] as $semanticId) {
            $this->assertStringContainsString("'/brand/malon/mascot/{$semanticId}.webp'", $webRegistry, "Missing web counterpart for {$semanticId}");
        }
    }
}
