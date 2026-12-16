<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PaymentGateway;
use App\Models\Amenity;
use App\Models\CustomerIdentityVerification;
use App\Models\OwnerBusinessProfile;
use App\Models\OwnerVerificationApplication;
use App\Models\OwnerVerificationDocument;
use App\Models\PlatformSetting;
use App\Models\Property;
use App\Models\PropertyAmenity;
use App\Models\PropertyAvailabilityBlock;
use App\Models\PropertyMedia;
use App\Models\PropertyRoom;
use App\Models\PropertyRoomType;
use App\Models\PropertyRoomTypeAmenity;
use App\Models\PropertyVerificationApplication;
use App\Models\PropertyVerificationDocument;
use App\Models\Reservation;
use App\Policies\AmenityPolicy;
use App\Policies\CustomerIdentityVerificationPolicy;
use App\Policies\OwnerBusinessProfilePolicy;
use App\Policies\OwnerVerificationApplicationPolicy;
use App\Policies\OwnerVerificationDocumentPolicy;
use App\Policies\PropertyAmenityPolicy;
use App\Policies\PropertyAvailabilityBlockPolicy;
use App\Policies\PropertyMediaPolicy;
use App\Policies\PropertyPolicy;
use App\Policies\PropertyRoomPolicy;
use App\Policies\PropertyRoomTypeAmenityPolicy;
use App\Policies\PropertyRoomTypePolicy;
use App\Policies\PropertyVerificationApplicationPolicy;
use App\Policies\PropertyVerificationDocumentPolicy;
use App\Policies\ReservationPolicy;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use App\Services\Payments\RazorpayGateway;
use App\Services\Payments\RazorpayRouteService;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(CashfreeGateway::class, function (): CashfreeGateway {
            $clientId = trim((string) (PlatformSetting::get('integrations.cashfree_client_id') ?: config('cashfree.client_id', '')));
            $clientSecret = trim((string) (PlatformSetting::get('integrations.cashfree_client_secret') ?: config('cashfree.client_secret', '')));
            $apiVersion = trim((string) (PlatformSetting::get('integrations.cashfree_api_version') ?: config('cashfree.api_version', CashfreeGateway::DEFAULT_API_VERSION)));
            $enabledSetting = PlatformSetting::get('integrations.cashfree_enabled');
            $enabled = $enabledSetting !== null
                ? filter_var($enabledSetting, FILTER_VALIDATE_BOOLEAN)
                : (bool) config('cashfree.enabled', false);

            $envMode = strtolower(trim((string) config('cashfree.mode', 'sandbox')));
            $adminMode = PlatformSetting::get('integrations.cashfree_mode');
            $requestedMode = is_string($adminMode) && trim($adminMode) !== ''
                ? strtolower(trim($adminMode))
                : $envMode;

            $liveEnabled = $this->cashfreeLiveEnabled($requestedMode);
            if (! app()->isProduction() && $requestedMode === 'production') {
                throw new \RuntimeException('CRITICAL SAFETY SAFEGUARD: Cashfree production mode cannot be used outside production.');
            }

            return new CashfreeGateway(
                clientId: $clientId,
                clientSecret: $clientSecret,
                mode: $requestedMode,
                apiVersion: $apiVersion !== '' ? $apiVersion : CashfreeGateway::DEFAULT_API_VERSION,
                enabled: $enabled,
                liveEnabled: $liveEnabled,
                webhookToleranceSeconds: (int) config('cashfree.webhook_tolerance_seconds', 300),
                webhookMaxRetryWindowSeconds: (int) config('cashfree.webhook_max_retry_window_seconds', 86400),
                webhookFutureSkewSeconds: (int) config('cashfree.webhook_future_skew_seconds', 60),
            );
        });

        // Cashfree Payments is the sole active payment gateway for all new MalonStays transactions.
        $this->app->bind(PaymentGateway::class, fn (): PaymentGateway => $this->app->make(CashfreeGateway::class));

        $this->app->bind(CashfreeEasySplitService::class, function (): CashfreeEasySplitService {
            $clientId = trim((string) (PlatformSetting::get('integrations.cashfree_client_id') ?: config('cashfree.client_id', '')));
            $clientSecret = trim((string) (PlatformSetting::get('integrations.cashfree_client_secret') ?: config('cashfree.client_secret', '')));
            $apiVersion = trim((string) config('cashfree.easy_split.api_version', CashfreeEasySplitService::DEFAULT_API_VERSION));
            $envMode = strtolower(trim((string) config('cashfree.mode', 'sandbox')));
            $adminMode = PlatformSetting::get('integrations.cashfree_mode');
            $requestedMode = is_string($adminMode) && trim($adminMode) !== ''
                ? strtolower(trim($adminMode))
                : $envMode;

            $easySplitEnabled = (bool) config('cashfree.easy_split.enabled', false);
            $adminEasySplit = PlatformSetting::get('integrations.cashfree_easy_split_enabled');
            if ($adminEasySplit !== null && ! filter_var($adminEasySplit, FILTER_VALIDATE_BOOLEAN)) {
                $easySplitEnabled = false;
            }

            return new CashfreeEasySplitService(
                clientId: $clientId,
                clientSecret: $clientSecret,
                mode: $requestedMode,
                apiVersion: $apiVersion !== '' ? $apiVersion : CashfreeEasySplitService::DEFAULT_API_VERSION,
                easySplitEnabled: $easySplitEnabled,
                liveEnabled: $this->cashfreeLiveEnabled($requestedMode),
                defaultScheduleOption: (int) config('cashfree.easy_split.schedule_option', 1),
                minSplitDelaySeconds: (int) config('cashfree.easy_split.min_split_delay_seconds', 120),
                maxSplitWindowDays: (int) config('cashfree.easy_split.max_split_window_days', 2),
                deferredHoldEnabled: (bool) config('cashfree.easy_split.deferred_hold_enabled', false),
                deferredHoldMaxDays: (int) config('cashfree.easy_split.deferred_hold_max_days', 45),
            );
        });

        // Legacy Razorpay bindings retained strictly for historical record inspection / compatibility tests (never active default).
        $this->app->singleton(RazorpayGateway::class, function (): RazorpayGateway {
            $keyId = (string) PlatformSetting::get('integrations.razorpay_key_id') ?: (string) config('malon.payments.razorpay.key_id', '');
            $keySecret = (string) PlatformSetting::get('integrations.razorpay_key_secret') ?: (string) config('malon.payments.razorpay.key_secret', '');
            $webhookSecret = (string) PlatformSetting::get('integrations.razorpay_webhook_secret') ?: (string) config('malon.payments.razorpay.webhook_secret', '');

            if (str_starts_with($keyId, 'rzp_live_') && ! app()->isProduction()) {
                throw new \RuntimeException('CRITICAL SAFETY SAFEGUARD: Live Razorpay credentials cannot be used outside production.');
            }

            return new RazorpayGateway(
                keyId: $keyId,
                keySecret: $keySecret,
                webhookSecret: $webhookSecret,
                liveEnabled: $this->razorpayLiveEnabled(),
            );
        });

        $this->app->singleton(RazorpayRouteService::class, function (): RazorpayRouteService {
            $keyId = (string) PlatformSetting::get('integrations.razorpay_key_id') ?: (string) config('malon.payments.razorpay.key_id', '');
            $keySecret = (string) PlatformSetting::get('integrations.razorpay_key_secret') ?: (string) config('malon.payments.razorpay.key_secret', '');

            return new RazorpayRouteService(
                keyId: $keyId,
                keySecret: $keySecret,
                routeEnabled: (bool) config('malon.settlements.route_enabled', false),
                liveEnabled: $this->razorpayLiveEnabled(),
            );
        });
    }

    private function cashfreeLiveEnabled(string $mode): bool
    {
        $cashfreeLive = (bool) config('cashfree.live_enabled', false);
        $globalLive = (bool) config('malon.payments.live_enabled', false);

        if (! app()->isProduction()) {
            return $cashfreeLive || $globalLive;
        }

        return $cashfreeLive && $globalLive && $mode === 'production';
    }

    private function razorpayLiveEnabled(): bool
    {
        if (! (bool) config('malon.payments.live_enabled', false)) {
            return false;
        }

        $adminMode = PlatformSetting::get('integrations.razorpay_mode');

        return $adminMode !== null ? $adminMode === 'live' : true;
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimiting();

        // Ensure long-running queue workers, CLI sessions, and persistent HTTP runtimes never retain stale in-memory PlatformSetting values.
        Queue::before(static fn (): null => PlatformSetting::clearMemo());
        Queue::after(static fn (): null => PlatformSetting::clearMemo());
        Queue::failing(static fn (): null => PlatformSetting::clearMemo());
        Event::listen(RequestHandled::class, static fn (): null => PlatformSetting::clearMemo());
        Event::listen(CommandStarting::class, static fn (): null => PlatformSetting::clearMemo());
        Event::listen(TransactionRolledBack::class, static fn (): null => PlatformSetting::clearMemo());

        Gate::policy(Amenity::class, AmenityPolicy::class);
        Gate::policy(OwnerBusinessProfile::class, OwnerBusinessProfilePolicy::class);
        Gate::policy(OwnerVerificationApplication::class, OwnerVerificationApplicationPolicy::class);
        Gate::policy(OwnerVerificationDocument::class, OwnerVerificationDocumentPolicy::class);
        Gate::policy(Property::class, PropertyPolicy::class);
        Gate::policy(PropertyAmenity::class, PropertyAmenityPolicy::class);
        Gate::policy(PropertyAvailabilityBlock::class, PropertyAvailabilityBlockPolicy::class);
        Gate::policy(PropertyRoomType::class, PropertyRoomTypePolicy::class);
        Gate::policy(PropertyRoomTypeAmenity::class, PropertyRoomTypeAmenityPolicy::class);
        Gate::policy(PropertyRoom::class, PropertyRoomPolicy::class);
        Gate::policy(PropertyMedia::class, PropertyMediaPolicy::class);
        Gate::policy(PropertyVerificationApplication::class, PropertyVerificationApplicationPolicy::class);
        Gate::policy(PropertyVerificationDocument::class, PropertyVerificationDocumentPolicy::class);
        Gate::policy(CustomerIdentityVerification::class, CustomerIdentityVerificationPolicy::class);
        Gate::policy(Reservation::class, ReservationPolicy::class);
    }

    /**
     * Configure API rate limits for public, authenticated and authentication endpoints.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request): Limit {
            $guestPerMinute = max(10, min(600, (int) PlatformSetting::get('security.api_rate_limit_per_minute', 60)));
            $user = $request->user('sanctum');

            if ($user !== null) {
                return Limit::perMinute(max(120, $guestPerMinute * 2))
                    ->by('api:user:'.$user::class.':'.$user->getAuthIdentifier());
            }

            return Limit::perMinute($guestPerMinute)->by('api:ip:'.$request->ip());
        });

        RateLimiter::for('api-auth', function (Request $request): Limit {
            return Limit::perMinute(10)
                ->by('api-auth:'.Str::lower(trim((string) $request->input('email', ''))).'|'.$request->ip());
        });

        RateLimiter::for('api-search', function (Request $request): Limit {
            return Limit::perMinute(120)->by('api:search:'.$request->ip());
        });

        RateLimiter::for('kyc-initiate', function (Request $request): Limit {
            $user = $request->user();
            $key = $user !== null ? 'kyc:user:'.$user->getAuthIdentifier() : 'kyc:ip:'.$request->ip();

            return Limit::perHour(10)->by($key);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // Surface lazy loading, missing attributes and discarded attributes everywhere except production.
        Model::shouldBeStrict(! app()->isProduction());

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );

        if ($this->app->isProduction() && str_starts_with(strtolower((string) config('app.url')), 'https://')) {
            URL::forceScheme('https');
        }
    }
}
