<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Owner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DesignSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_welcome_renders_without_owner_or_admin_prop_leakage(): void
    {
        $owner = Owner::factory()->active()->create();
        $admin = Admin::factory()->withTwoFactor()->create();

        $this->actingAs($owner, 'owner');
        $this->actingAs($admin, 'admin');

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('welcome')
                ->where('auth.user', null)
                ->where('wishlistIds', [])
                ->missing('auth.owner')
                ->missing('auth.admin'),
            );
    }

    public function test_design_system_showcase_renders_in_testing_and_local_environments(): void
    {
        $this->get(route('dev.design-system'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dev/design-system')
                ->missing('auth.owner')
                ->missing('auth.admin'),
            );
    }

    public function test_design_system_showcase_returns_404_in_production_environment(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->get(route('dev.design-system'))
            ->assertNotFound();
    }

    public function test_frontend_sources_do_not_import_environment_conditional_wayfinder_modules(): void
    {
        $disallowedFragments = [
            '@/routes/dev',
            '@/actions/App/Http/Controllers/Dev',
            '@/routes/boost',
            '@/actions/Laravel/Boost',
        ];

        foreach (File::allFiles(resource_path('js')) as $file) {
            $normalizedPath = str_replace('\\', '/', $file->getPathname());

            if (preg_match('#/resources/js/(actions|routes|wayfinder)/#', $normalizedPath) === 1) {
                continue;
            }

            $contents = File::get($file->getPathname());

            foreach ($disallowedFragments as $fragment) {
                $this->assertStringNotContainsString(
                    $fragment,
                    $contents,
                    "Frontend file {$normalizedPath} must not import {$fragment} because it is omitted in APP_ENV=production builds.",
                );
            }
        }
    }

    public function test_customer_appearance_settings_renders_with_authenticated_verified_user(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'web')
            ->get(route('appearance.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/appearance')
                ->where('auth.user.email', $user->email)
                ->missing('auth.owner')
                ->missing('auth.admin'),
            );
    }

    public function test_css_design_tokens_define_malonstays_light_and_dark_palette_without_discontinued_hexes(): void
    {
        $appCss = file_get_contents(resource_path('css/app.css'));
        $portalsCss = file_get_contents(resource_path('css/portals.css'));

        $this->assertIsString($appCss);
        $this->assertIsString($portalsCss);

        $canonicalPalette = [
            '#F9F6F1',
            '#E6D8C9',
            '#C5B6A6',
            '#9A8B7D',
            '#2E2A26',
            '#7A8166',
        ];

        foreach ($canonicalPalette as $hex) {
            $this->assertStringContainsStringIgnoringCase($hex, $appCss);
        }

        foreach (['--surface:', '--surface-elevated:', '--divider:', '--selected-bg:', '--overlay:'] as $token) {
            $this->assertStringContainsString($token, $appCss);
        }

        foreach (['.malon-public', '.malon-auth', '.malon-portal'] as $scope) {
            $this->assertStringContainsString($scope, $portalsCss);
        }

        // Prevent unlayered `.dark` overrides from overriding explicit dark-on-sand contrast helpers
        $this->assertStringNotContainsString('.dark .malon-portal .text-malon-charcoal', $portalsCss);
        $this->assertStringNotContainsString('.dark .malon-public .text-malon-charcoal', $portalsCss);

        $discontinuedHexes = [
            '#442F41',
            '#FF7A67',
            '#FFB6A3',
            '#FFF4EE',
            '#8B6B82',
            '#E6E0DB',
            '#2B1B29',
            '#362234',
            '#160E15',
            '#3A2438',
        ];

        foreach ($discontinuedHexes as $bannedHex) {
            $this->assertStringNotContainsStringIgnoringCase($bannedHex, $appCss);
            $this->assertStringNotContainsStringIgnoringCase($bannedHex, $portalsCss);
        }
    }

    public function test_wcag_aa_contrast_ratios_hold_for_malonstays_light_and_dark_web_pairs(): void
    {
        $pairs = [
            // Light mode
            'Light Charcoal text on Warm Ivory' => ['#2E2A26', '#F9F6F1', 4.5],
            'Light Charcoal text on White card' => ['#2E2A26', '#FFFFFF', 4.5],
            'Light Muted text on Warm Ivory' => ['#5C534A', '#F9F6F1', 4.5],
            'Light Primary CTA Ivory on Charcoal' => ['#F9F6F1', '#2E2A26', 4.5],
            'Light Selected Pill Charcoal on Sand' => ['#2E2A26', '#E6D8C9', 4.5],
            // Dark mode
            'Dark Ivory text on Charcoal' => ['#F9F6F1', '#2E2A26', 4.5],
            'Dark Ivory text on Elevated Charcoal' => ['#F9F6F1', '#38332E', 4.5],
            'Dark Taupe secondary text on Elevated Charcoal' => ['#C5B6A6', '#38332E', 4.5],
            'Dark Primary CTA Charcoal on Sand' => ['#2E2A26', '#E6D8C9', 4.5],
            'Dark Selected Ivory on Surface Charcoal' => ['#F9F6F1', '#423C36', 4.5],
            // Architectural UI / non-text accents
            'Light Border Taupe on White' => ['#9A8B7D', '#FFFFFF', 3.0],
        ];

        foreach ($pairs as $label => [$foreground, $background, $minimumRatio]) {
            $ratio = $this->contrastRatio($foreground, $background);
            $this->assertGreaterThanOrEqual(
                $minimumRatio,
                $ratio,
                sprintf('Contrast ratio failed for "%s": %.2f:1 < %.1f:1', $label, $ratio, $minimumRatio),
            );
        }

        $manifestPath = public_path('build/manifest.json');
        if (is_file($manifestPath)) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true);
            $cssRelative = $manifest['resources/css/app.css']['file'] ?? null;
            if (is_string($cssRelative) && is_file(public_path('build/'.$cssRelative))) {
                $compiledCss = (string) file_get_contents(public_path('build/'.$cssRelative));
                foreach (['#442f41', '#ff7a67', '#ffb6a3', '#fff4ee', '#160e15'] as $legacy) {
                    $this->assertStringNotContainsStringIgnoringCase($legacy, $compiledCss);
                }
            }
        }
    }

    public function test_production_brand_assets_and_manrope_poppins_typography_are_integrated(): void
    {
        $requiredMasters = [
            'brand/masters/Malon-Stays - Main Logo@4x.png',
            'brand/masters/Malon-Stays - TextLogo-Lightmode@4x.png',
            'brand/masters/Malon-Stays - TextLogo-Darkmode@4x.png',
            'brand/masters/Malon-Stays - AppIcon-light@4x.png',
            'brand/masters/Malon-Stays - AppIcon-Dark@4x.png',
            'brand/masters/Malon-Stays - Favicon@4x.png',
            'brand/masters/Malon-Stays - Favicon-darkmode@4x.png',
            'brand/masters/Malon-Stays - Color Palette & Typography@4x.png',
        ];

        foreach ($requiredMasters as $relativePath) {
            $fullPath = resource_path($relativePath);
            $this->assertFileExists($fullPath, "Missing non-public brand master: {$relativePath}");
            $this->assertGreaterThan(0, (int) filesize($fullPath));
        }

        $this->assertDirectoryDoesNotExist(public_path('brand/malon/masters'));

        $requiredAssets = [
            'brand/malon/logos/logo-primary.png',
            'brand/malon/logos/logo-light.png',
            'brand/malon/logos/logo-dark.png',
            'brand/malon/symbols/symbol-light.png',
            'brand/malon/symbols/symbol-dark.png',
            'brand/malon/icons/app-icon-light.png',
            'brand/malon/icons/app-icon-dark.png',
            'brand/malon/app/notification-icon.png',
            'brand/malon/social/og-malonstays-cover.png',
            'favicon.ico',
            'favicon-16x16.png',
            'favicon-32x32.png',
            'favicon-48x48.png',
            'favicon-light-16x16.png',
            'favicon-light-32x32.png',
            'favicon-light-48x48.png',
            'favicon-dark-16x16.png',
            'favicon-dark-32x32.png',
            'favicon-dark-48x48.png',
            'favicon-dark.png',
            'favicon-light.png',
            'apple-touch-icon.png',
            'pwa/icon-192x192.png',
            'pwa/icon-512x512.png',
            'pwa/icon-maskable-192x192.png',
            'pwa/icon-maskable-512x512.png',
            'images/public/og-malonstays-cover.jpg',
            'images/public/og-malonstays-cover.webp',
        ];

        foreach ($requiredAssets as $relativePath) {
            $fullPath = public_path($relativePath);
            $this->assertFileExists($fullPath, "Missing production asset: {$relativePath}");
            $this->assertGreaterThan(0, (int) filesize($fullPath));
        }

        $appCss = (string) file_get_contents(resource_path('css/app.css'));
        $viteConfig = (string) file_get_contents(base_path('vite.config.ts'));
        $brandRegistry = (string) file_get_contents(resource_path('js/config/brand-assets.ts'));
        $brandLogo = (string) file_get_contents(resource_path('js/components/brand/brand-logo.tsx'));
        $swJs = (string) file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString('--font-primary-family: \'Manrope\'', $appCss);
        $this->assertStringContainsString('--font-secondary-family: \'Poppins\'', $appCss);
        $this->assertStringNotContainsString('Montserrat', $appCss);
        $this->assertStringNotContainsString('Nunito', $appCss);

        $this->assertStringContainsString("bunny('Manrope'", $viteConfig);
        $this->assertStringContainsString("bunny('Poppins'", $viteConfig);
        $this->assertStringNotContainsString('Montserrat', $viteConfig);
        $this->assertStringNotContainsString('Nunito', $viteConfig);

        $this->assertStringContainsString('/brand/malon/logos/logo-primary.png', $brandRegistry);
        $this->assertStringContainsString('/brand/malon/logos/logo-light.png', $brandRegistry);
        $this->assertStringContainsString('/brand/malon/logos/logo-dark.png', $brandRegistry);
        $this->assertStringContainsString('/brand/malon/symbols/symbol-light.png', $brandRegistry);
        $this->assertStringContainsString('/brand/malon/symbols/symbol-dark.png', $brandRegistry);
        $this->assertStringNotContainsString('null as string | null', $brandRegistry);
        $this->assertStringNotContainsString('Temporary text-only', $brandLogo);

        $this->assertStringContainsString('2026-12-08-v1', $swJs);
        $this->assertStringContainsString('/cashfree', $swJs);
        $this->assertStringContainsString('/brand/malon/logos/logo-primary.png', $swJs);
        $this->assertStringContainsString('/brand/malon/mascot/offline.webp', $swJs);

        // Verify opaque full-bleed square PWA and Apple touch icons (no pre-rounded alpha corners)
        foreach (['pwa/icon-192x192.png', 'pwa/icon-512x512.png', 'pwa/icon-maskable-192x192.png', 'pwa/icon-maskable-512x512.png', 'apple-touch-icon.png'] as $opaqueIcon) {
            $im = imagecreatefrompng(public_path($opaqueIcon));
            $this->assertNotFalse($im, "Failed to load PNG: {$opaqueIcon}");
            $cornerAlpha = (imagecolorat($im, 0, 0) >> 24) & 0x7F;
            $this->assertSame(0, $cornerAlpha, "Expected opaque square corner on {$opaqueIcon}");
            imagedestroy($im);
        }
    }

    private function contrastRatio(string $hexA, string $hexB): float
    {
        $lumA = $this->relativeLuminance($hexA);
        $lumB = $this->relativeLuminance($hexB);
        $lighter = max($lumA, $lumB);
        $darker = min($lumA, $lumB);

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    private function relativeLuminance(string $hex): float
    {
        $clean = ltrim($hex, '#');
        $channels = [
            hexdec(substr($clean, 0, 2)) / 255,
            hexdec(substr($clean, 2, 2)) / 255,
            hexdec(substr($clean, 4, 2)) / 255,
        ];

        $linear = array_map(static function (float $c): float {
            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, $channels);

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }
}
