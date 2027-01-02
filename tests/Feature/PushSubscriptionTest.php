<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PushSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_register_and_remove_own_push_subscription(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $payload = [
            'endpoint' => 'https://push.example.test/subscription/1',
            'keys' => ['p256dh' => str_repeat('a', 64), 'auth' => str_repeat('b', 24)],
        ];

        $this->actingAs($concierge)
            ->postJson(route('push.subscriptions.store'), $payload)
            ->assertCreated();

        $subscription = PushSubscription::query()->firstOrFail();
        $this->assertSame($concierge->id, $subscription->user_id);
        $this->assertSame(hash('sha256', $payload['endpoint']), $subscription->endpoint_hash);
        $this->assertArrayNotHasKey('auth_token', $subscription->toArray());

        $this->actingAs($concierge)
            ->deleteJson(route('push.subscriptions.destroy'), ['endpoint' => $payload['endpoint']])
            ->assertNoContent();
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_customer_cannot_register_push_subscription(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);

        $this->actingAs($customer)
            ->postJson(route('push.subscriptions.store'), [
                'endpoint' => 'https://push.example.test/subscription/1',
                'keys' => ['p256dh' => str_repeat('a', 64), 'auth' => str_repeat('b', 24)],
            ])
            ->assertForbidden();
    }

    public function test_staff_cannot_claim_another_users_endpoint(): void
    {
        $first = User::factory()->create(['role' => 'concierge']);
        $second = User::factory()->create(['role' => 'concierge']);
        $payload = [
            'endpoint' => 'https://push.example.test/subscription/shared',
            'keys' => ['p256dh' => str_repeat('a', 64), 'auth' => str_repeat('b', 24)],
        ];

        $this->actingAs($first)->postJson(route('push.subscriptions.store'), $payload)->assertCreated();
        $this->actingAs($second)->postJson(route('push.subscriptions.store'), $payload)->assertConflict();

        $this->assertDatabaseHas('push_subscriptions', [
            'user_id' => $first->id,
            'endpoint_hash' => hash('sha256', $payload['endpoint']),
        ]);
        $this->assertDatabaseCount('push_subscriptions', 1);
    }

    public function test_another_staff_member_cannot_delete_subscription(): void
    {
        $owner = User::factory()->create(['role' => 'concierge']);
        $other = User::factory()->create(['role' => 'concierge']);
        $endpoint = 'https://push.example.test/subscription/private';
        PushSubscription::query()->create([
            'user_id' => $owner->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'public_key' => str_repeat('a', 64),
            'auth_token' => str_repeat('b', 24),
        ]);

        $this->actingAs($other)
            ->deleteJson(route('push.subscriptions.destroy'), ['endpoint' => $endpoint])
            ->assertNoContent();

        $this->assertDatabaseCount('push_subscriptions', 1);
    }

    public function test_public_vapid_key_requires_configuration(): void
    {
        config(['services.web_push.public_key' => 'configured-public-key']);
        $staff = User::factory()->create(['role' => 'concierge']);

        $this->actingAs($staff)
            ->getJson(route('push.public-key'))
            ->assertOk()
            ->assertJson(['public_key' => 'configured-public-key']);
    }
}
