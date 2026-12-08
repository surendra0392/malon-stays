<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\PropertyOperationalStatus;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\ReservationResource;
use App\Models\Owner;
use App\Models\Property;
use App\Models\PropertyRoom;
use App\Models\PropertyRoomType;
use App\Models\Reservation;
use App\Services\Analytics\PartnerAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OwnerDashboardController extends ApiController
{
    public function __construct(
        private readonly PartnerAnalyticsService $analytics,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $validated = $request->validate([
            'range' => ['nullable', 'string', 'in:'.implode(',', PartnerAnalyticsService::SUPPORTED_RANGES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'property_id' => ['nullable'],
        ]);

        $rawPropertyId = $validated['property_id'] ?? null;
        $propertyId = null;
        if ($rawPropertyId !== null && $rawPropertyId !== '' && $rawPropertyId !== 'all') {
            if (! ctype_digit((string) $rawPropertyId) || (int) $rawPropertyId <= 0) {
                throw ValidationException::withMessages([
                    'property_id' => 'Invalid property filter.',
                ]);
            }
            $propertyId = (int) $rawPropertyId;
        }

        $analytics = $this->analytics->buildDashboardAnalytics(
            owner: $owner,
            range: (string) ($validated['range'] ?? 'last_30_days'),
            propertyId: $propertyId,
            customFrom: $validated['from'] ?? null,
            customTo: $validated['to'] ?? null,
        );

        $scopedPropertyIds = $propertyId !== null
            ? [$propertyId]
            : Property::query()->where('owner_id', $owner->id)->pluck('id')->all();

        $totalProperties = Property::query()->where('owner_id', $owner->id)->count();
        $activeProperties = Property::query()
            ->where('owner_id', $owner->id)
            ->where('status', PropertyOperationalStatus::Active)
            ->where('is_verified', true)
            ->count();

        $verifiedProperties = Property::query()
            ->where('owner_id', $owner->id)
            ->where('is_verified', true)
            ->count();
        $roomTypesCount = PropertyRoomType::query()
            ->whereHas('property', static fn ($q) => $q->where('owner_id', $owner->id))
            ->count();
        $roomsCount = PropertyRoom::query()
            ->whereHas('property', static fn ($q) => $q->where('owner_id', $owner->id))
            ->count();

        $recentReservations = Reservation::query()
            ->whereIn('property_id', $scopedPropertyIds)
            ->with(['property.city', 'property.media', 'roomType', 'user.identityVerification', 'allocations.room'])
            ->latest('created_at')
            ->take(5)
            ->get();

        $ops = $analytics['operations'];
        $settlements = $analytics['financial']['settlements'];

        return $this->success([
            'pending_reservations_count' => $ops['fulfillment_review_required'],
            'awaiting_payment_count' => $ops['awaiting_payment'],
            'confirmed_reservations_count' => $ops['confirmed_stays_total'],
            'upcoming_checkins_count' => $ops['upcoming_checkins_7_days'],
            'properties_count' => $activeProperties,
            'monthly_earnings_paise' => $analytics['financial']['monthly_settled_earnings_minor'],
            'partner_profile' => [
                'name' => $owner->name,
                'email' => $owner->email,
                'status' => $owner->status->value,
                'status_label' => $owner->status->label(),
                'is_verified' => $owner->hasVerifiedEmail(),
            ],
            'statistics' => [
                'total_properties' => $totalProperties,
                'active_properties' => $activeProperties,
                'awaiting_payment' => $ops['awaiting_payment'],
                'confirmed_stays' => $ops['confirmed_stays_total'],
                'confirmed_today_bookings' => $ops['confirmed_today_bookings'],
                'scheduled_arrivals_today' => $ops['scheduled_arrivals_today'],
                'upcoming_arrivals_future_7d' => $ops['upcoming_arrivals_future_7d'],
                'upcoming_checkins_7_days' => $ops['upcoming_checkins_7_days'],
                'today_arrivals' => $ops['today_arrivals'],
                'today_departures' => $ops['today_departures'],
                'in_house_guests' => $ops['in_house_guests'],
                'active_reservations' => $ops['active_reservations'],
                'overdue_arrivals' => $ops['overdue_arrivals'],
                'overdue_departures' => $ops['overdue_departures'],
                'no_shows' => $ops['no_shows'],
                'unallocated_rooms' => $ops['unallocated_rooms'],
                'pending_early_check_ins' => $ops['pending_early_check_ins'],
                'pending_relocation_offers' => $ops['pending_relocation_offers'],
                'fulfillment_review_required' => $ops['fulfillment_review_required'],
                'pending_reviews' => $ops['pending_reviews'],
                'open_complaints' => $ops['open_complaints'],
                'pending_commission_agreements' => $ops['pending_commission_agreements'],
                'unsettled_payout_paise' => $settlements['unsettled_total_minor'],
            ],
            'property_summary' => [
                'properties_total' => $totalProperties,
                'verified_properties' => $verifiedProperties,
                'room_types_total' => $roomTypesCount,
                'rooms_total' => $roomsCount,
            ],
            'onboarding' => [
                'email_verified' => $owner->hasVerifiedEmail(),
                'account_status' => $owner->status->value,
                'account_status_label' => $owner->status->label(),
                'can_publish_properties' => $owner->canPublishProperties(),
            ],
            'analytics' => $analytics,
            'recent_reservations' => ReservationResource::collection($recentReservations),
        ]);
    }
}
