<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\City;
use App\Models\Owner;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Throwable;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'appUrl' => rtrim((string) config('app.url'), '/'),
            'appearance' => $request->cookie('appearance') ?? 'light',
            'auth' => $this->resolvePortalAuth($request),
            'wishlistIds' => $this->resolveCustomerWishlistIds($request),
            'publicCities' => fn (): array => $this->resolvePublicCities($request),
            'flash' => fn (): array => [
                'status' => $request->session()->get('status'),
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'warning' => $request->session()->get('warning'),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'pwa' => [
                'webPushEnabled' => (bool) config('malon.notifications.channels.web_push.enabled', true)
                    && (string) config('malon.notifications.channels.web_push.vapid_public_key', '') !== '',
                'webPushPublicKey' => (string) config('malon.notifications.channels.web_push.vapid_public_key', ''),
            ],
        ];
    }

    /**
     * Resolve authentication props strictly for the active portal guard.
     *
     * @return array<string, mixed>
     */
    private function resolvePortalAuth(Request $request): array
    {
        if ($request->is('owner', 'owner/*') || $request->routeIs('owner.*')) {
            $owner = $request->user('owner');

            return [
                'owner' => $owner instanceof Owner ? $owner->toPortalArray() : null,
            ];
        }

        if ($request->is('admin', 'admin/*') || $request->routeIs('admin.*')) {
            $admin = $request->user('admin');

            return [
                'admin' => $admin instanceof Admin ? $admin->toPortalArray() : null,
            ];
        }

        $user = $request->user('web');

        return [
            'user' => $user instanceof User ? $user->toSharedAuthArray() : null,
        ];
    }

    /**
     * Share the authenticated customer's saved property IDs so wishlist state
     * never leaks across guests or different customer accounts.
     *
     * @return list<int>
     */
    private function resolveCustomerWishlistIds(Request $request): array
    {
        if (
            $request->is('owner', 'owner/*')
            || $request->routeIs('owner.*')
            || $request->is('admin', 'admin/*')
            || $request->routeIs('admin.*')
        ) {
            return [];
        }

        $user = $request->user('web');
        if (! $user instanceof User) {
            return [];
        }

        return array_values(
            $user->wishlists()
                ->pluck('property_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all(),
        );
    }

    /**
     * Share active Admin-managed cities for public navigation and footer links.
     *
     * @return list<array{name: string, slug: string}>
     */
    private function resolvePublicCities(Request $request): array
    {
        if (
            $request->is('owner', 'owner/*')
            || $request->routeIs('owner.*')
            || $request->is('admin', 'admin/*')
            || $request->routeIs('admin.*')
        ) {
            return [];
        }

        try {
            return array_values(
                City::query()
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('name')
                    ->get(['name', 'slug'])
                    ->map(static fn (City $city): array => [
                        'name' => $city->name,
                        'slug' => $city->slug,
                    ])
                    ->all(),
            );
        } catch (Throwable) {
            return [];
        }
    }
}
