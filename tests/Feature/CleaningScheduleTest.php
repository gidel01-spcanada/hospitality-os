<?php

namespace Tests\Feature;

use App\Models\CleaningScheduleShare;
use App\Models\CleaningVisit;
use App\Models\Establishment;
use App\Models\Property;
use App\Models\PushSubscription;
use App\Models\Reservation;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CleaningScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_generates_one_cleaning_visit_per_eligible_departure_without_duplicates(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@afrikappart.test')->firstOrFail();
        $property = Property::query()->firstOrFail();
        $secondProperty = Property::query()->whereKeyNot($property->id)->firstOrFail();
        $eligible = Reservation::query()->create([
            'property_id' => $property->id, 'reservation_ref' => 'CLEAN-GENERATE-1',
            'status' => 'confirmed', 'check_in' => '2034-05-04', 'check_out' => '2034-05-08',
            'adults' => 2, 'currency' => 'XOF', 'email' => 'generate-cleaning@example.com', 'total_amount' => 100,
        ]);
        $secondEligible = Reservation::query()->create([
            'property_id' => $secondProperty->id, 'reservation_ref' => 'CLEAN-GENERATE-2',
            'status' => 'checked_in', 'check_in' => '2034-05-03', 'check_out' => '2034-05-08',
            'adults' => 1, 'currency' => 'XOF', 'email' => 'generate-cleaning-2@example.com', 'total_amount' => 100,
        ]);
        $lastDayEligible = Reservation::query()->create([
            'property_id' => $property->id, 'reservation_ref' => 'CLEAN-GENERATE-LAST-DAY',
            'status' => 'confirmed', 'check_in' => '2034-05-30', 'check_out' => '2034-05-31',
            'adults' => 1, 'currency' => 'XOF', 'email' => 'generate-cleaning-last-day@example.com', 'total_amount' => 100,
        ]);
        Reservation::query()->create([
            'property_id' => $property->id, 'reservation_ref' => 'CLEAN-PENDING-1',
            'status' => 'pending', 'check_in' => '2034-05-05', 'check_out' => '2034-05-09',
            'adults' => 1, 'currency' => 'XOF', 'email' => 'pending-cleaning@example.com', 'total_amount' => 100,
        ]);
        $payload = [
            'mode' => 'month', 'date' => '2034-05-01', 'assignee_name' => 'Équipe A',
            'scheduled_time' => '11:30', 'duration_minutes' => 90, 'instructions' => 'Préparer le linge.',
        ];

        $this->actingAs($admin)->post(route('admin.cleaning.generate'), $payload)
            ->assertRedirect()->assertSessionHas('success', '3 visites créées depuis les départs.');
        $this->assertDatabaseHas('cleaning_visits', [
            'reservation_id' => $eligible->id, 'assignee_name' => 'Équipe A',
            'scheduled_at' => '2034-05-08 11:30:00', 'duration_minutes' => 90,
        ]);
        $this->assertDatabaseHas('cleaning_visits', [
            'reservation_id' => $secondEligible->id, 'assignee_name' => 'Équipe A',
            'scheduled_at' => '2034-05-08 13:00:00', 'duration_minutes' => 90,
        ]);
        $this->assertDatabaseHas('cleaning_visits', [
            'reservation_id' => $lastDayEligible->id, 'assignee_name' => 'Équipe A',
            'scheduled_at' => '2034-05-31 11:30:00', 'duration_minutes' => 90,
        ]);
        $this->assertDatabaseCount('cleaning_visits', 3);

        $this->actingAs($admin)->post(route('admin.cleaning.generate'), $payload)
            ->assertRedirect()->assertSessionHas('success', 'Aucun nouveau départ à planifier.');
        $this->assertDatabaseCount('cleaning_visits', 3);
    }

    public function test_manual_visit_rejects_an_overlapping_assignment(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@afrikappart.test')->firstOrFail();
        $properties = Property::query()->limit(2)->get();
        CleaningVisit::query()->create([
            'property_id' => $properties[0]->id, 'created_by' => $admin->id,
            'assignee_name' => 'Awa Ménage', 'scheduled_at' => '2034-06-10 10:00:00',
            'duration_minutes' => 120, 'status' => 'scheduled',
        ]);

        $this->actingAs($admin)->post(route('admin.cleaning.store'), [
            'property_id' => $properties[1]->id, 'assignee_name' => 'awa ménage',
            'scheduled_at' => '2034-06-10 11:00:00', 'duration_minutes' => 60,
            'status' => 'scheduled',
        ])->assertSessionHasErrors(['scheduled_at']);
        $this->assertDatabaseCount('cleaning_visits', 1);

        $this->actingAs($admin)->post(route('admin.cleaning.store'), [
            'property_id' => $properties[1]->id, 'assignee_name' => 'Awa Ménage',
            'scheduled_at' => '2034-06-10 12:00:00', 'duration_minutes' => 60,
            'status' => 'scheduled',
        ])->assertRedirect();
        $this->assertDatabaseCount('cleaning_visits', 2);
    }

    public function test_admin_manages_and_shares_a_privacy_safe_cleaning_schedule(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@afrikappart.test')->firstOrFail();
        $property = Property::query()->firstOrFail();
        $reservation = Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'CLEAN-PRIVATE-GUEST',
            'status' => 'confirmed',
            'check_in' => '2033-03-01',
            'check_out' => '2033-03-05',
            'adults' => 2,
            'currency' => 'XOF',
            'email' => 'private-guest@example.com',
            'total_amount' => 100000,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.cleaning.store'), [
                'property_id' => $property->id,
                'reservation_id' => $reservation->id,
                'assignee_name' => 'Awa Ménage',
                'scheduled_at' => '2033-03-05 11:00:00',
                'duration_minutes' => 90,
                'status' => 'scheduled',
                'instructions' => 'Changer le linge et vérifier la cuisine.',
                'mode' => 'week',
                'date' => '2033-03-05',
            ])->assertRedirect();

        $visit = CleaningVisit::query()->firstOrFail();
        $this->actingAs($admin)
            ->get(route('admin.cleaning.index', ['mode' => 'month', 'date' => '2033-03-01']))
            ->assertOk()->assertSee('Awa Ménage')->assertSee($property->name);

        $this->actingAs($admin)->get(route('admin.cleaning.edit', $visit))
            ->assertOk()
            ->assertSee('value="' . $reservation->id . '" selected', false);

        $this->actingAs($admin)
            ->put(route('admin.cleaning.update', $visit), [
                'property_id' => $property->id,
                'reservation_id' => $reservation->id,
                'assignee_name' => 'Awa Ménage',
                'scheduled_at' => '2033-03-05 12:00:00',
                'duration_minutes' => 120,
                'status' => 'completed',
                'instructions' => 'Visite terminée.',
            ])->assertRedirect();
        $this->assertDatabaseHas('cleaning_visits', ['id' => $visit->id, 'status' => 'completed', 'duration_minutes' => 120]);

        $this->actingAs($admin)
            ->post(route('admin.cleaning.share'), [
                'mode' => 'month', 'date' => '2033-03-01',
                'expires_in_days' => 7, 'assignee' => 'Awa Ménage',
            ])
            ->assertRedirect()->assertSessionHas('cleaning_share_url');
        $share = CleaningScheduleShare::query()->firstOrFail();
        $this->assertEquals(7, now()->startOfDay()->diffInDays($share->expires_at->startOfDay()));
        $this->assertSame('Awa Ménage', $share->assignee_name);
        auth()->logout();
        $this->get(route('cleaning.public', ['token' => $share->token, 'lang' => 'en']))
            ->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertSee('Cleaning visit schedule');
        $this->get(route('cleaning.public', ['token' => $share->token, 'lang' => 'fr']))
            ->assertOk()
            ->assertSee('<html lang="fr">', false)
            ->assertSee('Planning des visites de ménage');
        $otherAssigneeVisit = CleaningVisit::query()->create([
            'property_id' => $property->id, 'assignee_name' => 'Fatou Ménage',
            'scheduled_at' => '2033-03-06 14:00:00', 'duration_minutes' => 60, 'status' => 'scheduled',
        ]);

        $this->get(route('cleaning.public', $share->token))
            ->assertOk()
            ->assertSee('Awa Ménage')
            ->assertDontSee('Fatou Ménage')
            ->assertSee('Visite terminée.')
            ->assertDontSee('private-guest@example.com')
            ->assertDontSee('CLEAN-PRIVATE-GUEST');
        $visit->update(['status' => 'scheduled']);
        $this->post(route('cleaning.public.status', [$share->token, $visit]), ['status' => 'in_progress'])
            ->assertRedirect(route('cleaning.public', $share->token));
        $visit->refresh();
        $this->assertSame('in_progress', $visit->status);
        $this->assertNotNull($visit->started_at);
        $startedAt = $visit->started_at->format('Y-m-d H:i:s');
        $this->post(route('cleaning.public.status', [$share->token, $visit]), ['status' => 'completed'])
            ->assertRedirect(route('cleaning.public', $share->token));
        $visit->refresh();
        $this->assertSame('completed', $visit->status);
        $this->assertSame($startedAt, $visit->started_at->format('Y-m-d H:i:s'));
        $this->assertNotNull($visit->completed_at);
        $this->post(route('cleaning.public.status', [$share->token, $visit]), ['status' => 'cancelled'])
            ->assertSessionHasErrors(['status']);
        $this->assertSame('completed', $visit->fresh()->status);
        $outsideProperty = Property::query()->whereKeyNot($property->id)->firstOrFail();
        $outsideVisit = CleaningVisit::query()->create([
            'property_id' => $outsideProperty->id, 'assignee_name' => 'Autre équipe',
            'scheduled_at' => '2033-03-06 10:00:00', 'duration_minutes' => 60, 'status' => 'scheduled',
        ]);
        $share->update(['property_ids' => [$property->id]]);
        $this->post(route('cleaning.public.status', [$share->token, $outsideVisit]), ['status' => 'completed'])
            ->assertNotFound();
        $this->assertSame('scheduled', $outsideVisit->fresh()->status);
        $this->post(route('cleaning.public.status', [$share->token, $otherAssigneeVisit]), ['status' => 'completed'])
            ->assertNotFound();
        $this->assertSame('scheduled', $otherAssigneeVisit->fresh()->status);
        $this->get(route('cleaning.public.pdf', $share->token))
            ->assertOk()->assertHeader('content-type', 'application/pdf');

        $share->update(['expires_at' => now()->subMinute()]);
        $this->get(route('cleaning.public', $share->token))->assertNotFound();
        $this->post(route('cleaning.public.status', [$share->token, $visit]), ['status' => 'in_progress'])->assertNotFound();
        $share->update(['expires_at' => now()->addDay()]);

        $this->actingAs($admin)->delete(route('admin.cleaning.shares.revoke', $share))->assertRedirect();
        $this->get(route('cleaning.public', $share->token))->assertNotFound();

        $this->actingAs($admin)->delete(route('admin.cleaning.destroy', $visit))->assertRedirect();
        $this->assertDatabaseMissing('cleaning_visits', ['id' => $visit->id]);
    }

    public function test_host_is_scoped_and_concierge_can_view_and_plan(): void
    {
        $this->seed(DatabaseSeeder::class);
        $property = Property::query()->firstOrFail();
        $tenantId = $property->establishment->tenant_id;
        $otherEstablishment = Establishment::query()->create([
            'tenant_id' => $tenantId, 'name' => 'Autre résidence', 'slug' => 'autre-residence',
            'country_code' => 'BJ', 'currency' => 'XOF',
        ]);
        $otherProperty = Property::query()->create([
            'establishment_id' => $otherEstablishment->id, 'name' => 'Logement caché',
            'slug' => 'logement-cache-menage', 'property_type' => 'apartment', 'status' => 'published',
            'is_published' => true, 'is_active' => true, 'currency' => 'XOF', 'nightly_rate_xof' => 10000,
            'minimum_stay' => 1, 'max_guests' => 2, 'bedrooms' => 1, 'bathrooms' => 1, 'beds' => 1,
        ]);
        $host = User::factory()->create(['tenant_id' => $tenantId, 'role' => 'host', 'is_admin' => false]);
        $host->establishments()->sync([$property->establishment_id]);
        $concierge = User::factory()->create(['tenant_id' => $tenantId, 'role' => 'concierge', 'is_admin' => false]);

        $this->actingAs($host)->get(route('admin.cleaning.index'))
            ->assertOk()->assertSee($property->name)->assertDontSee($otherProperty->name);
        $this->actingAs($host)->post(route('admin.cleaning.store'), $this->visitPayload($otherProperty))->assertForbidden();
        $this->actingAs($host)->post(route('admin.cleaning.generate'), [
            'mode' => 'month', 'date' => '2033-04-01', 'property' => $otherProperty->id,
            'assignee_name' => 'Équipe ménage', 'scheduled_time' => '11:00', 'duration_minutes' => 120,
        ])->assertForbidden();
        $this->actingAs($host)->post(route('admin.cleaning.share'), [
            'mode' => 'month', 'date' => '2033-04-01', 'expires_in_days' => 30, 'assignee' => '',
        ])->assertRedirect();
        $hostShare = CleaningScheduleShare::query()->where('created_by', $host->id)->firstOrFail();
        $expectedPropertyIds = Property::query()->where('establishment_id', $property->establishment_id)->pluck('id')->all();
        $this->assertEqualsCanonicalizing($expectedPropertyIds, $hostShare->property_ids);
        $this->assertNotContains($otherProperty->id, $hostShare->property_ids);

        $this->actingAs($concierge)->get(route('admin.cleaning.index'))->assertOk()->assertSee($otherProperty->name);
        $this->actingAs($concierge)->post(route('admin.cleaning.store'), $this->visitPayload($property))->assertRedirect();

        $customer = User::factory()->create(['tenant_id' => null, 'role' => 'customer', 'is_admin' => false]);
        $this->actingAs($customer)->get(route('admin.cleaning.index'))->assertForbidden();
    }

    public function test_concierge_cleaning_schedule_has_mobile_cards_and_tenant_fallback(): void
    {
        config(['platform.mode' => 'on_premise']);
        $this->seed(DatabaseSeeder::class);
        $property = Property::query()->firstOrFail();
        $concierge = User::factory()->create([
            'tenant_id' => null,
            'role' => 'concierge',
            'is_admin' => false,
        ]);
        CleaningVisit::query()->create([
            'property_id' => $property->id,
            'created_by' => $concierge->id,
            'assignee_name' => 'Équipe mobile',
            'scheduled_at' => now()->addDay()->setTime(10, 0),
            'duration_minutes' => 90,
            'status' => 'scheduled',
        ]);

        $this->actingAs($concierge)
            ->get(route('admin.cleaning.index', ['mode' => 'week', 'date' => now()->toDateString()]))
            ->assertOk()
            ->assertSee('Équipe mobile')
            ->assertSee($property->name)
            ->assertSee('data-label="' . __('messages.cleaning.date_time') . '"', false)
            ->assertSee('data-label="' . __('messages.admin.actions') . '"', false)
            ->assertSee('cleaning-visit-actions', false);
    }

    public function test_concierge_can_schedule_multiple_same_day_cleanings_in_one_route(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $properties = Property::query()->take(3)->get();
        $reservations = $properties->map(fn (Property $property, $index) => Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'QUICK-CLEAN-' . ($index + 1),
            'status' => 'confirmed',
            'check_in' => today()->addDay(),
            'check_out' => today()->addDays(3),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'quick-clean-' . ($index + 1) . '@example.test',
            'total_amount' => 100000,
        ]));

        $this->actingAs($concierge)
            ->post(route('admin.cleaning.quick-schedule'), [
                'reservation_ids' => $reservations->pluck('id')->all(),
                'timing' => 'before_checkin',
                'assignee_name' => 'Équipe route',
                'duration_minutes' => 90,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', __('messages.cleaning.quick_scheduled', ['created' => 3, 'skipped' => 0]));

        $visits = CleaningVisit::query()->where('assignee_name', 'Équipe route')->orderBy('scheduled_at')->get();
        $this->assertCount(3, $visits);
        foreach ($visits->slice(1)->values() as $index => $visit) {
            $this->assertTrue($visit->scheduled_at->gte($visits[$index]->scheduled_at->copy()->addMinutes(90)));
        }

        $this->actingAs($concierge)
            ->post(route('admin.cleaning.quick-schedule'), [
                'reservation_ids' => $reservations->pluck('id')->all(),
                'timing' => 'before_checkin',
                'assignee_name' => 'Équipe route',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', __('messages.cleaning.quick_scheduled', ['created' => 0, 'skipped' => 3]));

        $this->actingAs($concierge)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(route('admin.cleaning.quick-schedule'), false)
            ->assertSee(__('messages.cleaning.quick_schedule_one'));
    }

    public function test_host_cannot_quick_schedule_an_unassigned_reservation(): void
    {
        $this->seed(DatabaseSeeder::class);
        $host = User::factory()->create(['role' => 'host', 'tenant_id' => Property::query()->firstOrFail()->establishment->tenant_id]);
        $assigned = Property::query()->firstOrFail();
        $host->establishments()->attach($assigned->establishment_id);
        $foreignEstablishment = Establishment::query()->create([
            'tenant_id' => $host->tenant_id,
            'name' => 'Unassigned quick cleaning establishment',
            'slug' => 'unassigned-quick-cleaning',
        ]);
        $foreign = $foreignEstablishment->properties()->create([
            'name' => 'Unassigned quick cleaning apartment',
            'slug' => 'unassigned-quick-cleaning-apartment',
            'status' => 'published',
            'is_active' => true,
            'currency' => 'XOF',
        ]);
        $foreignReservation = Reservation::query()->create([
            'property_id' => $foreign->id,
            'reservation_ref' => 'QUICK-CLEAN-FOREIGN',
            'status' => 'confirmed',
            'check_in' => today(),
            'check_out' => today()->addDay(),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'quick-clean-foreign@example.test',
            'total_amount' => 100000,
        ]);

        $this->actingAs($host)
            ->post(route('admin.cleaning.quick-schedule'), [
                'reservation_ids' => [$foreignReservation->id],
                'timing' => 'after_checkout',
            ])
            ->assertForbidden();
    }

    public function test_mobile_handover_can_schedule_cleaning_during_checkout(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $property = Property::query()->firstOrFail();
        $reservation = Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'CHECKOUT-CLEAN',
            'status' => 'checked_in',
            'check_in' => today()->subDay(),
            'check_out' => today(),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'checkout-clean@example.test',
            'total_amount' => 100000,
            'arrived_at' => now()->subDay(),
            'arrived_by' => $concierge->id,
        ]);

        $this->actingAs($concierge)
            ->patch(route('admin.reservations.arrival.update', $reservation), [
                'action' => 'departed',
                'guided' => 1,
                'departure_review_confirmed' => 1,
                'schedule_cleaning' => 1,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('cleaning_visits', [
            'reservation_id' => $reservation->id,
            'status' => 'scheduled',
        ]);
    }

    public function test_concierge_can_copy_and_share_today_cleaning_schedule_without_guest_data(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $property = Property::query()->firstOrFail();
        CleaningVisit::query()->create([
            'property_id' => $property->id,
            'created_by' => $concierge->id,
            'assignee_name' => 'Équipe WhatsApp',
            'scheduled_at' => today()->setTime(11, 0),
            'duration_minutes' => 90,
            'status' => 'scheduled',
            'instructions' => 'Préparer les serviettes.',
        ]);

        $this->actingAs($concierge)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(__('messages.cleaning.copy_schedule'))
            ->assertSee('wa.me/?text=', false)
            ->assertSee('Équipe WhatsApp')
            ->assertDontSee('reservation_ref');

        $this->actingAs($concierge)
            ->get(route('admin.cleaning.today-text'))
            ->assertOk()
            ->assertSee($property->name)
            ->assertSee('Équipe WhatsApp')
            ->assertSee('Préparer les serviettes.')
            ->assertDontSee('reservation_ref');
    }

    public function test_concierge_can_start_and_complete_cleaning_from_mobile_schedule(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $property = Property::query()->firstOrFail();
        $visit = CleaningVisit::query()->create([
            'property_id' => $property->id,
            'created_by' => $concierge->id,
            'assignee_name' => 'Équipe rapide',
            'scheduled_at' => now(),
            'duration_minutes' => 90,
            'status' => 'scheduled',
        ]);

        $this->actingAs($concierge)
            ->patch(route('admin.cleaning.quick-status', $visit), ['status' => 'in_progress'])
            ->assertRedirect();
        $this->assertSame('in_progress', $visit->fresh()->status);
        $this->assertNotNull($visit->fresh()->started_at);

        $this->actingAs($concierge)
            ->patch(route('admin.cleaning.quick-status', $visit), ['status' => 'completed'])
            ->assertRedirect();
        $this->assertSame('completed', $visit->fresh()->status);
        $this->assertNotNull($visit->fresh()->completed_at);

        $this->get(route('admin.cleaning.index'))
            ->assertOk()
            ->assertDontSee(route('admin.cleaning.quick-status', $visit) . '"', false);
    }

    public function test_concierge_dashboard_flags_overdue_cleaning(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $property = Property::query()->firstOrFail();
        CleaningVisit::query()->create([
            'property_id' => $property->id,
            'created_by' => $concierge->id,
            'assignee_name' => 'Équipe urgente',
            'scheduled_at' => now()->subHour(),
            'duration_minutes' => 90,
            'status' => 'scheduled',
        ]);

        $this->actingAs($concierge)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(__('messages.concierge.attention_cleaning_overdue'))
            ->assertSee($property->name);
    }

    public function test_operations_reminder_queues_one_scoped_daily_digest(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $property = Property::query()->firstOrFail();
        $otherTenant = \App\Models\Tenant::query()->create(['name' => 'Other operations', 'slug' => 'other-operations', 'status' => 'active']);
        $otherUser = User::factory()->create(['role' => 'concierge', 'tenant_id' => $otherTenant->id, 'email_operations_reminders' => true]);
        CleaningVisit::query()->create([
            'property_id' => $property->id,
            'created_by' => $concierge->id,
            'assignee_name' => 'Digest team',
            'scheduled_at' => today()->setTime(10, 0),
            'duration_minutes' => 90,
            'status' => 'scheduled',
        ]);

        $this->artisan('operations:queue-reminders')->assertExitCode(0);
        $this->artisan('operations:queue-reminders')->assertExitCode(0);

        $this->assertDatabaseHas('email_outbox', [
            'template' => 'operations_digest',
            'recipient_email' => $concierge->email,
            'status' => 'queued',
        ]);
        $this->assertDatabaseMissing('email_outbox', [
            'template' => 'operations_digest',
            'recipient_email' => $otherUser->email,
        ]);
        $this->assertSame(1, \App\Models\EmailOutbox::query()
            ->where('template', 'operations_digest')
            ->where('recipient_email', $concierge->email)
            ->whereDate('created_at', today())
            ->count());
    }

    public function test_operations_reminder_skips_web_push_without_vapid_keys(): void
    {
        config([
            'services.web_push.public_key' => null,
            'services.web_push.private_key' => null,
        ]);
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $subscription = PushSubscription::query()->create([
            'user_id' => $concierge->id,
            'endpoint' => 'https://push.example.test/no-vapid',
            'endpoint_hash' => hash('sha256', 'https://push.example.test/no-vapid'),
            'public_key' => str_repeat('a', 64),
            'auth_token' => str_repeat('b', 24),
        ]);
        CleaningVisit::query()->create([
            'property_id' => Property::query()->firstOrFail()->id,
            'assignee_name' => 'Push test',
            'scheduled_at' => today()->setTime(9, 0),
            'duration_minutes' => 90,
            'status' => 'scheduled',
        ]);

        $this->assertSame(0, app(\App\Services\WebPushService::class)->send($concierge, ['title' => 'Test', 'body' => 'Test']));
        $this->assertTrue($subscription->exists());
    }

    public function test_admin_schedule_marks_past_scheduled_visits_as_overdue(): void
    {
        $this->travelTo(now()->next(\Carbon\Carbon::WEDNESDAY)->setTime(12, 0));
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@afrikappart.test')->firstOrFail();
        $property = Property::query()->firstOrFail();
        CleaningVisit::query()->create([
            'property_id' => $property->id, 'assignee_name' => 'Équipe retard',
            'scheduled_at' => now()->subHours(2), 'duration_minutes' => 60, 'status' => 'scheduled',
        ]);

        $this->actingAs($admin)->get(route('admin.cleaning.index', ['date' => now()->toDateString()]))
            ->assertOk()->assertSee(__('messages.cleaning.overdue'));
    }

    private function visitPayload(Property $property): array
    {
        return [
            'property_id' => $property->id,
            'assignee_name' => 'Équipe ménage',
            'scheduled_at' => '2033-04-10 10:00:00',
            'duration_minutes' => 120,
            'status' => 'scheduled',
        ];
    }
}
