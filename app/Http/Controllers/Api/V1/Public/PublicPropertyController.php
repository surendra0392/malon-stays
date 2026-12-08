<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Public;

use App\Enums\AccommodationCategory;
use App\Enums\AmenityAvailability;
use App\Enums\AmenityVerificationStatus;
use App\Enums\OwnerStatus;
use App\Enums\PropertyAvailabilityBlockScope;
use App\Enums\PropertyAvailabilityBlockStatus;
use App\Enums\PropertyGenderPolicy;
use App\Enums\PropertyOperationalStatus;
use App\Enums\PropertyRoomStatus;
use App\Enums\PropertyRoomTypeMode;
use App\Enums\ReviewResponseStatus;
use App\Enums\ReviewStatus;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Reservations\QuoteReservationRequest;
use App\Http\Resources\Api\V1\PropertyCardResource;
use App\Http\Resources\Api\V1\PropertyDetailResource;
use App\Models\Property;
use App\Models\PropertyReview;
use App\Models\PropertyRoomType;
use App\Services\PropertySearchService;
use App\Services\ReservationAvailabilityService;
use App\Services\ReservationQuoteService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class PublicPropertyController extends ApiController
{
    public function index(
        Request $request,
        PropertySearchService $searchService,
        ReservationAvailabilityService $availabilityService,
    ): JsonResponse {
        $query = Property::query()
            ->where('status', PropertyOperationalStatus::Active)
            ->where('is_verified', true)
            ->where('booking_eligible', true)
            ->whereHas('owner', fn ($owner) => $owner->where('status', OwnerStatus::Active)->whereNotNull('email_verified_at'))
            ->whereRelation('city', 'is_active', true)
            ->whereRelation('category', 'is_active', true)
            ->with([
                'city',
                'category',
                'ratingSummary',
            ]);

        if ($request->filled('city')) {
            $cityParam = trim((string) $request->query('city'));
            $query->whereHas('city', function ($q) use ($cityParam): void {
                if (is_numeric($cityParam)) {
                    $q->where('id', (int) $cityParam);
                } else {
                    $q->where('slug', $cityParam)
                        ->orWhereRaw('LOWER(name) = ?', [strtolower($cityParam)]);
                }
            });
        }

        if ($request->filled('category')) {
            $rawCategories = $request->query('category');
            $catList = is_array($rawCategories) ? $rawCategories : explode(',', (string) $rawCategories);
            $catList = array_values(array_filter(array_map('trim', $catList), static fn (string $v): bool => $v !== ''));

            if ($catList !== []) {
                $targetSlugs = [];
                $numericIds = [];
                foreach ($catList as $catParam) {
                    if (is_numeric($catParam)) {
                        $numericIds[] = (int) $catParam;
                    } else {
                        $canonicalEnum = AccommodationCategory::tryFromLegacy($catParam);
                        $targetSlugs[] = $canonicalEnum ? $canonicalEnum->value : $catParam;
                    }
                }

                $query->whereHas('category', function ($q) use ($targetSlugs, $numericIds, $catList): void {
                    $q->where(function ($sub) use ($targetSlugs, $numericIds, $catList): void {
                        if ($targetSlugs !== []) {
                            $sub->orWhereIn('slug', $targetSlugs);
                        }
                        $sub->orWhereIn('code', $catList);
                        if ($numericIds !== []) {
                            $sub->orWhereIn('id', $numericIds);
                        }
                    });
                });
            }
        }

        $searchedLocality = $request->filled('locality') ? trim((string) $request->query('locality')) : null;
        $refCoords = $searchService->resolveReferenceCoordinates([
            'lat' => $request->query('lat'),
            'lng' => $request->query('lng'),
            'locality' => $searchedLocality,
            'city' => $request->query('city'),
        ]);

        // Only hard-filter by locality text if neither city nor reference coordinates exist
        // so nearby properties in the same city/radius are preserved and scored by distance.
        if ($searchedLocality !== null && $searchedLocality !== '' && ! $request->filled('city') && $refCoords === null) {
            $escapedLocality = addcslashes($searchedLocality, '\\%_');
            $query->where(function ($q) use ($escapedLocality): void {
                $q->where('locality', 'like', "%{$escapedLocality}%")
                    ->orWhere('name', 'like', "%{$escapedLocality}%");
            });
        }

        $hasCheckInParam = $request->has('check_in_date') || $request->has('check_in');
        $hasCheckOutParam = $request->has('check_out_date') || $request->has('check_out');

        $checkInVal = $request->query('check_in_date') ?? $request->query('check_in');
        $checkOutVal = $request->query('check_out_date') ?? $request->query('check_out');

        $isCheckInProvided = $hasCheckInParam && $checkInVal !== null && trim((string) $checkInVal) !== '';
        $isCheckOutProvided = $hasCheckOutParam && $checkOutVal !== null && trim((string) $checkOutVal) !== '';

        $stayFilterCheckIn = null;
        $stayFilterCheckOut = null;
        $requestedQuantity = min(max(1, (int) ($request->query('quantity') ?? $request->query('guests') ?? $request->query('guest_count') ?? 1)), 20);

        if ($hasCheckInParam || $hasCheckOutParam || $isCheckInProvided || $isCheckOutProvided) {
            if (! $isCheckInProvided || ! $isCheckOutProvided) {
                return $this->error(
                    'Both check-in date and check-out date must be provided together.',
                    'VALIDATION_ERROR',
                    422,
                    [
                        'check_in_date' => ! $isCheckInProvided ? ['Check-in date is required when searching by stay dates.'] : [],
                        'check_out_date' => ! $isCheckOutProvided ? ['Check-out date is required when searching by stay dates.'] : [],
                    ]
                );
            }

            try {
                $timezone = (string) config('malon.pricing.timezone', 'Asia/Kolkata');
                $checkIn = CarbonImmutable::parse((string) $checkInVal, $timezone)->startOfDay();
                $checkOut = CarbonImmutable::parse((string) $checkOutVal, $timezone)->startOfDay();
            } catch (\Throwable) {
                return $this->error(
                    'Invalid date format provided for check-in or check-out.',
                    'VALIDATION_ERROR',
                    422,
                    ['dates' => ['Check-in and check-out must be valid date strings (YYYY-MM-DD).']]
                );
            }

            $today = CarbonImmutable::now($timezone)->startOfDay();
            if ($checkIn->lessThan($today)) {
                return $this->error(
                    'Check-in date cannot be in the past.',
                    'VALIDATION_ERROR',
                    422,
                    ['check_in_date' => ['The check-in date cannot be earlier than today.']]
                );
            }

            if ($checkOut->lessThanOrEqualTo($checkIn)) {
                return $this->error(
                    'Check-out date must be strictly after check-in date.',
                    'VALIDATION_ERROR',
                    422,
                    ['check_out_date' => ['The check-out date must be at least one day after the check-in date.']]
                );
            }

            $stayFilterCheckIn = $checkIn;
            $stayFilterCheckOut = $checkOut;

            $start = $checkIn->toDateString();
            $endInclusive = $checkOut->subDay()->toDateString();

            $query->whereDoesntHave('availabilityBlocks', function ($q) use ($start, $endInclusive): void {
                $q->where('scope', PropertyAvailabilityBlockScope::Property->value)
                    ->where('status', PropertyAvailabilityBlockStatus::Active->value)
                    ->whereDate('start_date', '<=', $endInclusive)
                    ->whereDate('end_date', '>=', $start);
            });

            $query->whereHas('roomTypes', function ($rt) use ($start, $endInclusive): void {
                $rt->where('is_active', true)
                    ->whereDoesntHave('property.availabilityBlocks', function ($q) use ($start, $endInclusive): void {
                        $q->where('scope', PropertyAvailabilityBlockScope::RoomType->value)
                            ->where('status', PropertyAvailabilityBlockStatus::Active->value)
                            ->whereColumn('property_availability_blocks.property_room_type_id', 'property_room_types.id')
                            ->whereDate('start_date', '<=', $endInclusive)
                            ->whereDate('end_date', '>=', $start);
                    })
                    ->whereHas('rooms', function ($room) use ($start, $endInclusive): void {
                        $room->where('operational_status', PropertyRoomStatus::Active->value)
                            ->whereDoesntHave('property.availabilityBlocks', function ($q) use ($start, $endInclusive): void {
                                $q->where('scope', PropertyAvailabilityBlockScope::Room->value)
                                    ->where('status', PropertyAvailabilityBlockStatus::Active->value)
                                    ->whereColumn('property_availability_blocks.property_room_id', 'property_rooms.id')
                                    ->whereDate('start_date', '<=', $endInclusive)
                                    ->whereDate('end_date', '>=', $start);
                            });
                    });
            });
        }

        $foodMeals = $this->parseCsvOrArray($request->query('food_meals'));
        if ($request->boolean('breakfast') || in_array('breakfast', $foodMeals, true)) {
            $query->where('breakfast_included', true);
        }
        if ($request->boolean('lunch') || in_array('lunch', $foodMeals, true)) {
            $query->where('lunch_included', true);
        }
        if ($request->boolean('dinner') || in_array('dinner', $foodMeals, true)) {
            $query->where('dinner_included', true);
        }

        $amenityIds = array_values(array_filter(array_map('intval', $this->parseCsvOrArray($request->query('amenities'))), static fn (int $v): bool => $v > 0));
        foreach ($amenityIds as $amenityId) {
            $query->where(function ($aq) use ($amenityId): void {
                $aq->whereHas('currentAmenityAssignments', static function ($q) use ($amenityId): void {
                    $q->where('amenity_id', $amenityId)
                        ->where('status', AmenityVerificationStatus::Approved->value)
                        ->where('is_customer_visible', true)
                        ->where('availability', '!=', AmenityAvailability::NotAvailable->value)
                        ->whereHas('amenity', static fn ($inner) => $inner->where('is_active', true)->where('is_customer_visible', true));
                })->orWhereHas('roomTypes', static function ($rt) use ($amenityId): void {
                    $rt->where('is_active', true)
                        ->whereHas('currentAmenityAssignments', static function ($q) use ($amenityId): void {
                            $q->where('amenity_id', $amenityId)
                                ->where('status', AmenityVerificationStatus::Approved->value)
                                ->where('is_customer_visible', true)
                                ->where('availability', '!=', AmenityAvailability::NotAvailable->value)
                                ->whereHas('amenity', static fn ($inner) => $inner->where('is_active', true)->where('is_customer_visible', true));
                        });
                });
            });
        }

        $acInput = $request->query('ac');
        $ac = $this->parseCsvOrArray($acInput);
        $airConditioned = null;
        if ($request->filled('ac')) {
            $hasAc = in_array('ac', $ac, true);
            $hasNonAc = in_array('non_ac', $ac, true);
            $airConditioned = match (true) {
                $hasAc && $hasNonAc => null,
                $hasAc => true,
                $hasNonAc => false,
                default => $request->boolean('ac'),
            };
        }

        $genderPolicy = match (strtolower((string) ($request->query('gender') ?? $request->query('gender_preference')))) {
            'male', 'male_only' => PropertyGenderPolicy::MaleOnly,
            'female', 'female_only' => PropertyGenderPolicy::FemaleOnly,
            'both', 'all_genders', 'mixed' => PropertyGenderPolicy::AllGenders,
            default => null,
        };
        $sharingCapacities = array_values(array_filter(array_map('intval', $this->parseCsvOrArray($request->query('sharing_capacity'))), static fn (int $value): bool => $value > 0));
        $wantsPrivate = in_array(1, $sharingCapacities, true);
        $sharedCapacities = array_values(array_filter($sharingCapacities, static fn (int $value): bool => $value > 1));

        $durationType = in_array((string) $request->query('duration_type', 'monthly'), ['daily', 'weekly', 'monthly'], true)
            ? (string) $request->query('duration_type', 'monthly')
            : 'monthly';
        $rateColumn = match ($durationType) {
            'daily' => 'daily_rate_minor',
            'weekly' => 'weekly_rate_minor',
            default => 'monthly_rate_minor',
        };

        $applyRoomFilters = static function ($rooms) use ($request, $airConditioned, $genderPolicy, $sharingCapacities, $wantsPrivate, $sharedCapacities, $rateColumn): void {
            $rooms->where('is_active', true)
                ->whereRelation('rooms', 'operational_status', PropertyRoomStatus::Active)
                ->where(static function ($rq): void {
                    $rq->where('daily_rate_minor', '>', 0)
                        ->orWhere('weekly_rate_minor', '>', 0)
                        ->orWhere('monthly_rate_minor', '>', 0);
                })
                ->when($request->filled('duration_type'), fn ($query) => $query->where($rateColumn, '>', 0))
                ->when($airConditioned !== null, fn ($query) => $query->where('is_air_conditioned', $airConditioned))
                ->when($request->boolean('early_check_in'), fn ($query) => $query->where('early_check_in_enabled', true))
                ->when($genderPolicy !== null, fn ($query) => $query->where('gender_policy', $genderPolicy))
                ->when($sharingCapacities !== [], function ($query) use ($wantsPrivate, $sharedCapacities): void {
                    $query->where(function ($sq) use ($wantsPrivate, $sharedCapacities): void {
                        if ($wantsPrivate) {
                            $sq->orWhere(function ($pq): void {
                                $pq->where('accommodation_mode', PropertyRoomTypeMode::Private->value)
                                    ->orWhere('sharing_capacity', 1);
                            });
                        }
                        if ($sharedCapacities !== []) {
                            $sq->orWhere(function ($shq) use ($sharedCapacities): void {
                                $shq->where('accommodation_mode', PropertyRoomTypeMode::Shared->value)
                                    ->whereIn('sharing_capacity', $sharedCapacities);
                            });
                        }
                    });
                })
                ->when($request->filled('min_price'), fn ($query) => $query->where($rateColumn, '>=', $request->integer('min_price')))
                ->when($request->filled('max_price'), fn ($query) => $query->where($rateColumn, '<=', $request->integer('max_price')));
        };

        $query->withWhereHas('roomTypes', $applyRoomFilters);

        if ($request->filled('min_rating') && is_numeric($request->query('min_rating'))) {
            $minRating = (float) $request->query('min_rating');
            if ($minRating > 0) {
                $query->whereHas('ratingSummary', static function ($q) use ($minRating): void {
                    $q->where('published_review_count', '>', 0)
                        ->where('average_rating', '>=', $minRating);
                });
            }
        }

        $perPage = max(1, min((int) ($request->query('per_page', 12)), 50));
        $page = max(1, (int) ($request->query('page', 1)));
        $sort = (string) ($request->query('sort', ($searchedLocality !== null || $refCoords !== null) ? 'relevant' : 'recent'));

        if ($stayFilterCheckIn === null && $refCoords === null && $searchedLocality === null && $sort === 'recent') {
            $paginated = $query->with('media')->latest('id')->paginate($perPage, page: $page);

            return $this->propertyPage($paginated, $searchedLocality, $refCoords);
        }

        $properties = $query->latest('id')->get();

        if ($stayFilterCheckIn !== null) {
            $inventory = $availabilityService->loadSearchInventory(
                $properties->flatMap(fn (Property $property) => $property->roomTypes),
                $stayFilterCheckIn->toDateString(),
                $stayFilterCheckOut->toDateString(),
            );
            $properties = $properties->filter(function (Property $property) use ($stayFilterCheckIn, $stayFilterCheckOut, $requestedQuantity, $availabilityService, $inventory): bool {
                $availableRoomTypes = $property->roomTypes->filter(function (PropertyRoomType $roomType) use ($availabilityService, $stayFilterCheckIn, $stayFilterCheckOut, $requestedQuantity, $inventory): bool {
                    return $availabilityService->stayCapacity(
                        $roomType,
                        $stayFilterCheckIn->toDateString(),
                        $stayFilterCheckOut->toDateString(),
                        $requestedQuantity,
                        searchInventory: $inventory[$roomType->id] ?? null,
                    )['available'];
                })->values();

                $property->setRelation('roomTypes', $availableRoomTypes);

                return $availableRoomTypes->isNotEmpty();
            })->values();
        }

        // Annotate each property with distance & locality match
        $properties->each(function (Property $property) use ($refCoords, $searchedLocality, $searchService): void {
            $distKm = null;
            $coords = $property->resolvedCoordinates();
            if ($refCoords !== null && $coords !== null) {
                $distKm = $searchService->calculateDistanceKm(
                    $refCoords['lat'],
                    $refCoords['lng'],
                    $coords['latitude'],
                    $coords['longitude'],
                );
            }

            $isExactLocality = false;
            if ($searchedLocality !== null && $searchedLocality !== '' && $property->locality) {
                $isExactLocality = stripos($property->locality, $searchedLocality) !== false
                    || stripos($searchedLocality, $property->locality) !== false;
            }

            $property->setAttribute('distance_km', $distKm);
            $property->setAttribute('distance_label', $searchService->formatDistanceLabel($distKm, $refCoords));
            $property->setAttribute('is_locality_match', $searchedLocality !== null ? $isExactLocality : null);
        });

        $sorted = match ($sort) {
            'distance_asc' => $properties->sortBy(static fn (Property $p): float => $p->getAttribute('distance_km') ?? 99999.0)->values(),
            'distance_desc' => $properties->sortByDesc(static fn (Property $p): float => $p->getAttribute('distance_km') ?? -1.0)->values(),
            'price_asc' => $properties->sortBy(static fn (Property $p): int => (int) ($p->roomTypes->where($rateColumn, '>', 0)->min($rateColumn) ?? PHP_INT_MAX))->values(),
            'price_desc' => $properties->sortByDesc(static fn (Property $p): int => (int) ($p->roomTypes->where($rateColumn, '>', 0)->min($rateColumn) ?? 0))->values(),
            'highest_rated' => $properties->sort(static function (Property $a, Property $b): int {
                $ratingA = $a->ratingSummary ? (float) $a->ratingSummary->average_rating : 0.0;
                $ratingB = $b->ratingSummary ? (float) $b->ratingSummary->average_rating : 0.0;
                $cmp = $ratingB <=> $ratingA;

                $countA = $a->ratingSummary ? (int) $a->ratingSummary->published_review_count : 0;
                $countB = $b->ratingSummary ? (int) $b->ratingSummary->published_review_count : 0;

                return $cmp !== 0 ? $cmp : ($countB <=> $countA);
            })->values(),
            'relevant' => $properties->sort(static function (Property $a, Property $b): int {
                $aMatch = $a->getAttribute('is_locality_match') ? 0 : 1;
                $bMatch = $b->getAttribute('is_locality_match') ? 0 : 1;
                if ($aMatch !== $bMatch) {
                    return $aMatch <=> $bMatch;
                }
                $aDist = $a->getAttribute('distance_km') ?? 99999.0;
                $bDist = $b->getAttribute('distance_km') ?? 99999.0;
                if ($aDist !== $bDist) {
                    return $aDist <=> $bDist;
                }

                return $b->id <=> $a->id;
            })->values(),
            default => $properties->values(),
        };

        $total = $sorted->count();
        $paginated = new LengthAwarePaginator(
            $sorted->forPage($page, $perPage)->values(),
            $total,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        $paginated->getCollection()->load('media');

        return $this->propertyPage($paginated, $searchedLocality, $refCoords);
    }

    /**
     * @param  LengthAwarePaginator<int, Property>  $paginated
     * @param  array{lat: float, lng: float, source: string, label: ?string}|null  $refCoords
     */
    private function propertyPage(LengthAwarePaginator $paginated, ?string $searchedLocality, ?array $refCoords): JsonResponse
    {
        return $this->success(
            PropertyCardResource::collection($paginated->items()),
            'Properties retrieved successfully',
            200,
            [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'searched_locality' => $searchedLocality,
                'reference_coordinates' => $refCoords,
            ]
        );
    }

    public function show(string $slug): JsonResponse
    {
        $property = Property::query()
            ->where('status', PropertyOperationalStatus::Active)
            ->where('is_verified', true)
            ->where('booking_eligible', true)
            ->whereHas('owner', fn ($owner) => $owner->where('status', OwnerStatus::Active)->whereNotNull('email_verified_at'))
            ->whereRelation('city', 'is_active', true)
            ->whereRelation('category', 'is_active', true)
            ->where(function ($q) use ($slug): void {
                $q->where('slug', $slug)
                    ->orWhere('id', is_numeric($slug) ? (int) $slug : 0);
            })
            ->with([
                'city',
                'category',
                'roomTypes' => static fn ($q) => $q->where('is_active', true)->orderBy('display_order')->orderBy('id'),
                'roomTypes.rooms' => static fn ($q) => $q->where('operational_status', PropertyRoomStatus::Active->value),
                'media',
                'ratingSummary',
                'currentAmenityAssignments.amenity.category',
                'reviews' => static fn ($q) => $q->where('status', ReviewStatus::Published->value)
                    ->with(['response' => static fn ($rq) => $rq->where('status', ReviewResponseStatus::Published->value)])
                    ->latest('published_at')
                    ->limit(10),
            ])
            ->first();

        if ($property === null) {
            return $this->error("Property '{$slug}' not found or not currently available for booking.", 'PROPERTY_NOT_FOUND', 404);
        }

        return $this->success(new PropertyDetailResource($property));
    }

    public function quote(
        QuoteReservationRequest $request,
        Property $property,
        ReservationQuoteService $quotes,
    ): JsonResponse {
        if ($property->status !== PropertyOperationalStatus::Active || ! $property->is_verified || ! $property->booking_eligible) {
            return $this->error('This property is not currently available for booking.', 'PROPERTY_NOT_BOOKABLE', 404);
        }

        $validated = $request->validated();
        $roomType = PropertyRoomType::query()
            ->where('property_id', $property->id)
            ->whereKey((int) $validated['property_room_type_id'])
            ->first();

        if ($roomType === null) {
            return $this->error('The selected room type is not valid for this property.', 'INVALID_ROOM_TYPE', 422);
        }

        $quoteResult = $quotes->quote(
            $property,
            $roomType,
            (string) $validated['check_in_date'],
            (string) $validated['duration_type'],
            (int) $validated['duration_quantity'],
            (int) $validated['quantity'],
            $validated['requested_arrival_time'] ?? null,
        );

        if (! $quoteResult['eligible'] || ! is_array($quoteResult['quote'])) {
            return $this->error(
                implode(' ', $quoteResult['errors']),
                'QUOTE_INELIGIBLE',
                422,
                ['errors' => $quoteResult['errors']]
            );
        }

        return $this->success(
            $quotes->formatApiQuotePayload($property, $roomType, $quoteResult),
            'Stay quote retrieved successfully.'
        );
    }

    public function reviews(Request $request, string $slug): JsonResponse
    {
        $property = Property::query()
            ->where('status', PropertyOperationalStatus::Active)
            ->where('is_verified', true)
            ->where(function ($q) use ($slug): void {
                $q->where('slug', $slug)
                    ->orWhere('id', is_numeric($slug) ? (int) $slug : 0);
            })
            ->first();

        if ($property === null) {
            return $this->error("Property '{$slug}' not found.", 'PROPERTY_NOT_FOUND', 404);
        }

        $perPage = max(1, min((int) ($request->query('per_page', 10)), 30));
        $paginated = PropertyReview::query()
            ->where('property_id', $property->id)
            ->where('status', ReviewStatus::Published->value)
            ->with([
                'roomType:id,name',
                'response' => static fn ($rq) => $rq->where('status', ReviewResponseStatus::Published->value),
            ])
            ->latest('published_at')
            ->paginate($perPage);

        $items = collect($paginated->items())->map(static fn (PropertyReview $r): array => [
            'id' => $r->id,
            'customer_display_name' => $r->customer_display_name,
            'overall_rating' => (int) $r->overall_rating,
            'cleanliness_rating' => $r->cleanliness_rating !== null ? (int) $r->cleanliness_rating : null,
            'food_quality_rating' => $r->food_quality_rating !== null ? (int) $r->food_quality_rating : null,
            'communication_rating' => $r->communication_rating !== null ? (int) $r->communication_rating : null,
            'value_rating' => $r->value_rating !== null ? (int) $r->value_rating : null,
            'title' => $r->title,
            'content' => $r->content,
            'room_type_name' => $r->roomType?->name,
            'verified_booking' => (bool) $r->verified_booking,
            'published_at' => $r->published_at?->toIso8601String(),
            'owner_reply' => $r->response?->isPublished() ? $r->response->response_text : null,
            'owner_reply_at' => $r->response?->isPublished() ? $r->response->published_at?->toIso8601String() : null,
        ])->all();

        return $this->success(
            $items,
            'Property reviews retrieved successfully.',
            200,
            [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ]
        );
    }

    /**
     * @return list<string>
     */
    private function parseCsvOrArray(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $list = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), $list), static fn (string $v): bool => $v !== ''));
    }
}
