<?php

namespace Tests\Feature;

use App\Jobs\CompletePastReservations;
use App\Models\EmailOutbox;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationImport;
use App\Models\User;
use App\Services\AvailabilityService;
use App\Services\ReservationImport\ReservationCsvParser;
use App\Services\ReservationLifecycle;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use Tests\TestCase;

class ReservationCsvImportTest extends TestCase
{
    use RefreshDatabase;

    private const BOOKING_HEADER = 'Book number,Booked by,Guest name(s),Check-in,Check-out,Status,Rooms,Persons,Adults,Children,Price,Unit type,Duration (nights),Phone number';

    private Property $property;

    private User $concierge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->property = Property::query()->where('slug', 'appartement-401')->firstOrFail();
        $this->concierge = User::query()->where('email', 'concierge@afrikappart.test')->firstOrFail();
    }

    public function test_reimport_updates_the_same_reservations_and_keeps_staff_details(): void
    {
        $rows = [
            $this->row('1000000001', 'Test Guest One', 'ok', '87.38 EUR'),
            $this->row('1000000002', 'Test Guest Two', 'ok', '90 EUR', 20),
        ];
        $this->import($rows);
        $this->import($rows);

        $this->assertSame(2, Reservation::query()->where('source', 'booking')->count());
        $this->assertSame(2, ReservationImport::query()->latest('id')->first()->summary['unchanged']);
        $first = Reservation::query()->where('external_ref', '1000000001')->firstOrFail();
        $second = Reservation::query()->where('external_ref', '1000000002')->firstOrFail();
        $this->assertNotSame($first->guest_id, $second->guest_id);
        $this->assertNull($first->email);
        $this->assertSame('unconfirmed', $first->status);

        $this->put(route('admin.reservations.update', $first), ['email' => 'later@example.test', 'phone' => '+1 555 0100'])
            ->assertRedirect();
        $this->patch(route('admin.reservations.arrival.update', $first), ['action' => 'arrived'])->assertRedirect();

        $this->import([$this->row('1000000001', 'Test Guest One', 'cancelled_by_guest', '120.50 EUR')]);

        $first->refresh();
        $this->assertSame('cancelled', $first->status);
        $this->assertSame('120.50', $first->total_amount);
        $this->assertSame('later@example.test', $first->email);
        $this->assertSame('+1 555 0100', $first->guest->phone);
        $this->assertNotNull($first->arrived_at);
        $this->assertNotNull($first->locally_modified_at);
        $this->assertNotNull($first->import_changed_at);
        $this->assertSame('cancelled_after_arrival', $first->needs_review_reason);
    }

    public function test_ok_reimport_preserves_local_reservation_status(): void
    {
        $row = $this->row('OK-STATUS-PRESERVED', 'Status Guest', 'ok', '87.38 EUR');
        $this->import([$row]);
        $reservation = Reservation::query()->where('external_ref', 'OK-STATUS-PRESERVED')->firstOrFail();
        $reservation->update(['status' => 'confirmed']);

        $this->import([$row]);

        $this->assertSame('confirmed', $reservation->fresh()->status);
        $this->assertSame(1, ReservationImport::query()->latest('id')->first()->summary['unchanged']);
    }

    public function test_migration_reclassifies_only_confirmed_ok_imports(): void
    {
        $ok = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'MIGRATION-OK',
            'source' => 'booking',
            'external_ref' => 'migration-ok',
            'external_status' => 'OK',
            'status' => 'confirmed',
            'check_in' => today()->addDay(),
            'check_out' => today()->addDays(3),
        ]);
        $completed = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'MIGRATION-COMPLETED',
            'source' => 'booking',
            'external_ref' => 'migration-completed',
            'external_status' => 'OK',
            'status' => 'completed',
            'check_in' => today()->subDays(3),
            'check_out' => today()->subDay(),
        ]);
        $confirmedExternal = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'MIGRATION-CONFIRMED',
            'source' => 'booking',
            'external_ref' => 'migration-confirmed',
            'external_status' => 'Confirmed',
            'status' => 'confirmed',
            'check_in' => today()->addDay(),
            'check_out' => today()->addDays(3),
        ]);

        $migration = require database_path('migrations/2027_01_02_000001_reclassify_ok_reservation_imports.php');
        $migration->up();

        $this->assertSame('unconfirmed', $ok->fresh()->status);
        $this->assertSame('completed', $completed->fresh()->status);
        $this->assertSame('confirmed', $confirmedExternal->fresh()->status);
    }

    public function test_imported_reservations_are_locked_and_do_not_block_availability(): void
    {
        $this->import([$this->row('1000000001', 'Test Guest One', 'ok', '87.38 EUR')]);
        $reservation = Reservation::query()->where('external_ref', '1000000001')->firstOrFail();

        $this->patch(route('admin.reservations.update-status', $reservation), ['status' => 'cancelled'])->assertForbidden();
        $this->actingAs(User::query()->where('email', 'admin@afrikappart.test')->firstOrFail())
            ->delete(route('admin.reservations.destroy', $reservation))->assertForbidden();
        $this->assertSame('unconfirmed', $reservation->fresh()->status);

        $this->assertTrue(app(AvailabilityService::class)->isAvailable(
            $this->property,
            $reservation->check_in,
            $reservation->check_out,
        ));
    }

    public function test_staff_pages_render_for_imported_reservations(): void
    {
        $this->import([$this->row('1000000001', 'Test Guest One', 'ok', '87.38 EUR', 0)]);
        $reservation = Reservation::query()->where('external_ref', '1000000001')->firstOrFail();

        $this->get(route('admin.arrivals.index'))->assertOk()
            ->assertSee('Test Guest One')
            ->assertSee(\App\Support\DisplayCurrency::reservation($reservation, 'local', 'fr'));
        $this->get(route('admin.reservations.show', $reservation))->assertOk()
            ->assertSee('reservation-presence')->assertDontSee('reservation-payments');
        $this->get(route('admin.reservations.edit', $reservation))->assertOk();
        $this->get(route('admin.bookings.index', ['source' => 'booking']))->assertOk()
            ->assertSee('Test Guest One')
            ->assertSee('booking-reservations-table', false)
            ->assertSee('data-label=', false);
        $this->get(route('admin.bookings.index', ['view' => 'calendar']))->assertOk();
        $this->get(route('admin.bookings.index', ['view' => 'calendar', 'month' => $reservation->check_in->format('Y-m')]))
            ->assertOk()
            ->assertSee('reservation-calendar-item color-0', false);
        $this->get(route('admin.arrivals.index'))->assertOk()
            ->assertSee('arrival-table', false)
            ->assertSee('data-label=', false)
            ->assertSee('href="'.route('admin.reservations.show', $reservation).'"', false);
        $this->get(route('admin.imports.index'))->assertOk();

        $reservation->update(['status' => 'cancelled']);
        $this->get(route('admin.bookings.index'))->assertOk()->assertDontSee('Test Guest One');
        $this->get(route('admin.bookings.index', ['status' => 'cancelled']))->assertOk()->assertSee('Test Guest One');
        $this->get(route('admin.bookings.index', [
            'view' => 'calendar',
            'month' => $reservation->check_in->format('Y-m'),
            'status' => 'cancelled',
        ]))->assertOk()
            ->assertSee('reservation-calendar-item color-0 is-cancelled', false);

        $reservation->update(['status' => 'no_show']);
        $this->get(route('admin.bookings.index'))->assertOk()->assertDontSee('Test Guest One');
        $this->get(route('admin.bookings.index', ['status' => 'no_show']))->assertOk()->assertSee('Test Guest One');
        $this->get(route('admin.bookings.index', [
            'view' => 'calendar',
            'month' => $reservation->check_in->format('Y-m'),
            'status' => 'no_show',
        ]))->assertOk()
            ->assertSee('reservation-calendar-item color-0 is-no-show', false);
    }

    public function test_concierge_can_see_which_apartments_are_occupied_on_a_date(): void
    {
        $otherProperty = Property::query()
            ->where('establishment_id', $this->property->establishment_id)
            ->whereKeyNot($this->property->id)
            ->firstOrFail();
        Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'OCCUPANCY-CONFIRMED',
            'status' => 'confirmed',
            'check_in' => '2035-06-10',
            'check_out' => '2035-06-13',
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'occupancy@example.test',
            'total_amount' => 100000,
        ]);
        Reservation::query()->create([
            'property_id' => $otherProperty->id,
            'reservation_ref' => 'OCCUPANCY-CANCELLED',
            'status' => 'cancelled',
            'check_in' => '2035-06-10',
            'check_out' => '2035-06-13',
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'cancelled@example.test',
            'total_amount' => 100000,
        ]);

        $this->actingAs($this->concierge)
            ->get(route('admin.arrivals.index', ['date' => '2035-06-11']))
            ->assertOk()
            ->assertSee(__('messages.imports.occupancy_title'))
            ->assertSee($this->property->name)
            ->assertSee($otherProperty->name)
            ->assertSee('OCCUPANCY-CONFIRMED')
            ->assertDontSee('OCCUPANCY-CANCELLED')
            ->assertSee(__('messages.admin.travelers_summary', ['adults' => 1, 'children' => 0, 'infants' => 0]))
            ->assertSee(__('messages.imports.occupancy_occupied'))
            ->assertSee(__('messages.imports.occupancy_vacant'));
    }

    public function test_arrivals_use_local_currency_for_concierge_and_allow_admin_currency_switch(): void
    {
        $property = Property::query()->firstOrFail();
        $property->establishment->update([
            'currency' => 'XOF',
            'secondary_currency' => 'EUR',
            'secondary_currency_rate' => 0.002,
        ]);
        $reservation = Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'CURRENCY-ARRIVAL',
            'status' => 'confirmed',
            'check_in' => today(),
            'check_out' => today()->addDays(2),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'currency-arrival@example.test',
            'total_amount' => 100000,
            'price_provided' => true,
        ]);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $admin = User::query()->where('email', 'admin@afrikappart.test')->firstOrFail();

        $this->actingAs($concierge)
            ->get(route('admin.arrivals.index', ['display_currency' => 'international']))
            ->assertOk()
            ->assertSee('100 000 XOF')
            ->assertDontSee('id="arrival-display-currency"', false);

        $this->actingAs($admin)
            ->get(route('admin.arrivals.index', ['display_currency' => 'international']))
            ->assertOk()
            ->assertSee('200 EUR')
            ->assertSee('id="arrival-display-currency"', false);
    }

    public function test_arrivals_page_shows_unconfirmed_status_and_concierge_can_check_in(): void
    {
        $reservation = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'UNCONFIRMED-ARRIVAL',
            'status' => 'unconfirmed',
            'check_in' => today(),
            'check_out' => today()->addDays(2),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'unconfirmed-arrival@example.test',
            'total_amount' => 50000,
        ]);

        $this->actingAs($this->concierge)
            ->get(route('admin.arrivals.index'))
            ->assertOk()
            ->assertSee('unconfirmed-arrival@example.test')
            ->assertSee(__('messages.admin.status_unconfirmed'));

        $this->patch(route('admin.reservations.arrival.update', $reservation), ['action' => 'arrived'])
            ->assertRedirect();
        $this->assertSame('checked_in', $reservation->fresh()->status);
    }

    public function test_overlapping_calendar_reservations_receive_different_colors(): void
    {
        $first = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'COLOR-OVERLAP-1',
            'status' => 'confirmed',
            'check_in' => '2035-08-10',
            'check_out' => '2035-08-14',
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'color-one@example.test',
            'total_amount' => 100000,
        ]);
        $second = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'COLOR-OVERLAP-2',
            'status' => 'pending',
            'check_in' => '2035-08-12',
            'check_out' => '2035-08-16',
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'color-two@example.test',
            'total_amount' => 100000,
        ]);

        $this->actingAs($this->concierge)
            ->get(route('admin.bookings.index', ['view' => 'calendar', 'month' => '2035-08']))
            ->assertOk()
            ->assertSee('reservation-calendar-item color-0', false)
            ->assertSee('reservation-calendar-item color-1', false);
    }

    public function test_global_search_finds_reservations_by_guest_name_email_or_formatted_phone(): void
    {
        $guest = \App\Models\ReservationGuest::query()->create([
            'full_name' => 'Amina Global Search',
            'email' => 'amina.search@example.test',
            'phone' => '+229 97 00 11 22',
        ]);
        $reservation = Reservation::query()->create([
            'property_id' => $this->property->id,
            'guest_id' => $guest->id,
            'reservation_ref' => 'GLOBAL-SEARCH-1',
            'status' => 'confirmed',
            'check_in' => now()->addDay(),
            'check_out' => now()->addDays(3),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => $guest->email,
            'total_amount' => 100000,
        ]);

        foreach (['Amina Global', 'amina.search@example.test', '22997001122'] as $term) {
            $this->actingAs($this->concierge)
                ->get(route('admin.reservations.index', ['search' => $term]))
                ->assertOk()
                ->assertSee($reservation->reservation_ref)
                ->assertSee('global-reservation-search', false)
                ->assertSee($guest->full_name);
        }
    }

    public function test_host_global_search_does_not_reveal_unassigned_reservations(): void
    {
        $host = User::factory()->create([
            'role' => 'host',
            'is_admin' => false,
            'tenant_id' => $this->property->establishment->tenant_id,
        ]);
        $host->establishments()->attach($this->property->establishment_id);
        $unassignedProperty = Property::query()
            ->where('establishment_id', '!=', $this->property->establishment_id)
            ->first();
        if (! $unassignedProperty) {
            $unassignedEstablishment = $this->property->establishment->replicate(['id']);
            $unassignedEstablishment->name = 'Hidden establishment';
            $unassignedEstablishment->slug = 'hidden-establishment-' . uniqid();
            $unassignedEstablishment->save();
            $unassignedProperty = $this->property->replicate(['id']);
            $unassignedProperty->establishment_id = $unassignedEstablishment->id;
            $unassignedProperty->slug = 'hidden-property-' . uniqid();
            $unassignedProperty->name = 'Hidden property';
            $unassignedProperty->calendar_export_token = bin2hex(random_bytes(24));
            $unassignedProperty->save();
        }
        $hidden = Reservation::query()->create([
            'property_id' => $unassignedProperty->id,
            'reservation_ref' => 'HIDDEN-GLOBAL-SEARCH',
            'status' => 'confirmed',
            'check_in' => now()->addDay(),
            'check_out' => now()->addDays(3),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'hidden-global@example.test',
            'total_amount' => 100000,
        ]);

        $this->actingAs($host)
            ->get(route('admin.reservations.index', ['search' => 'hidden-global@example.test']))
            ->assertOk()
            ->assertDontSee($hidden->reservation_ref);
    }

    public function test_concierge_captures_private_arrival_and_departure_evidence(): void
    {
        Storage::fake('local');
        $reservation = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'HANDOVER-EVIDENCE',
            'status' => 'confirmed',
            'check_in' => now()->toDateString(),
            'check_out' => now()->addDays(2)->toDateString(),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'handover@example.test',
            'total_amount' => 100000,
        ]);

        $this->actingAs($this->concierge)
            ->patch(route('admin.reservations.arrival.update', $reservation), [
                'action' => 'arrived',
                'arrival_meter_reading' => '012345.6',
                'arrival_meter_photo' => UploadedFile::fake()->image('arrival-meter.jpg'),
                'customer_id_photos' => [UploadedFile::fake()->image('id-front.jpg'), UploadedFile::fake()->image('id-back.jpg')],
                'signed_contract_photo' => UploadedFile::fake()->image('signed-contract.jpg'),
                'arrival_payment_type' => 'deposit',
                'arrival_payment_amount' => '25000',
                'arrival_payment_photo' => UploadedFile::fake()->image('deposit.jpg'),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('reservation_handover_documents', [
            'reservation_id' => $reservation->id,
            'stage' => 'arrival',
            'category' => 'meter',
            'meter_reading' => '012345.6',
        ]);
        $this->assertSame(5, $reservation->handoverDocuments()->where('stage', 'arrival')->count());

        $this->actingAs($this->concierge)
            ->patch(route('admin.reservations.arrival.update', $reservation), [
                'action' => 'departed',
                'departure_meter_reading' => '012390.2',
                'departure_meter_photo' => UploadedFile::fake()->image('departure-meter.jpg'),
                'electricity_amount' => '7500',
                'electricity_photo' => UploadedFile::fake()->image('electricity.jpg'),
                'closing_balance_amount' => '5000',
                'closing_balance_photo' => UploadedFile::fake()->image('closing-balance.jpg'),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('reservation_handover_documents', [
            'reservation_id' => $reservation->id,
            'stage' => 'departure',
            'category' => 'electricity_payment',
            'amount' => '7500.00',
        ]);
        $this->assertDatabaseHas('reservation_handover_documents', [
            'reservation_id' => $reservation->id,
            'stage' => 'departure',
            'category' => 'closing_balance',
            'amount' => '5000.00',
        ]);
        $this->assertSame('completed', $reservation->fresh()->status);

        $this->get(route('admin.reservations.show', $reservation))
            ->assertOk()
            ->assertSee(__('messages.handover.saved_records'))
            ->assertSee('012345.6')
            ->assertSee(__('messages.handover.category_signed_contract'));

        $document = $reservation->handoverDocuments()->firstOrFail();
        $this->actingAs($this->concierge)
            ->get(route('admin.reservations.handover-document', [$reservation, $document]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $customer = User::factory()->create(['role' => 'customer', 'tenant_id' => null]);
        $this->actingAs($customer)
            ->get(route('admin.reservations.handover-document', [$reservation, $document]))
            ->assertForbidden();
    }

    public function test_concierge_uses_guided_mobile_checkin_and_checkout(): void
    {
        Storage::fake('local');
        $reservation = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'MOBILE-HANDOVER',
            'status' => 'confirmed',
            'check_in' => today(),
            'check_out' => today()->addDays(2),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'mobile-handover@example.test',
            'total_amount' => 100000,
        ]);

        $this->actingAs($this->concierge)
            ->get(route('admin.reservations.handover', [$reservation, 'check-in']))
            ->assertOk()
            ->assertSee(__('messages.concierge.checkin_title'))
            ->assertSee('concierge-step-card', false)
            ->assertSee('data-concierge-handover-form', false)
            ->assertSee('data-photo-preview-input', false)
            ->assertSee('data-draft-field', false)
            ->assertSee(__('messages.concierge.required'))
            ->assertSee('data-evidence-summary', false)
            ->assertSee('data-handover-connection-status', false)
            ->assertSee('data-concierge-step-jump', false)
            ->assertSee('data-handover-summary-toggle', false)
            ->assertSee('data-handover-retry', false)
            ->assertSee('concierge-sticky-submit', false);

        $this->patch(route('admin.reservations.arrival.update', $reservation), [
            'action' => 'arrived',
            'guided' => 1,
            'return_to_dashboard' => 1,
            'arrival_meter_reading' => '00420.5',
            'tour_confirmed' => 1,
        ])->assertRedirect(route('admin.dashboard'));

        $this->actingAs($this->concierge)
            ->get(route('admin.reservations.handover', [$reservation, 'check-out']))
            ->assertOk()
            ->assertSee(__('messages.concierge.checkout_title'));

        $this->patch(route('admin.reservations.arrival.update', $reservation), [
            'action' => 'departed',
            'guided' => 1,
            'return_to_dashboard' => 1,
            'departure_meter_reading' => '00460.5',
            'departure_review_confirmed' => 1,
        ])->assertRedirect(route('admin.dashboard'));
        $this->assertSame('completed', $reservation->fresh()->status);
    }

    public function test_repeated_handover_submission_id_is_idempotent(): void
    {
        Storage::fake('local');
        $reservation = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'IDEMPOTENT-HANDOVER',
            'status' => 'confirmed',
            'check_in' => today(),
            'check_out' => today()->addDays(2),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'idempotent@example.test',
            'total_amount' => 100000,
        ]);
        $submissionId = (string) \Illuminate\Support\Str::uuid();
        $payload = [
            'action' => 'arrived',
            'guided' => 1,
            'submission_id' => $submissionId,
            'tour_confirmed' => 1,
            'arrival_meter_reading' => '1000.5',
            'arrival_meter_photo' => UploadedFile::fake()->image('meter.jpg'),
        ];

        $this->actingAs($this->concierge)->patch(route('admin.reservations.arrival.update', $reservation), $payload)->assertRedirect();
        $this->patch(route('admin.reservations.arrival.update', $reservation), $payload)->assertRedirect();

        $this->assertDatabaseCount('reservation_handover_documents', 1);
        $this->assertSame([$submissionId], $reservation->fresh()->handover_submission_ids);
    }

    public function test_concierge_can_defer_and_collect_payment_after_checkin(): void
    {
        Storage::fake('local');
        $guest = \App\Models\ReservationGuest::query()->create([
            'full_name' => 'Deferred Payment Guest',
            'email' => 'deferred-payment@example.test',
            'phone' => '+229 97 00 11 22',
        ]);
        $reservation = Reservation::query()->create([
            'property_id' => $this->property->id,
            'guest_id' => $guest->id,
            'reservation_ref' => 'DEFERRED-PAYMENT',
            'status' => 'confirmed',
            'check_in' => today(),
            'check_out' => today()->addDays(2),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'deferred-payment@example.test',
            'total_amount' => 100000,
        ]);

        $this->actingAs($this->concierge)
            ->patch(route('admin.reservations.arrival.update', $reservation), [
                'action' => 'arrived',
                'guided' => 1,
                'tour_confirmed' => 1,
                'defer_payment' => 1,
                'payment_due_at' => today()->addDay()->toDateString(),
                'payment_deferred_reason' => 'Guest arrived without cash.',
            ])
            ->assertRedirect();

        $reservation->refresh();
        $this->assertTrue($reservation->payment_due_at->isSameDay(today()->addDay()));
        $this->assertSame('Guest arrived without cash.', $reservation->payment_deferred_reason);

        $this->actingAs($this->concierge)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(__('messages.concierge.payments'))
            ->assertSee(__('messages.concierge.collect_payment'))
            ->assertSee(__('messages.concierge.send_payment_reminder'));

        $this->actingAs($this->concierge)
            ->get(route('admin.reservations.collect-payment', $reservation))
            ->assertOk()
            ->assertSee(__('messages.concierge.collect_payment_title'))
            ->assertSee('100 000 XOF');

        $this->actingAs($this->concierge)
            ->post(route('admin.reservations.collect-deferred-payment', $reservation), [
                'amount' => 100000,
                'payment_proof' => UploadedFile::fake()->image('late-payment.jpg'),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('payment_attempts', [
            'reservation_id' => $reservation->id,
            'amount' => '100000.00',
            'status' => 'paid',
        ]);
        $this->assertNull($reservation->fresh()->payment_due_at);

        $reservation->update(['payment_due_at' => today()->toDateString()]);
        $this->actingAs($this->concierge)
            ->post(route('admin.reservations.collect-deferred-payment', $reservation), [
                'amount' => 50000,
                'payment_proof' => UploadedFile::fake()->image('overpayment.jpg'),
            ])
            ->assertSessionHasErrors('amount');
    }

    public function test_concierge_can_report_and_resolve_private_incident(): void
    {
        Storage::fake('local');
        $reservation = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'INCIDENT-REPORT-1',
            'status' => 'checked_in',
            'check_in' => today(),
            'check_out' => today()->addDays(2),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'incident@example.test',
            'total_amount' => 100000,
        ]);

        $this->actingAs($this->concierge)
            ->post(route('admin.reservations.incidents.store', $reservation), [
                'category' => 'damage',
                'severity' => 'high',
                'description' => 'Broken bedside lamp.',
                'estimated_amount' => 12000,
                'photos' => [UploadedFile::fake()->image('lamp.jpg')],
            ])
            ->assertRedirect(route('admin.reservations.show', $reservation));

        $incident = $reservation->incidents()->firstOrFail();
        $this->assertDatabaseHas('reservation_incidents', [
            'id' => $incident->id,
            'status' => 'open',
            'severity' => 'high',
        ]);
        $this->assertSame(1, $incident->photos()->count());

        $this->actingAs($this->concierge)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(__('messages.incidents.open_attention', ['severity' => __('messages.incidents.severity_high')]));

        $this->patch(route('admin.reservations.incidents.resolve', [$reservation, $incident]), [
            'resolution_note' => 'Lamp replaced.',
        ])->assertRedirect();
        $this->assertSame('resolved', $incident->fresh()->status);
    }

    public function test_concierge_can_edit_welcome_guide_and_track_reservation_checklist(): void
    {
        $reservation = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'WELCOME-GUIDE-1',
            'status' => 'confirmed',
            'check_in' => now()->toDateString(),
            'check_out' => now()->addDays(2)->toDateString(),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'welcome-guide@example.test',
            'total_amount' => 100000,
        ]);

        $page = $this->actingAs($this->concierge)
            ->get(route('admin.reservations.show', $reservation))
            ->assertOk()
            ->assertSee(__('messages.welcome_guide.title'))
            ->assertSee(__('messages.welcome_guide.card_1_title'));

        $cards = $this->property->establishment->welcomeGuideCards('fr');
        $cards[0]['title'] = 'Vérifier la réservation et les voyageurs';
        $this->actingAs($this->concierge)
            ->put(route('admin.reservations.welcome-guide.update', $reservation), ['guide_cards' => $cards])
            ->assertRedirect();
        $this->assertSame('Vérifier la réservation et les voyageurs', $this->property->establishment->fresh()->welcome_guide[0]['title']);

        $this->actingAs($this->concierge)
            ->patch(route('admin.reservations.welcome-checklist.update', $reservation), [
                'card_id' => $cards[0]['id'],
                'completed' => 1,
            ])
            ->assertRedirect();

        $this->assertArrayHasKey($cards[0]['id'], $reservation->fresh()->welcome_checklist);
        $this->get(route('admin.reservations.show', $reservation))
            ->assertOk()
            ->assertSee(__('messages.welcome_guide.mark_pending'));
    }

    public function test_completed_stay_without_guest_email_notifies_staff_once(): void
    {
        $this->import([$this->row('1000000001', 'Test Guest One', 'ok', '87.38 EUR', -5)]);

        CompletePastReservations::dispatchSync();
        CompletePastReservations::dispatchSync();

        $emails = EmailOutbox::query()->where('template', 'stay_completed_staff')->get();
        $this->assertTrue($emails->contains('recipient_email', $this->concierge->email));
        $this->assertSame($emails->count(), $emails->unique('recipient_email')->count());
        Artisan::call('messages:send-email-notifications');
        $this->assertSame(0, EmailOutbox::query()->where('template', 'stay_completed_staff')->where('status', '!=', 'sent')->count());
    }

    public function test_airbnb_earnings_are_ignored_and_damaged_values_are_rejected(): void
    {
        $parser = app(ReservationCsvParser::class);

        $airbnb = $parser->parse(
            "Confirmation code,Status,Guest name,Contact,# of adults,# of children,# of infants,Start date,End date,# of nights,Booked,Listing,Earnings\n"
            ."HMTEST0001,Confirmed,Test Guest,+1 555 0101,2,0,0,2030-01-10,2030-01-14,4,2029-12-01,Test Loft,\$612.00\n",
            'airbnb',
        );
        $this->assertNull($airbnb[0]['amount']);
        $this->assertNull($airbnb[0]['error']);

        $booking = $parser->parse(
            "\xEF\xBB\xBF".self::BOOKING_HEADER."\n"
            ."1,A,A,2030-01-10,2030-01-12,ok,1,2,2,0,87.38 EUR,Unit,2,2.34706E+12\n"
            ."2,B,B,2030-01-10,2030-01-12,no_idea,1,2,2,0,87.38 EUR,Unit,2,\n"
            ."3,C,C,2030-01-10,2030-01-12,ok,2,4,4,0,87.38 EUR,Unit,2,\n"
            ."4,D,D,2030-01-10,2030-01-12,no_show,1,2,2,0,87.38 EUR,Unit,2,\n",
            'booking',
        );
        $this->assertNull($booking[0]['phone']);
        $this->assertSame('phone_rejected', $booking[0]['warning']);
        $this->assertSame('unknown_status', $booking[1]['error']);
        $this->assertSame('multi_room', $booking[2]['error']);
        $this->assertSame('no_show', $booking[3]['status']);
        $this->assertNull($booking[3]['error']);
    }

    public function test_confirmed_reservation_can_transition_to_no_show_and_reopen(): void
    {
        $reservation = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'NO-SHOW-LIFECYCLE',
            'status' => 'confirmed',
            'check_in' => today()->addDays(35),
            'check_out' => today()->addDays(37),
        ]);
        $lifecycle = app(ReservationLifecycle::class);
        $availability = app(AvailabilityService::class);

        $lifecycle->assertTransition($reservation, 'no_show', $availability);
        $reservation->update(['status' => 'no_show']);
        $lifecycle->assertTransition($reservation, 'confirmed', $availability);

        $this->assertTrue(true);
    }

    public function test_concierge_can_confirm_arrivals_add_notes_and_contact_guests_on_whatsapp(): void
    {
        $reservation = Reservation::query()->create([
            'property_id' => $this->property->id,
            'reservation_ref' => 'CONCIERGE-ARRIVAL',
            'status' => 'confirmed',
            'check_in' => today(),
            'check_out' => today()->addDays(2),
            'email' => 'whatsapp-guest@example.com',
        ]);
        $guest = \App\Models\ReservationGuest::query()->create([
            'full_name' => 'WhatsApp Guest',
            'phone' => '+229 90 60 00 00',
        ]);
        $reservation->update(['guest_id' => $guest->id]);

        $this->actingAs($this->concierge)
            ->patch(route('admin.reservations.arrival.update', $reservation), ['action' => 'arrived'])
            ->assertRedirect();
        $this->assertSame('checked_in', $reservation->fresh()->status);
        $this->assertNotNull($reservation->fresh()->arrived_at);

        $this->post(route('admin.reservations.internal-notes.store', $reservation), [
            'body' => 'Guest welcomed by concierge.',
        ])->assertRedirect();
        $this->assertDatabaseHas('reservation_notes', [
            'reservation_id' => $reservation->id,
            'user_id' => $this->concierge->id,
            'body' => 'Guest welcomed by concierge.',
        ]);

        $this->get(route('admin.reservations.show', $reservation))
            ->assertOk()
            ->assertSee('https://wa.me/22990600000', false)
            ->assertSee(__('messages.admin.contact_whatsapp'))
            ->assertSee('Guest welcomed by concierge.');
    }

    public function test_booking_import_accepts_french_csv_headers(): void
    {
        $header = 'Numéro de réservation;Réservé par;Nom du client;Arrivée&nbsp;;Départ&nbsp;;Statut;Hébergements;Personnes;Adultes;Enfants;Tarif;Type d’hébergement;Durée (nuits);Numéro de téléphone';
        $row = '6509342909;Hunpe, Sesede;Sesede Hunpe;2030-01-10;2030-01-14;ok;1;2;2;0;159.56 EUR;Appartement 1 chambre #402;4;2299060748595';

        $parsed = app(ReservationCsvParser::class)->parse($header."\n".$row."\n", 'booking');

        $this->assertSame('6509342909', $parsed[0]['external_ref']);
        $this->assertSame('Appartement 1 chambre #402', $parsed[0]['listing']);
        $this->assertSame('unconfirmed', $parsed[0]['status']);
        $this->assertNull($parsed[0]['error']);
    }

    public function test_booking_import_accepts_original_french_xls_export(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['Numéro de réservation', 'Nom du client', 'Arrivée&nbsp;', 'Départ&nbsp;', 'Statut', 'Hébergements', 'Personnes', 'Adultes', 'Enfants', 'Tarif', 'Type d’hébergement', 'Durée (nuits)', 'Numéro de téléphone'],
            ['6509342909', 'Sesede Hunpe', '2030-01-10', '2030-01-14', 'ok', 1, 2, 2, 0, '159.56 EUR', 'Appartement 1 chambre #402', 4, '2299060748595'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'booking-import-');

        try {
            (new Xls($spreadsheet))->save($path);
            $parsed = app(ReservationCsvParser::class)->parseSpreadsheet($path, 'xls', 'booking');

            $this->assertSame('6509342909', $parsed[0]['external_ref']);
            $this->assertSame('Appartement 1 chambre #402', $parsed[0]['listing']);
            $this->assertNull($parsed[0]['error']);
        } finally {
            $spreadsheet->disconnectWorksheets();
            @unlink($path);
        }
    }

    private function row(string $reference, string $guest, string $status, string $price, int $offset = 10): string
    {
        $checkIn = today()->addDays($offset)->toDateString();
        $checkOut = today()->addDays($offset + 2)->toDateString();

        return "{$reference},{$guest},{$guest},{$checkIn},{$checkOut},{$status},1,2,2,0,{$price},Unit 401,2,";
    }

    private function import(array $rows): void
    {
        $this->actingAs($this->concierge);
        $file = UploadedFile::fake()->createWithContent('export.csv', self::BOOKING_HEADER."\n".implode("\n", $rows)."\n");
        $response = $this->post(route('admin.imports.upload'), ['source' => 'booking', 'file' => $file]);
        $token = basename($response->assertRedirect()->headers->get('Location'));

        $this->get(route('admin.imports.preview', $token))->assertOk();
        $this->post(route('admin.imports.map', $token), [
            'mappings' => [['listing' => 'Unit 401', 'property_id' => $this->property->id]],
        ])->assertRedirect();
        $this->get(route('admin.imports.preview', $token))->assertOk();
        $this->post(route('admin.imports.apply', $token))->assertRedirect(route('admin.imports.index'));
    }
}
