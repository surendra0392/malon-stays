<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\Owner;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\NotificationActionUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class InAppNotificationTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);
    }

    /**
     * @return array<string, string>
     */
    private function validReservationVars(string $code, string $customerName = 'Customer'): array
    {
        return [
            'customer_name' => $customerName,
            'booking_reference' => $code,
            'property_name' => 'Green Valley Homestay',
            'room_type' => 'Deluxe Room',
            'check_in_date' => '20 Nov 2026',
            'checkout_date' => '22 Nov 2026',
            'amount' => '₹3,200.00',
            'payment_deadline' => '15:30 IST',
            'action_url' => 'https://malonstays.com/reservations/1',
        ];
    }

    public function test_in_app_notification_stored_in_database_and_marked_delivered(): void
    {
        $customer = $this->createCustomer();
        $dispatcher = app(NotificationDispatcher::class);

        $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: $this->validReservationVars('TIJ-APP-1', $customer->name),
            idempotencyKey: 'in_app_test_1'
        );

        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->getKey(),
        ]);

        $this->assertDatabaseHas('notification_deliveries', [
            'channel' => 'in_app',
            'status' => 'delivered',
            'provider' => 'database',
        ]);
    }

    public function test_customer_can_retrieve_unread_count(): void
    {
        $customer = $this->createCustomer();
        $dispatcher = app(NotificationDispatcher::class);

        $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: $this->validReservationVars('TIJ-CNT-1', $customer->name),
            idempotencyKey: 'cnt_1'
        );
        $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: $this->validReservationVars('TIJ-CNT-2', $customer->name),
            idempotencyKey: 'cnt_2'
        );

        $response = $this->actingAs($customer, 'web')
            ->getJson('/notifications/unread-count');

        $response->assertOk()
            ->assertJson(['unread_count' => 2]);
    }

    public function test_customer_can_mark_single_notification_as_read(): void
    {
        $customer = $this->createCustomer();
        $dispatcher = app(NotificationDispatcher::class);

        $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: $this->validReservationVars('TIJ-RD-1', $customer->name),
            idempotencyKey: 'rd_1'
        );

        $notification = DB::table('notifications')->where('notifiable_id', $customer->id)->first();
        $this->assertNotNull($notification);
        $this->assertNull($notification->read_at);

        $this->actingAs($customer, 'web')
            ->postJson("/notifications/{$notification->id}/read")
            ->assertOk();

        $updated = DB::table('notifications')->where('id', $notification->id)->first();
        $this->assertNotNull($updated->read_at);
    }

    public function test_customer_can_mark_all_notifications_as_read(): void
    {
        $customer = $this->createCustomer();
        $dispatcher = app(NotificationDispatcher::class);

        $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: $this->validReservationVars('TIJ-ALL-1', $customer->name),
            idempotencyKey: 'all_1'
        );
        $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: $this->validReservationVars('TIJ-ALL-2', $customer->name),
            idempotencyKey: 'all_2'
        );

        $this->actingAs($customer, 'web')
            ->postJson('/notifications/mark-all-read')
            ->assertOk();

        $unreadCount = DB::table('notifications')
            ->where('notifiable_id', $customer->id)
            ->whereNull('read_at')
            ->count();

        $this->assertSame(0, $unreadCount);
    }

    public function test_cross_guard_isolation_owner_cannot_access_customer_notifications(): void
    {
        $customer = $this->createCustomer();
        $partner = $this->createPartner();
        $dispatcher = app(NotificationDispatcher::class);

        $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: $this->validReservationVars('TIJ-ISO-1', $customer->name),
            idempotencyKey: 'iso_1'
        );

        $notification = DB::table('notifications')->where('notifiable_id', $customer->id)->first();

        // Partner attempts to mark customer notification read via owner route
        $this->actingAs($partner, 'owner')
            ->post("/owner/notifications/{$notification->id}/read");

        // Should not mark read because notification belongs to Customer, not Partner
        $updated = DB::table('notifications')->where('id', $notification->id)->first();
        $this->assertNull($updated->read_at);
    }

    public function test_notification_indexes_normalize_internal_action_urls_and_return_updated_unread_counts(): void
    {
        $customer = $this->createCustomer();
        $partner = $this->createPartner();
        $dispatcher = app(NotificationDispatcher::class);

        $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: array_merge($this->validReservationVars('TIJ-ORIG-1', $customer->name), [
                'action_url' => 'http://malon.test/reservations/TIJ-ORIG-1?tab=payment#summary',
            ]),
            idempotencyKey: 'orig_cust_1',
        );
        $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: array_merge($this->validReservationVars('TIJ-ORIG-2', $customer->name), [
                'action_url' => 'https://malonstays.com/reservations/TIJ-ORIG-2',
            ]),
            idempotencyKey: 'orig_cust_2',
        );
        $dispatcher->dispatch(
            eventType: 'partner.reservation_received',
            notifiable: $partner,
            variables: [
                'owner_name' => $partner->name,
                'booking_reference' => 'TIJ-OWN-1',
                'property_name' => 'Green Valley Homestay',
                'check_in_date' => '20 Nov 2026',
                'action_url' => 'http://malon.test/owner/reservations/TIJ-OWN-1',
            ],
            idempotencyKey: 'orig_own_1',
        );

        // Request from http://localhost:8000 must normalize internal APP_URL / legacy origins cleanly
        $this->actingAs($customer, 'web')
            ->get('http://localhost:8000/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('customer/notifications/index')
                ->where('unreadCount', 2)
                ->where('notifications.data.0.data.action_url', fn (?string $url): bool => in_array($url, [
                    '/reservations/TIJ-ORIG-1?tab=payment#summary',
                    '/reservations/TIJ-ORIG-2',
                ], true))
                ->where('notifications.data.1.data.action_url', fn (?string $url): bool => in_array($url, [
                    '/reservations/TIJ-ORIG-1?tab=payment#summary',
                    '/reservations/TIJ-ORIG-2',
                ], true)));

        $firstCustomerNotif = DB::table('notifications')->where('notifiable_id', $customer->id)->first();
        $this->assertNotNull($firstCustomerNotif);

        $this->actingAs($customer, 'web')
            ->from('http://localhost:8000/notifications')
            ->post("http://localhost:8000/notifications/{$firstCustomerNotif->id}/read")
            ->assertRedirect('http://localhost:8000/notifications');

        $this->actingAs($customer, 'web')
            ->get('http://localhost:8000/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('unreadCount', 1));

        $this->actingAs($customer, 'web')
            ->post('http://localhost:8000/notifications/mark-all-read')
            ->assertRedirect();

        $this->actingAs($customer, 'web')
            ->get('http://localhost:8000/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('unreadCount', 0));

        // Partner index normalization & mark-all-read sync
        $this->actingAs($partner, 'owner')
            ->get('http://localhost:8000/owner/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('owner/notifications/index')
                ->where('unreadCount', 1)
                ->where('notifications.data.0.data.action_url', '/owner/reservations/TIJ-OWN-1'));

        $this->assertNull(NotificationActionUrl::normalizeForRequest('javascript:alert(1)', request()));
        $this->assertSame('https://razorpay.com/docs', NotificationActionUrl::normalizeForRequest('https://razorpay.com/docs', request()));
    }
}
