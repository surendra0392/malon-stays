<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Actions\Admin\Properties\ApprovePropertyApplication;
use App\Enums\AmenityApplicabilityScope;
use App\Enums\AmenityAvailability;
use App\Enums\AmenityVerificationStatus;
use App\Enums\PropertyMediaCategory;
use App\Enums\PropertyMediaModerationStatus;
use App\Enums\PropertyMediaPublicationStatus;
use App\Enums\PropertyOperationalStatus;
use App\Enums\PropertyRoomTypeMode;
use App\Enums\PropertyVerificationStatus;
use App\Models\Admin;
use App\Models\Amenity;
use App\Models\AmenityCategory;
use App\Models\City;
use App\Models\CustomerWishlist;
use App\Models\PlatformSetting;
use App\Models\Property;
use App\Models\PropertyCategory;
use App\Models\PropertyMedia;
use App\Models\PropertyRoomTypeAmenity;
use App\Models\PropertyVerificationApplication;
use App\Models\User;
use App\Services\PropertyMediaProcessor;
use App\Services\PropertySearchCustomerData;
use App\Services\PropertySearchService;
use App\Services\PropertyVerificationChecklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class PublicDiscoveryVerificationTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    public function test_public_property_detail_api_redacts_internal_contact_and_reference_fields_while_owner_api_preserves_them(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner, foodProvided: true);
        $property->forceFill([
            'contact_person_name' => 'Secret Manager',
            'contact_phone' => '+919876543210',
            'contact_email' => 'secret@example.test',
            'address_line_2' => 'Floor 4, Wing B',
        ])->save();

        $publicResponse = $this->getJson("/api/v1/public/properties/{$property->slug}");

        $publicResponse->assertOk()
            ->assertJsonMissingPath('data.property_reference')
            ->assertJsonMissingPath('data.contact_person_name')
            ->assertJsonMissingPath('data.contact_phone')
            ->assertJsonMissingPath('data.contact_email')
            ->assertJsonMissingPath('data.address_line_2');

        $token = $owner->createToken('partner_tab')->plainTextToken;

        $ownerResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/owner/properties/{$property->id}");

        $ownerResponse->assertOk()
            ->assertJsonPath('data.property_reference', $property->property_reference)
            ->assertJsonPath('data.contact_person_name', 'Secret Manager')
            ->assertJsonPath('data.contact_phone', '+919876543210')
            ->assertJsonPath('data.contact_email', 'secret@example.test')
            ->assertJsonPath('data.address_line_2', 'Floor 4, Wing B');
    }

    public function test_search_inertia_shared_props_do_not_expose_server_google_maps_api_key(): void
    {
        config(['services.google.maps_api_key' => 'AIzaSyFakeServerSecretKey123']);

        $this->get(route('public.search'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('googleMapsApiKey')
            );
    }

    public function test_reverse_geocode_decrypts_platform_setting_key_and_does_not_cache_unavailable_failures(): void
    {
        config(['services.google.maps_api_key' => '']);
        PlatformSetting::set(
            'integrations.google_maps_api_key',
            'test-decrypted-google-key',
            group: 'integrations',
            isSecret: true,
        );
        Cache::forget('geocode:reverse:v2:10.0000:75.0000');

        Http::fake([
            'maps.googleapis.com/*' => Http::sequence()
                ->push(['status' => 'ZERO_RESULTS', 'results' => []], 200)
                ->push([
                    'status' => 'OK',
                    'results' => [[
                        'formatted_address' => 'Madhapur, Hyderabad, Telangana',
                        'address_components' => [
                            ['long_name' => 'Madhapur', 'types' => ['sublocality_level_1']],
                            ['long_name' => 'Hyderabad', 'types' => ['locality']],
                        ],
                    ]],
                ], 200),
            'nominatim.openstreetmap.org/*' => Http::response([], 500),
            'api.bigdatacloud.net/*' => Http::response([], 500),
        ]);

        // Coordinate far (> 80km) from launch cities -> returns unavailable, must NOT cache unavailable result
        $first = $this->getJson('/api/v1/public/geocode/reverse?lat=10.0000&lng=75.0000');
        $first->assertOk()->assertJsonPath('data.location_available', false);
        $this->assertNull(Cache::get('geocode:reverse:v2:10.0000:75.0000'));

        // Retry same coordinates -> hits Google again using decrypted setting and caches success
        $second = $this->getJson('/api/v1/public/geocode/reverse?lat=10.0000&lng=75.0000');
        $second->assertOk()
            ->assertJsonPath('data.location_available', true)
            ->assertJsonPath('data.city_slug', 'hyderabad');

        Http::assertSent(fn ($req) => str_contains($req->url(), 'key=test-decrypted-google-key'));
    }

    public function test_wishlists_reject_unapproved_properties_and_exclude_them_from_listing(): void
    {
        $user = User::factory()->create();
        $owner = $this->createActiveOwner();
        $bookable = $this->createBookableProperty($owner, foodProvided: true);
        $draft = Property::factory()->create([
            'owner_id' => $owner->id,
            'city_id' => $bookable->city_id,
            'property_category_id' => $bookable->property_category_id,
            'status' => PropertyOperationalStatus::Draft,
            'is_verified' => false,
            'booking_eligible' => false,
        ]);

        $this->actingAs($user)
            ->postJson(route('customer.wishlist.toggle', $draft))
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/v1/customer/wishlist/{$draft->id}/toggle")
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // Even if a legacy wishlist row exists for a suspended/draft property, index excludes it
        CustomerWishlist::query()->create(['user_id' => $user->id, 'property_id' => $draft->id]);
        CustomerWishlist::query()->create(['user_id' => $user->id, 'property_id' => $bookable->id]);

        $apiIndex = $this->getJson('/api/v1/customer/wishlist');
        $apiIndex->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($bookable->id, $apiIndex->json('data.0.id'));

        $webIndex = $this->actingAs($user)->get(route('customer.wishlist.index'));
        $webIndex->assertOk()->assertInertia(fn (Assert $page) => $page->has('properties.data', 1));
    }

    public function test_city_landing_page_does_not_fabricate_synthetic_daily_rates(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner, foodProvided: true);
        $roomType = $this->createBookableRoomType(
            $property,
            dailyRate: 0,
            weeklyRate: 0,
            monthlyRate: 900000,
        );
        $roomType->forceFill([
            'daily_rate_minor' => null,
            'weekly_rate_minor' => null,
            'monthly_rate_minor' => 900000,
        ])->save();
        $this->createActiveRoom($property, $roomType);
        $city = City::query()->findOrFail($property->city_id);

        $response = $this->get(route('public.cities.show', $city->slug));

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('public/cities/show')
                ->where('properties.0.daily_price_paise', null)
                ->where('properties.0.weekly_price_paise', null)
                ->where('properties.0.monthly_price_paise', 900000)
                ->where('properties.0.starting_price_paise', 900000)
            );
    }

    public function test_public_properties_api_matches_private_single_rooms_room_amenities_and_escapes_wildcards(): void
    {
        $owner = $this->createActiveOwner();
        $privateProp = $this->createBookableProperty($owner, foodProvided: true);
        $privateRt = $this->createBookableRoomType($privateProp, name: 'Single Private', mode: PropertyRoomTypeMode::Private, maxGuests: 1);
        $privateRt->forceFill(['sharing_capacity' => null])->save();
        $this->createActiveRoom($privateProp, $privateRt);

        $otherProp = $this->createBookableProperty($owner, foodProvided: true);
        $otherProp->forceFill(['locality' => 'Banjarahills', 'name' => 'Alpha Residence'])->save();
        $otherRt = $this->createBookableRoomType($otherProp, name: 'Triple Share', mode: PropertyRoomTypeMode::Shared, maxGuests: 3);
        $otherRt->forceFill(['sharing_capacity' => 3])->save();
        $this->createActiveRoom($otherProp, $otherRt);

        $amenityCategory = AmenityCategory::query()->firstOrCreate(
            ['slug' => 'room-comfort'],
            ['name' => 'Room Comfort', 'code' => 'ROOM_COMFORT', 'is_active' => true, 'display_order' => 1],
        );
        $studyDesk = Amenity::query()->firstOrCreate(
            ['slug' => 'study-desk'],
            [
                'amenity_category_id' => $amenityCategory->id,
                'name' => 'Study Desk',
                'code' => 'STUDY_DESK',
                'applicability_scope' => AmenityApplicabilityScope::RoomType->value,
                'is_active' => true,
                'is_customer_visible' => true,
                'requires_review' => false,
                'display_order' => 1,
            ],
        );

        PropertyRoomTypeAmenity::query()->forceCreate([
            'property_id' => $privateProp->id,
            'property_room_type_id' => $privateRt->id,
            'amenity_id' => $studyDesk->id,
            'assignment_group_id' => (string) Str::ulid(),
            'assignment_reference' => 'TRA-'.Str::upper(Str::random(8)),
            'revision_number' => 1,
            'is_current' => true,
            'availability' => AmenityAvailability::Included->value,
            'is_customer_visible' => true,
            'status' => AmenityVerificationStatus::Approved->value,
            'approved_at' => now(),
        ]);

        // sharing_capacity=1 must find private rooms + room-type amenity filter must match Study Desk
        $res = $this->getJson('/api/v1/public/properties?sharing_capacity=1&amenities='.$studyDesk->id.'&guests=999');
        $res->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($privateProp->id, $res->json('data.0.id'));

        // LIKE wildcard '%' must be escaped and return 0 matches instead of matching every property
        $wildcardRes = $this->getJson('/api/v1/public/properties?locality=%');
        $wildcardRes->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_cover_photo_always_sorts_first_regardless_of_sort_order(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner, foodProvided: true);

        $rt = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $rt);
        $appId = $property->activeVerificationApplication?->id ?? $property->latestVerificationApplication?->id;
        $property->forceFill(['latest_approved_application_id' => $appId])->save();

        PropertyMedia::query()->forceCreate([
            'property_id' => $property->id,
            'property_room_type_id' => null,
            'property_room_id' => null,
            'property_verification_application_id' => $appId,
            'media_type' => PropertyMediaCategory::Exterior->value,
            'storage_path' => 'private/non-cover.jpg',
            'optimized_private_path' => 'private/non-cover-opt.webp',
            'thumbnail_path' => 'private/non-cover-thumb.webp',
            'public_optimized_path' => 'properties/non-cover-opt.webp',
            'public_thumbnail_path' => 'properties/non-cover-thumb.webp',
            'original_filename' => 'non-cover.jpg',
            'alt_text' => 'Non cover photo',
            'mime_type' => 'image/jpeg',
            'file_size' => 1024,
            'width' => 1200,
            'height' => 800,
            'moderation_status' => PropertyMediaModerationStatus::Approved->value,
            'publication_status' => PropertyMediaPublicationStatus::Published->value,
            'is_archived' => false,
            'is_cover' => false,
            'sort_order' => 0,
        ]);

        PropertyMedia::query()->forceCreate([
            'property_id' => $property->id,
            'property_room_type_id' => null,
            'property_room_id' => null,
            'property_verification_application_id' => $appId,
            'media_type' => PropertyMediaCategory::Exterior->value,
            'storage_path' => 'private/cover.jpg',
            'optimized_private_path' => 'private/cover-opt.webp',
            'thumbnail_path' => 'private/cover-thumb.webp',
            'public_optimized_path' => 'properties/cover-opt.webp',
            'public_thumbnail_path' => 'properties/cover-thumb.webp',
            'original_filename' => 'cover.jpg',
            'alt_text' => 'Cover photo',
            'mime_type' => 'image/jpeg',
            'file_size' => 1024,
            'width' => 1200,
            'height' => 800,
            'moderation_status' => PropertyMediaModerationStatus::Approved->value,
            'publication_status' => PropertyMediaPublicationStatus::Published->value,
            'is_archived' => false,
            'is_cover' => true,
            'sort_order' => 5,
        ]);

        $property->load('media');

        $searchImages = app(PropertySearchCustomerData::class)->approvedPropertyImages($property);
        $this->assertTrue($searchImages[0]['is_cover']);

        $this->get(route('public.properties.show', $property->slug))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('property.gallery.0.is_cover', true)
            );
    }

    public function test_search_service_ignores_draft_properties_when_resolving_locality_reference_coordinates(): void
    {
        $owner = $this->createActiveOwner();
        $city = City::query()->firstOrCreate(
            ['slug' => 'hyderabad'],
            ['name' => 'Hyderabad', 'state' => 'Telangana', 'state_code' => 'TG', 'country_code' => 'IN', 'is_active' => true, 'sort_order' => 1],
        );
        $category = PropertyCategory::query()->firstOrCreate(
            ['slug' => PropertyCategory::SLUG_HOSTELS_PG],
            ['name' => 'Hostels/PG', 'code' => 'hostel_pg', 'is_active' => true, 'sort_order' => 1],
        );

        Property::factory()->create([
            'owner_id' => $owner->id,
            'city_id' => $city->id,
            'property_category_id' => $category->id,
            'locality' => 'SecretDraftVillage',
            'latitude' => 17.5123456,
            'longitude' => 78.3123456,
            'status' => PropertyOperationalStatus::Draft,
            'is_verified' => false,
            'booking_eligible' => false,
        ]);

        $coords = app(PropertySearchService::class)->resolveReferenceCoordinates([
            'city' => $city->id,
            'locality' => 'SecretDraftVillage',
        ]);

        $this->assertSame('city_center', $coords['source']);
    }

    public function test_approve_property_application_clears_coordinates_when_proposed_values_are_null(): void
    {
        $admin = Admin::factory()->create();
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner, foodProvided: true);
        $property->forceFill([
            'latitude' => 17.4485000,
            'longitude' => 78.3741000,
        ])->save();

        $app = new PropertyVerificationApplication;
        $app->forceFill([
            'property_id' => $property->id,
            'application_number' => 'APP-'.random_int(100000, 999999),
            'active_property_id' => null,
            'status' => PropertyVerificationStatus::UnderReview,
            'is_amendment' => true,
            'proposed_property_data' => [
                'name' => $property->name,
                'latitude' => null,
                'longitude' => null,
            ],
        ])->save();

        $checklistMock = $this->createMock(PropertyVerificationChecklist::class);
        $checklistMock->method('evaluate')->willReturn(['ready_for_admin_approval' => true]);

        $action = new ApprovePropertyApplication(
            $checklistMock,
            app(PropertyMediaProcessor::class),
        );

        $action->execute($admin, $app);

        $property->refresh();
        $this->assertNull($property->latitude);
        $this->assertNull($property->longitude);
    }
}
