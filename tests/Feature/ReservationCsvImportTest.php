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

    public function test_imported_reservations_are_locked_and_do_not_block_availability(): void
    {
        $this->import([$this->row('1000000001', 'Test Guest One', 'ok', '87.38 EUR')]);
        $reservation = Reservation::query()->where('external_ref', '1000000001')->firstOrFail();

        $this->patch(route('admin.reservations.update-status', $reservation), ['status' => 'cancelled'])->assertForbidden();
        $this->actingAs(User::query()->where('email', 'admin@afrikappart.test')->firstOrFail())
            ->delete(route('admin.reservations.destroy', $reservation))->assertForbidden();
        $this->assertSame('confirmed', $reservation->fresh()->status);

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

        $this->get(route('admin.arrivals.index'))->assertOk()->assertSee('Test Guest One')->assertSee('87.38 EUR');
        $this->get(route('admin.reservations.show', $reservation))->assertOk()
            ->assertSee('reservation-presence')->assertDontSee('reservation-payments');
        $this->get(route('admin.reservations.edit', $reservation))->assertOk();
        $this->get(route('admin.bookings.index', ['source' => 'booking']))->assertOk()
            ->assertSee('Test Guest One')
            ->assertSee('booking-reservations-table', false)
            ->assertSee('data-label=', false);
        $this->get(route('admin.bookings.index', ['view' => 'calendar']))->assertOk();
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
            ->assertSee('reservation-calendar-item is-cancelled', false);

        $reservation->update(['status' => 'no_show']);
        $this->get(route('admin.bookings.index'))->assertOk()->assertDontSee('Test Guest One');
        $this->get(route('admin.bookings.index', ['status' => 'no_show']))->assertOk()->assertSee('Test Guest One');
        $this->get(route('admin.bookings.index', [
            'view' => 'calendar',
            'month' => $reservation->check_in->format('Y-m'),
            'status' => 'no_show',
        ]))->assertOk()
            ->assertSee('reservation-calendar-item is-no-show', false);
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
        $this->assertSame('confirmed', $parsed[0]['status']);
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
