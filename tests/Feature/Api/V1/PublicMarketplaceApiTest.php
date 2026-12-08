<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Enums\ContentStatus;
use App\Enums\OwnerStatus;
use App\Models\ContentFaq;
use App\Models\ContentPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class PublicMarketplaceApiTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    public function test_public_config_endpoint_returns_stay_timing_and_gateway_settings(): void
    {
        $response = $this->getJson('/api/v1/public/config');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.currency.code', 'INR')
            ->assertJsonPath('data.stay_timing_policy.check_in_time', '09:00:00')
            ->assertJsonPath('data.stay_timing_policy.check_out_time', '08:00:00')
            ->assertJsonPath('data.payment_gateways.primary', 'cashfree')
            ->assertJsonPath('data.contact.phone', '')
            ->assertJsonPath('data.contact.whatsapp', '')
            ->assertJsonPath('data.social.instagram.username', 'malonstays')
            ->assertJsonPath('data.social.facebook.username', 'malonstays');
    }

    public function test_public_contact_endpoint_validates_and_returns_inquiry_receipt(): void
    {
        $payload = [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'mobile' => '+91 9876543210',
            'subject' => 'booking',
            'message' => 'I would like to inquire about monthly PG availability.',
        ];

        $response = $this->postJson('/api/v1/public/contact', $payload);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.subject', 'booking')
            ->assertJsonPath('data.subject_label', 'Stay / Booking Assistance')
            ->assertJsonPath('data.channels.whatsapp_desk', '');

        $invalidResponse = $this->postJson('/api/v1/public/contact', [
            'name' => '',
            'email' => 'invalid-email',
            'mobile' => '123',
            'subject' => 'unsupported-topic',
            'message' => '',
        ]);

        $invalidResponse->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'email', 'mobile', 'subject', 'message']);
    }

    public function test_public_cities_endpoint_returns_active_cities(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);

        $response = $this->getJson('/api/v1/public/cities');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'name',
                        'slug',
                    ],
                ],
            ]);
    }

    public function test_public_properties_endpoint_returns_bookable_properties_with_meals(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner, foodProvided: true);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);

        $response = $this->getJson('/api/v1/public/properties');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'name',
                        'slug',
                        'food_provided',
                        'food_inclusions' => [
                            'provided',
                            'breakfast',
                            'lunch',
                            'dinner',
                        ],
                        'starting_price_monthly_paise',
                    ],
                ],
            ]);
    }

    public function test_mobile_filters_require_one_eligible_room_type_and_an_active_host(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $expensive = $this->createBookableRoomType($property, name: 'Women', monthlyRate: 800000, gender: 'female_only');
        $cheap = $this->createBookableRoomType($property, name: 'Men', monthlyRate: 400000, gender: 'male_only');
        $this->createActiveRoom($property, $expensive, number: '01');
        $this->createActiveRoom($property, $cheap, number: '02');

        $this->getJson('/api/v1/public/properties?gender=female&max_price=500000')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/public/properties?gender=female&max_price=800000')
            ->assertOk()->assertJsonPath('data.0.starting_price_monthly_paise', 800000);

        $owner->forceFill(['status' => OwnerStatus::Suspended])->save();
        $this->getJson('/api/v1/public/properties')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/public/properties/'.$property->slug)->assertNotFound();
    }

    public function test_public_property_detail_endpoint_returns_full_stay_details_and_room_types(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner, foodProvided: true);
        $roomType = $this->createBookableRoomType($property, name: 'Deluxe Private');
        $this->createActiveRoom($property, $roomType);

        $response = $this->getJson('/api/v1/public/properties/'.$property->slug);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', $property->name)
            ->assertJsonPath('data.check_in_time', '09:00:00')
            ->assertJsonPath('data.check_out_time', '08:00:00')
            ->assertJsonPath('data.food_provided', true)
            ->assertJsonPath('data.room_types.0.name', 'Deluxe Private');
    }

    public function test_public_property_resources_do_not_fabricate_ratings_images_or_meal_inclusions(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner, foodProvided: false);
        $property->forceFill([
            'food_provided' => false,
            'breakfast_included' => false,
            'lunch_included' => false,
            'dinner_included' => false,
        ])->save();
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);

        $this->getJson('/api/v1/public/properties')
            ->assertOk()
            ->assertJsonPath('data.0.rating_average', 0)
            ->assertJsonPath('data.0.reviews_count', 0)
            ->assertJsonPath('data.0.cover_image_url', null)
            ->assertJsonPath('data.0.included_meals_label', null);

        $this->getJson('/api/v1/public/properties/'.$property->slug)
            ->assertOk()
            ->assertJsonPath('data.rating_average', 0)
            ->assertJsonPath('data.reviews_count', 0)
            ->assertJsonPath('data.cover_image_url', null)
            ->assertJsonPath('data.included_meals_label', null);
    }

    public function test_public_content_endpoints_return_cms_data(): void
    {
        // 1. CMS Page
        ContentPage::query()->create([
            'title' => 'About MalonStays',
            'internal_name' => 'About Us',
            'slug' => 'about-us',
            'summary' => 'MalonStays is the food-inclusive accommodation marketplace.',
            'status' => ContentStatus::Published,
            'published_at' => now(),
        ]);

        $pageRes = $this->getJson('/api/v1/public/pages/about-us');
        $pageRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.title', 'About MalonStays');

        // 2. FAQs
        ContentFaq::query()->create([
            'question' => 'What are the check-in and checkout timings?',
            'answer' => 'Check-in is at 09:00 AM and checkout is at 08:00 AM.',
            'category' => 'Policies',
            'is_published' => true,
            'display_order' => 1,
        ]);

        $faqRes = $this->getJson('/api/v1/public/faqs');
        $faqRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'question',
                        'answer',
                    ],
                ],
            ]);
    }

    public function test_public_reverse_geocode_endpoint_resolves_location(): void
    {
        $response = $this->getJson('/api/v1/public/geocode/reverse?lat=17.4474&lng=78.3762');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'display',
                    'city',
                    'city_slug',
                    'lat',
                    'lng',
                ],
            ]);
    }
}
