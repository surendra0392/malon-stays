<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\Property;
use App\Models\PropertyAmenity;
use App\Models\PropertyMedia;
use App\Models\PropertyReview;
use App\Services\StayTimingPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Property
 */
class PropertyDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $meals = [];
        if ($this->breakfast_included) {
            $meals[] = 'Breakfast';
        }
        if ($this->lunch_included) {
            $meals[] = 'Lunch';
        }
        if ($this->dinner_included) {
            $meals[] = 'Dinner';
        }

        $activeRoomTypes = $this->relationLoaded('roomTypes')
            ? $this->roomTypes->where('is_active', true)->values()
            : collect();

        $minMonthlyPrice = $activeRoomTypes->where('monthly_rate_minor', '>', 0)->min('monthly_rate_minor');
        $minDailyPrice = $activeRoomTypes->where('daily_rate_minor', '>', 0)->min('daily_rate_minor');
        $minWeeklyPrice = $activeRoomTypes->where('weekly_rate_minor', '>', 0)->min('weekly_rate_minor');
        $coverImage = $this->coverImageUrl();

        $gallery = [];
        if ($this->relationLoaded('media')) {
            $gallery = $this->media
                ->filter(fn (PropertyMedia $m): bool => $m->isPubliclyPublished())
                ->map(fn (PropertyMedia $m): array => [
                    'id' => $m->id,
                    'url' => $m->publicOptimizedUrl(),
                    'caption' => $m->alt_text,
                    'is_primary' => $m->is_cover,
                ])->values()->all();
        }
        if (empty($gallery) && $coverImage) {
            $gallery[] = ['id' => 1, 'url' => $coverImage, 'caption' => $this->name, 'is_primary' => true];
        }

        $amenities = [];
        if ($this->relationLoaded('currentAmenityAssignments')) {
            $amenities = $this->currentAmenityAssignments
                ->filter(fn (PropertyAmenity $a): bool => $a->isApprovedCurrent()
                    && $a->is_customer_visible
                    && $a->availability->isCustomerPresentable()
                    && $a->amenity !== null
                    && $a->amenity->is_active
                    && $a->amenity->is_customer_visible)
                ->map(fn (PropertyAmenity $a): array => [
                    'id' => $a->amenity?->id,
                    'name' => $a->amenity?->name,
                    'code' => $a->amenity?->code,
                    'category' => $a->amenity?->category?->name,
                    'icon_key' => $a->amenity?->icon_key,
                ])
                ->filter(fn (array $item): bool => ! empty($item['name']))
                ->values()
                ->all();
        }

        $reviews = [];
        if ($this->relationLoaded('reviews')) {
            $reviews = $this->reviews
                ->map(fn (PropertyReview $r): array => [
                    'id' => $r->id,
                    'customer_display_name' => $r->customer_display_name,
                    'overall_rating' => (int) $r->overall_rating,
                    'cleanliness_rating' => $r->cleanliness_rating !== null ? (int) $r->cleanliness_rating : null,
                    'food_quality_rating' => $r->food_quality_rating !== null ? (int) $r->food_quality_rating : null,
                    'communication_rating' => $r->communication_rating !== null ? (int) $r->communication_rating : null,
                    'value_rating' => $r->value_rating !== null ? (int) $r->value_rating : null,
                    'title' => $r->title,
                    'content' => $r->content,
                    'verified_booking' => (bool) $r->verified_booking,
                    'published_at' => $r->published_at?->toIso8601String(),
                    'owner_reply' => ($r->relationLoaded('response') && $r->response?->isPublished())
                        ? $r->response->response_text
                        : null,
                    'owner_reply_at' => ($r->relationLoaded('response') && $r->response?->isPublished())
                        ? $r->response->published_at?->toIso8601String()
                        : null,
                ])->values()->all();
        }

        $timingPolicy = app(StayTimingPolicy::class)->timingSummary();
        $coords = $this->resolvedCoordinates();
        $lat = $coords['latitude'] ?? null;
        $lng = $coords['longitude'] ?? null;

        $operationalStatus = $this->status->value;
        $operationalStatusLabel = $this->status->label();

        $activeApp = $this->relationLoaded('activeVerificationApplication')
            ? $this->activeVerificationApplication
            : null;
        $verificationStatus = $activeApp !== null
            ? $activeApp->status->value
            : ($this->is_verified ? 'approved' : 'draft');
        $verificationStatusLabel = $activeApp !== null
            ? $activeApp->status->label()
            : ($this->is_verified ? 'Verified' : 'Draft');

        $isOwnerRoute = $request->routeIs('api.v1.owner.*');

        return [
            'id' => $this->id,
            'property_reference' => $this->when($isOwnerRoute, $this->property_reference),
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'status' => $operationalStatus,
            'status_label' => $operationalStatusLabel,
            'verification_status' => $verificationStatus,
            'verification_status_label' => $verificationStatusLabel,
            'contact_person_name' => $this->when($isOwnerRoute, $this->contact_person_name),
            'contact_phone' => $this->when($isOwnerRoute, $this->contact_phone),
            'contact_email' => $this->when($isOwnerRoute, $this->contact_email),
            'address_line_1' => $this->address_line_1,
            'address_line_2' => $this->when($isOwnerRoute, $this->address_line_2),
            'category' => $this->category ? [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'slug' => $this->category->slug,
                'code' => $this->category->code,
                'icon' => $this->category->accommodationCategory()?->iconName() ?? 'Building2',
            ] : null,
            'city' => $this->city ? [
                'id' => $this->city->id,
                'name' => $this->city->name,
                'slug' => $this->city->slug,
            ] : null,
            'locality' => $this->locality ?: $this->city?->name,
            'address_line' => $this->address_line_1,
            'landmark' => $this->landmark,
            'pincode' => $this->postal_code,
            'latitude' => $lat,
            'longitude' => $lng,
            'has_coordinates' => $coords !== null,
            'location_precision' => $coords !== null ? 'exact' : 'area_only',
            'google_maps_url' => $coords !== null ? "https://www.google.com/maps/search/?api=1&query={$lat},{$lng}" : null,
            'gender_eligibility' => $this->relationLoaded('roomTypes') ? $this->gender_eligibility : 'All Genders',
            'starting_price_daily_paise' => $minDailyPrice !== null ? (int) $minDailyPrice : null,
            'starting_price_weekly_paise' => $minWeeklyPrice !== null ? (int) $minWeeklyPrice : null,
            'starting_price_monthly_paise' => $minMonthlyPrice !== null ? (int) $minMonthlyPrice : null,
            'rating_average' => (float) ($this->ratingSummary->average_rating ?? 0),
            'reviews_count' => (int) ($this->ratingSummary->published_review_count ?? 0),
            'cover_image_url' => $coverImage,
            'gallery' => $gallery,
            'food_provided' => (bool) $this->food_provided,
            'breakfast_included' => (bool) $this->breakfast_included,
            'lunch_included' => (bool) $this->lunch_included,
            'dinner_included' => (bool) $this->dinner_included,
            'food_inclusions' => [
                'provided' => (bool) $this->food_provided,
                'breakfast' => (bool) $this->breakfast_included,
                'lunch' => (bool) $this->lunch_included,
                'dinner' => (bool) $this->dinner_included,
            ],
            'included_meals' => $meals,
            'included_meals_label' => ! empty($meals) ? implode(' • ', $meals) : null,
            'amenities' => $amenities,
            'room_types' => RoomTypeResource::collection($activeRoomTypes),
            'reviews' => $reviews,
            'check_in_time' => strlen((string) ($timingPolicy['standard_check_in_time'] ?? '')) === 5
                ? $timingPolicy['standard_check_in_time'].':00'
                : '09:00:00',
            'check_out_time' => strlen((string) ($timingPolicy['standard_check_out_time'] ?? '')) === 5
                ? $timingPolicy['standard_check_out_time'].':00'
                : '08:00:00',
            'timing' => $timingPolicy,
            'is_verified' => (bool) $this->is_verified,
            'booking_eligible' => (bool) $this->booking_eligible,
        ];
    }
}
