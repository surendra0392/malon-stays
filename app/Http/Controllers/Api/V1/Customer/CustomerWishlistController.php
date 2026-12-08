<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Customer;

use App\Enums\PropertyOperationalStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PropertyCardResource;
use App\Models\CustomerWishlist;
use App\Models\Property;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerWishlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $perPage = max(1, min((int) $request->input('per_page', 15), 50));

        $properties = $user->wishlistedProperties()
            ->where('status', PropertyOperationalStatus::Active->value)
            ->where('is_verified', true)
            ->where('booking_eligible', true)
            ->with([
                'city',
                'category',
                'roomTypes' => fn ($q) => $q->where('is_active', true),
                'media',
                'ratingSummary',
            ])
            ->latest('customer_wishlists.created_at')
            ->paginate($perPage);

        $paginationMeta = [
            'current_page' => $properties->currentPage(),
            'last_page' => $properties->lastPage(),
            'per_page' => $properties->perPage(),
            'total' => $properties->total(),
        ];

        return response()->json([
            'success' => true,
            'data' => PropertyCardResource::collection($properties->items()),
            'meta' => array_merge([
                'request_id' => $request->header('X-Request-ID') ?? (string) str()->uuid(),
                'timestamp' => now()->toIso8601String(),
            ], $paginationMeta),
            'pagination' => $paginationMeta,
        ]);
    }

    public function store(Request $request, Property $property): JsonResponse
    {
        if (! $this->isWishlistEligible($property)) {
            return response()->json([
                'success' => false,
                'message' => 'Property is not available to save.',
            ], 422);
        }

        /** @var User $user */
        $user = $request->user();

        CustomerWishlist::query()->firstOrCreate([
            'user_id' => $user->id,
            'property_id' => $property->id,
        ]);

        return response()->json([
            'success' => true,
            'wishlisted' => true,
            'property_id' => $property->id,
            'message' => 'Property added to wishlist.',
        ], 201);
    }

    public function toggle(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $existing = CustomerWishlist::query()
            ->where('user_id', $user->id)
            ->where('property_id', $property->id)
            ->first();

        if ($existing instanceof CustomerWishlist) {
            $existing->delete();
            $wishlisted = false;
        } else {
            if (! $this->isWishlistEligible($property)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Property is not available to save.',
                ], 422);
            }

            CustomerWishlist::query()->firstOrCreate([
                'user_id' => $user->id,
                'property_id' => $property->id,
            ]);
            $wishlisted = true;
        }

        return response()->json([
            'success' => true,
            'wishlisted' => $wishlisted,
            'property_id' => $property->id,
        ]);
    }

    public function destroy(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        CustomerWishlist::query()
            ->where('user_id', $user->id)
            ->where('property_id', $property->id)
            ->delete();

        return response()->json([
            'success' => true,
            'wishlisted' => false,
            'property_id' => $property->id,
            'message' => 'Property removed from wishlist.',
        ]);
    }

    private function isWishlistEligible(Property $property): bool
    {
        return $property->status === PropertyOperationalStatus::Active
            && (bool) $property->is_verified
            && (bool) $property->booking_eligible;
    }
}
