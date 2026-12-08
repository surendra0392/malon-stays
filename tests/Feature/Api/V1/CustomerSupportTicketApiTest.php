<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class CustomerSupportTicketApiTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    public function test_customer_can_create_view_reply_to_and_close_a_helpdesk_ticket(): void
    {
        $customer = $this->createCustomerUser();
        $token = $customer->createToken('mobile_helpdesk')->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->withHeaders($headers)
            ->getJson('/api/v1/customer/support-tickets')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(0, 'data.tickets')
            ->assertJsonCount(8, 'data.categories')
            ->assertJsonFragment(['value' => 'kyc_verification_appeal']);

        $created = $this->withHeaders($headers)
            ->postJson('/api/v1/customer/support-tickets', [
                'subject' => 'Need help updating my account details',
                'category' => 'account_security',
                'priority' => 'standard',
                'message' => 'Please help me understand how to update the phone number on my account.',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'open');

        $reference = $created->json('data.ticket_reference');
        $this->assertIsString($reference);

        $this->withHeaders($headers)
            ->getJson('/api/v1/customer/support-tickets/'.$reference)
            ->assertOk()
            ->assertJsonPath('data.ticket.ticket_reference', $reference)
            ->assertJsonCount(1, 'data.messages');

        $this->withHeaders($headers)
            ->postJson('/api/v1/customer/support-tickets/'.$reference.'/messages', [
                'message' => 'I can provide any additional account details you need.',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);

        $this->withHeaders($headers)
            ->postJson('/api/v1/customer/support-tickets/'.$reference.'/close')
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');
    }

    public function test_customer_cannot_access_another_customers_helpdesk_ticket(): void
    {
        $firstCustomer = $this->createCustomerUser();
        $secondCustomer = $this->createCustomerUser();
        $firstToken = $firstCustomer->createToken('first')->plainTextToken;
        $secondToken = $secondCustomer->createToken('second')->plainTextToken;

        $created = $this->withHeader('Authorization', 'Bearer '.$firstToken)
            ->postJson('/api/v1/customer/support-tickets', [
                'subject' => 'Private customer request',
                'category' => 'general_inquiry',
                'priority' => 'low',
                'message' => 'This request must only be visible to the customer who created it.',
            ]);

        $reference = $created->json('data.ticket_reference');

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$secondToken)
            ->getJson('/api/v1/customer/support-tickets/'.$reference)
            ->assertNotFound();
    }
}
