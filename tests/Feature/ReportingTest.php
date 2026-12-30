<?php

namespace Tests\Feature;

use App\Models\AdminAvailabilityBlock;
use App\Models\Establishment;
use App\Models\PaymentAttempt;
use App\Models\Property;
use App\Models\Receipt;
use App\Models\Reservation;
use App\Models\SiteReview;
use App\Models\User;
use App\Services\ReportingService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_reporting_calculates_operational_and_financial_metrics(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@afrikappart.test')->firstOrFail();
        $property = Property::query()->firstOrFail();

        $confirmed = Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'REPORT-CONFIRMED',
            'status' => 'confirmed',
            'check_in' => '2026-09-05',
            'check_out' => '2026-09-08',
            'adults' => 2,
            'children' => 1,
            'currency' => 'XOF',
            'email' => 'confirmed-report@example.com',
            'subtotal' => 80000,
            'fees' => 10000,
            'taxes' => 10000,
            'total_amount' => 100000,
        ]);
        Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'REPORT-PENDING',
            'status' => 'pending_payment',
            'check_in' => '2026-09-12',
            'check_out' => '2026-09-14',
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'pending-report@example.com',
            'total_amount' => 50000,
        ]);
        $attempt = PaymentAttempt::query()->create([
            'reservation_id' => $confirmed->id,
            'provider' => 'offline',
            'provider_reference' => 'REPORT-PAID',
            'currency' => 'XOF',
            'amount' => 100000,
            'status' => 'paid',
        ]);
        $attempt->forceFill(['created_at' => CarbonImmutable::parse('2026-09-06 12:00:00')])->save();
        Receipt::query()->create([
            'reservation_id' => $confirmed->id,
            'payment_attempt_id' => $attempt->id,
            'receipt_number' => 'RPT-0001',
            'amount' => 100000,
            'currency' => 'XOF',
            'issued_at' => '2026-09-06 12:00:00',
            'issued_by' => (string) $admin->id,
        ]);
        AdminAvailabilityBlock::query()->create([
            'property_id' => $property->id,
            'start_date' => '2026-09-20',
            'end_date' => '2026-09-22',
            'reason' => 'Maintenance',
        ]);

        $properties = collect([$property->load(['establishment', 'availabilityBlocks', 'calendarFeeds.events'])]);
        $report = app(ReportingService::class)->build(
            $properties,
            CarbonImmutable::parse('2026-09-01'),
            CarbonImmutable::parse('2026-09-30'),
        );

        $this->assertSame(2, $report['operations']['reservations']);
        $this->assertSame(3, $report['operations']['occupied_nights']);
        $this->assertSame(2, $report['operations']['blocked_nights']);
        $this->assertSame(28, $report['operations']['sellable_nights']);
        $this->assertSame(4, $report['operations']['guests']);
        $this->assertSame(10.7, $report['operations']['occupancy_rate']);
        $this->assertSame('website', $report['operations']['channels']->first()['source']);
        $this->assertSame(2, $report['operations']['channels']->first()['count']);
        $this->assertSame(100000.0, $report['finance']['collected']->first()['amount']);
        $this->assertSame(50000.0, $report['finance']['outstanding']->first()['amount']);
        $this->assertSame(100.0, $report['finance']['payment_success_rate']);

        $this->actingAs($admin)
            ->get(route('admin.reports.index', [
                'date_from' => '2026-09-01',
                'date_to' => '2026-09-30',
                'property' => $property->id,
            ]))
            ->assertOk()
            ->assertSee('Rapports')
            ->assertSee('Taux d’occupation')
            ->assertSee('100 000,00 XOF')
            ->assertSee('50 000,00 XOF')
            ->assertSee('La marge nette, les dépenses, les commissions OTA et les remboursements ne sont pas calculés');

        $csv = $this->actingAs($admin)
            ->get(route('admin.reports.export', [
                'date_from' => '2026-09-01',
                'date_to' => '2026-09-30',
                'property' => $property->id,
            ]));

        $csv->assertOk()
            ->assertDownload('reports-2026-09-01-2026-09-30.csv');
        $content = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $this->assertStringContainsString('Section;Indicateur;', $content);
        $this->assertStringContainsString('"Revenus encaissés";;XOF;100000', $content);
        $this->assertStringContainsString($property->name, $content);
    }

    public function test_reporting_includes_imported_reservations_and_reviews(): void
    {
        $this->seed(DatabaseSeeder::class);
        $property = Property::query()->with('establishment')->firstOrFail();

        Reservation::query()->create([
            'property_id' => $property->id,
            'source' => 'booking',
            'external_ref' => 'REPORT-BOOKING-1',
            'reservation_ref' => 'RPT-IMP-1',
            'status' => 'confirmed',
            'check_in' => '2026-09-10',
            'check_out' => '2026-09-13',
            'adults' => 2,
            'currency' => 'EUR',
            'subtotal' => 240,
            'total_amount' => 240,
        ]);
        SiteReview::query()->create([
            'tenant_id' => $property->establishment->tenant_id,
            'establishment_id' => $property->establishment_id,
            'property_id' => $property->id,
            'source' => 'booking',
            'reviewer_name' => 'Imported Guest',
            'rating' => 5,
            'reviewed_at' => '2026-09-14',
            'is_active' => true,
        ]);
        $otherProperty = Property::query()
            ->where('establishment_id', $property->establishment_id)
            ->whereKeyNot($property->id)
            ->firstOrFail();
        SiteReview::query()->create([
            'tenant_id' => $property->establishment->tenant_id,
            'establishment_id' => $property->establishment_id,
            'property_id' => $otherProperty->id,
            'source' => 'airbnb',
            'reviewer_name' => 'Other Property Guest',
            'rating' => 4,
            'reviewed_at' => '2026-09-18',
            'is_active' => true,
        ]);
        SiteReview::query()->create([
            'tenant_id' => $property->establishment->tenant_id,
            'establishment_id' => $property->establishment_id,
            'property_id' => null,
            'source' => 'google',
            'reviewer_name' => 'Establishment Guest',
            'rating' => 3,
            'reviewed_at' => '2026-09-20',
            'is_active' => true,
        ]);

        $report = app(ReportingService::class)->build(
            collect([$property]),
            CarbonImmutable::parse('2026-09-01'),
            CarbonImmutable::parse('2026-09-30'),
        );

        $this->assertSame(1, $report['operations']['reservations']);
        $this->assertSame(3, $report['operations']['occupied_nights']);
        $this->assertSame(2, $report['operations']['guests']);
        $this->assertSame('booking', $report['operations']['channels']->first()['source']);
        $this->assertSame(1, $report['operations']['channels']->first()['count']);
        $this->assertSame('XOF', $report['finance']['booked_value']->first()['currency']);
        $this->assertSame(157429.68, $report['finance']['booked_value']->first()['amount']);
        $this->assertSame(3, $report['quality']['review_count']);
        $this->assertSame(4.0, $report['quality']['average_rating']);
        $this->assertSame(1, $report['quality']['sources']->get('booking'));
        $this->assertSame(1, $report['quality']['sources']->get('airbnb'));
        $this->assertSame(1, $report['quality']['sources']->get('google'));

        $international = app(ReportingService::class)->build(
            collect([$property]),
            CarbonImmutable::parse('2026-09-01'),
            CarbonImmutable::parse('2026-09-30'),
            'international',
        );
        $this->assertSame('EUR', $international['finance']['booked_value']->first()['currency']);
        $this->assertSame(240.0, $international['finance']['booked_value']->first()['amount']);
    }

    public function test_booked_revenue_supports_dashboard_periods(): void
    {
        $this->seed(DatabaseSeeder::class);
        $property = Property::query()->with('establishment')->firstOrFail();
        Reservation::query()->create([
            'property_id' => $property->id,
            'source' => 'booking',
            'reservation_ref' => 'DASHBOARD-REVENUE',
            'external_ref' => 'DASHBOARD-REVENUE-EXT',
            'status' => 'confirmed',
            'check_in' => '2026-09-10',
            'check_out' => '2026-09-12',
            'currency' => 'EUR',
            'total_amount' => 100,
        ]);

        $revenue = app(ReportingService::class)->bookedRevenue(
            collect([$property]),
            CarbonImmutable::parse('2026-09-01'),
            CarbonImmutable::parse('2026-09-30'),
        );

        $this->assertSame('XOF', $revenue->first()['currency']);
        $this->assertSame(65595.7, $revenue->first()['amount']);
    }

    public function test_host_reporting_is_limited_to_assigned_establishments(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@afrikappart.test')->firstOrFail();
        $assigned = Establishment::query()->firstOrFail();
        $ownProperty = Property::query()->where('establishment_id', $assigned->id)->firstOrFail();
        $other = Establishment::query()->create([
            'tenant_id' => $assigned->tenant_id,
            'name' => 'Hidden Report Establishment',
            'slug' => 'hidden-report-establishment',
            'country_code' => 'BJ',
            'currency' => 'XOF',
        ]);
        $otherProperty = Property::query()->create([
            'establishment_id' => $other->id,
            'name' => 'Hidden Report Property',
            'slug' => 'hidden-report-property',
            'property_type' => 'apartment',
            'status' => 'published',
            'is_published' => true,
            'is_active' => true,
            'currency' => 'XOF',
            'nightly_rate_xof' => 30000,
            'minimum_stay' => 1,
            'max_guests' => 2,
            'bedrooms' => 1,
            'bathrooms' => 1,
            'beds' => 1,
        ]);
        $host = User::factory()->create([
            'role' => 'host',
            'is_admin' => false,
            'tenant_id' => $admin->tenant_id,
        ]);
        $host->establishments()->sync([$assigned->id]);

        $this->actingAs($host)
            ->get(route('admin.reports.index'))
            ->assertOk()
            ->assertSee($assigned->name)
            ->assertSee($ownProperty->name)
            ->assertDontSee($other->name)
            ->assertDontSee($otherProperty->name);

        $this->actingAs($host)
            ->get(route('admin.reports.index', ['establishment' => $other->id]))
            ->assertForbidden();

        $this->actingAs($host)
            ->get(route('admin.reports.export', ['establishment' => $other->id]))
            ->assertForbidden();
    }

    public function test_csv_export_neutralizes_spreadsheet_formulas_in_property_names(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@afrikappart.test')->firstOrFail();
        $property = Property::query()->firstOrFail();
        $property->update(['name' => '=HYPERLINK("https://example.com","click")']);

        $response = $this->actingAs($admin)->get(route('admin.reports.export', [
            'date_from' => now()->startOfMonth()->toDateString(),
            'date_to' => now()->endOfMonth()->toDateString(),
            'property' => $property->id,
        ]))->assertOk();

        $this->assertStringContainsString("'=HYPERLINK", $response->streamedContent());
    }

    public function test_customer_cannot_access_reporting(): void
    {
        $this->seed(DatabaseSeeder::class);
        $customer = User::factory()->create(['role' => 'customer', 'is_admin' => false]);

        $this->actingAs($customer)
            ->get(route('admin.reports.index'))
            ->assertForbidden();

        $this->actingAs($customer)
            ->get(route('admin.reports.export'))
            ->assertForbidden();
    }

    public function test_future_start_date_without_end_date_is_rejected(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@afrikappart.test')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.reports.index', ['date_from' => '2028-06-01']))
            ->assertRedirect()
            ->assertSessionHasErrors([
                'date_to' => __('messages.reports.invalid_period'),
            ]);
    }
}
