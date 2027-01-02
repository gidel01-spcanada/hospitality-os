<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\EmailOutbox;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthAndAdminFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_and_customer_dashboard_work(): void
    {
        $this->seed(DatabaseSeeder::class);

        $response = $this->post('/register', [
            'name' => 'Amina Diallo',
            'email' => 'amina@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'locale' => 'en',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertDatabaseHas('users', ['email' => 'amina@example.com', 'role' => 'customer', 'locale' => 'en']);
        $this->assertAuthenticated();
    }

    public function test_registration_page_includes_language_preference(): void
    {
        $this->withSession(['locale' => 'en'])
            ->get('/register')
            ->assertOk()
            ->assertSee('name="locale"', false)
            ->assertSee('Language')
            ->assertSee('English');
    }

    public function test_guest_can_switch_locale_and_only_sees_the_alternate_language(): void
    {
        $this->withSession(['locale' => 'fr'])
            ->get('/')
            ->assertSee('href="' . route('language.switch', ['locale' => 'en']) . '"', false)
            ->assertDontSee('href="' . route('language.switch', ['locale' => 'fr']) . '"', false)
            ->assertSee('Séjours premium pour des escapades sereines en Afrique de l’Ouest.');

        $this->withSession(['locale' => 'fr'])
            ->get('/language/en')
            ->assertRedirect('/')
            ->assertCookie('locale', 'en');

        $this->assertSame('en', session('locale'));
        $this->withCookie('locale', 'en')
            ->get('/')
            ->assertSee('Home')
            ->assertSee('Premium stays for peaceful getaways in West Africa.')
            ->assertDontSee('Séjours premium pour des escapades sereines en Afrique de l’Ouest.');
    }

    public function test_authenticated_user_uses_saved_locale_and_sees_no_language_switcher(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = User::factory()->create(['locale' => 'en']);

        $this->actingAs($user)
            ->withSession(['locale' => 'fr'])
            ->get('/')
            ->assertSee('Home')
            ->assertDontSee('language.switch');
    }

    public function test_admin_access_is_restricted_to_admin_users(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();
        $customer = User::factory()->create([
            'name' => 'Regular Guest',
            'role' => 'customer',
            'is_admin' => false,
        ]);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('>1<', false)
            ->assertSee(__('messages.admin.active_reservations'))
            ->assertSee(__('messages.admin.current_month_revenue'))
            ->assertSee(__('messages.admin.current_year_revenue'))
            ->assertSee(__('messages.admin.last_year_revenue'))
            ->assertSee(__('messages.admin.next_month_bookings'));

        $this->actingAs($customer)
            ->get('/admin')
            ->assertForbidden();
    }

    public function test_admin_login_redirects_to_admin_dashboard(): void
    {
        $this->seed(DatabaseSeeder::class);

        $response = $this->post('/login', [
            'email' => 'admin@afrikappart.test',
            'password' => 'Password123!',
        ]);

        $response->assertRedirect('/admin');
        $this->assertAuthenticatedAs(User::where('email', 'admin@afrikappart.test')->firstOrFail());
    }

    public function test_admin_dashboard_can_switch_revenue_display_currency(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'admin@afrikappart.test')->firstOrFail();
        $property = \App\Models\Property::query()->firstOrFail();
        $property->establishment->update([
            'currency' => 'XOF',
            'secondary_currency' => 'EUR',
            'secondary_currency_rate' => 0.002,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.dashboard', ['display_currency' => 'international']))
            ->assertOk()
            ->assertSee('id="dashboard-display-currency"', false)
            ->assertSee('value="international" selected', false);
    }

    public function test_admin_and_host_can_enter_and_exit_concierge_mode_without_losing_permissions(): void
    {
        $this->seed(DatabaseSeeder::class);
        $property = \App\Models\Property::query()->firstOrFail();
        foreach ([
            User::query()->where('email', 'admin@afrikappart.test')->firstOrFail(),
            User::query()->where('email', 'host@afrikappart.test')->firstOrFail(),
        ] as $staff) {
            $this->actingAs($staff)
                ->post(route('admin.concierge-mode.toggle'))
                ->assertRedirect(route('admin.dashboard'));

            $this->assertTrue(session('concierge_mode'));
            $this->get(route('admin.dashboard'))
                ->assertOk()
                ->assertSee('concierge-mobile-home', false)
                ->assertSee(__('messages.concierge.exit_mode'));

            $this->post(route('admin.concierge-mode.toggle'))
                ->assertRedirect(route('admin.dashboard'));
            $this->assertFalse(session('concierge_mode'));
            $this->get(route('admin.dashboard'))
                ->assertOk()
                ->assertDontSee('concierge-mobile-home', false)
                ->assertSee(__('messages.concierge.enter_mode'));
        }
    }

    public function test_concierge_login_redirects_to_the_authenticated_portal(): void
    {
        $concierge = User::factory()->create([
            'email' => 'portal-concierge@example.com',
            'password' => 'Password123!',
            'role' => 'concierge',
            'is_admin' => false,
        ]);

        $this->post('/login', [
            'email' => $concierge->email,
            'password' => 'Password123!',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($concierge);
    }

    public function test_login_uses_one_generic_error_for_unknown_email_and_wrong_password(): void
    {
        $this->seed(DatabaseSeeder::class);

        foreach ([
            ['unknown@example.com', 'Password123!'],
            ['admin@afrikappart.test', 'incorrect-password'],
        ] as [$email, $password]) {
            $response = $this->withSession(['locale' => 'en'])
                ->from('/login')
                ->followingRedirects()
                ->post('/login', ['email' => $email, 'password' => $password]);

            $response->assertOk()
                ->assertSee('Invalid email or password.')
                ->assertDontSee('We could not find an account');
            $this->assertSame(1, substr_count($response->getContent(), 'Invalid email or password.'));
        }
    }

    public function test_admin_can_manage_user_access_and_preferences(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();
        $customer = User::factory()->create(['role' => 'customer', 'locale' => 'fr']);

        $this->actingAs($admin)
            ->put('/admin/users/' . $customer->id, [
                'name' => 'Managed Customer',
                'email' => 'managed@example.com',
                'role' => 'admin',
                'locale' => 'en',
                'email_verified' => '1',
                'email_marketing' => '1',
            ])
            ->assertRedirect('/admin/users');

        $this->assertDatabaseHas('users', [
            'id' => $customer->id,
            'name' => 'Managed Customer',
            'email' => 'managed@example.com',
            'role' => 'admin',
            'is_admin' => true,
            'locale' => 'en',
            'email_marketing' => true,
        ]);
    }

    public function test_admin_cannot_remove_own_administrator_access(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();

        $this->actingAs($admin)
            ->from('/admin/users/' . $admin->id . '/edit')
            ->put('/admin/users/' . $admin->id, [
                'name' => $admin->name,
                'email' => $admin->email,
                'role' => 'customer',
                'locale' => $admin->locale,
            ])
            ->assertSessionHasErrors('role');
    }

    public function test_admin_can_deactivate_user_and_deactivated_user_cannot_login(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();
        $customer = User::factory()->create(['email' => 'inactive@example.com', 'password' => 'Password123!', 'is_active' => true]);

        $this->actingAs($admin)
            ->get('/admin/users/' . $customer->id . '/edit')
            ->assertOk()
            ->assertSee('<input type="hidden" name="is_active" value="0">', false);

        $this->actingAs($admin)
            ->put('/admin/users/' . $customer->id, [
                'name' => $customer->name,
                'email' => $customer->email,
                'role' => 'customer',
                'locale' => 'fr',
                'is_active' => '0',
            ])
            ->assertRedirect('/admin/users');

        $this->assertDatabaseHas('users', ['id' => $customer->id, 'is_active' => false]);
        $this->post('/logout')->assertRedirect('/');
        $this->post('/login', ['email' => $customer->email, 'password' => 'Password123!'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_concierge_can_coordinate_reservations_but_not_manage_properties(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();
        $concierge = User::factory()->create(['role' => 'concierge', 'is_admin' => false]);

        $this->actingAs($admin)
            ->put('/admin/users/' . $concierge->id, [
                'name' => $concierge->name,
                'email' => $concierge->email,
                'role' => 'concierge',
                'locale' => 'fr',
            ])
            ->assertRedirect('/admin/users');

        $this->actingAs($concierge)->get('/admin')->assertOk();
        $this->actingAs($concierge)->get('/admin')
            ->assertDontSee('href="/admin/bookings/create"', false)
            ->assertSee('href="' . route('account.profile') . '"', false)
            ->assertSee('href="' . route('admin.arrivals.index') . '"', false)
            ->assertSee(__('messages.imports.arrivals_title'))
            ->assertDontSee('href="' . route('admin.imports.index') . '"', false)
            ->assertDontSee(__('messages.admin.current_month_revenue'))
            ->assertDontSee(__('messages.admin.active_users'))
            ->assertDontSee(__('messages.admin.establishments'))
            ->assertDontSee('href="' . route('dashboard') . '"', false)
            ->assertDontSee('href="' . route('admin.users.index') . '"', false)
            ->assertDontSee('href="' . route('admin.properties.index') . '"', false)
            ->assertDontSee('href="' . route('admin.settings') . '"', false);
        $this->actingAs($concierge)->get('/admin/reservations')->assertOk();
        $this->actingAs($concierge)->get(route('admin.arrivals.index'))->assertOk();
        $this->actingAs($concierge)->get('/admin/reservations')
            ->assertDontSee('href="/admin/bookings/create"', false);
        $this->actingAs($concierge)->get(route('admin.bookings.create'))->assertForbidden();
        $this->actingAs($concierge)->post(route('admin.bookings.store'), [])->assertForbidden();
        $this->actingAs($concierge)->get(route('account.profile'))->assertOk();
        $this->actingAs($concierge)->get('/admin/properties')->assertForbidden();
        $this->actingAs($concierge)->get('/admin/users')->assertForbidden();
    }

    public function test_legacy_concierge_without_tenant_sees_on_premise_reservations_and_quick_links(): void
    {
        config(['platform.mode' => 'on_premise']);
        $this->seed(DatabaseSeeder::class);
        $property = \App\Models\Property::query()->firstOrFail();
        $concierge = User::factory()->create([
            'role' => 'concierge',
            'is_admin' => false,
            'tenant_id' => null,
        ]);
        $reservation = \App\Models\Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'LEGACY-CONCIERGE-RESERVATION',
            'status' => 'confirmed',
            'check_in' => now()->addDays(2),
            'check_out' => now()->addDays(4),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'legacy-concierge-guest@example.test',
            'total_amount' => 100000,
        ]);

        $this->actingAs($concierge)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('concierge-mobile-home', false)
            ->assertSee('concierge-bottom-nav', false)
            ->assertSee(route('admin.reservations.index'), false)
            ->assertSee(route('admin.arrivals.index'), false)
            ->assertSee(route('admin.messages.index'), false)
            ->assertSee(route('admin.cleaning.index'), false);

        $this->actingAs($concierge)
            ->get(route('admin.reservations.index', ['focus_search' => 1]))
            ->assertOk()
            ->assertSee('data-concierge-search-input', false)
            ->assertSee('data-recent-searches', false);

        $this->actingAs($concierge)
            ->get(route('admin.reservations.index', ['focus_search' => 1]))
            ->assertOk()
            ->assertSee('data-concierge-search-input', false)
            ->assertSee($reservation->reservation_ref);
        $this->actingAs($concierge)
            ->get(route('admin.reservations.show', $reservation))
            ->assertOk();
    }

    public function test_on_premise_admin_without_tenant_sees_reservations(): void
    {
        config(['platform.mode' => 'on_premise']);
        $this->seed(DatabaseSeeder::class);
        $property = \App\Models\Property::query()->firstOrFail();
        $reservation = \App\Models\Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'ADMIN-WITHOUT-TENANT',
            'status' => 'confirmed',
            'check_in' => now()->addDay(),
            'check_out' => now()->addDays(3),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'admin-visible@example.test',
            'total_amount' => 50000,
        ]);
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_admin' => true,
            'is_platform_admin' => false,
            'tenant_id' => null,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.reservations.index'))
            ->assertOk()
            ->assertSee($reservation->reservation_ref);
    }

    public function test_host_has_mobile_dashboard_reservation_and_occupancy_navigation(): void
    {
        $this->seed(DatabaseSeeder::class);
        $host = User::query()->where('email', 'host@afrikappart.test')->firstOrFail();
        $property = $host->establishments()->firstOrFail()->properties()->firstOrFail();
        $arrival = \App\Models\Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'MOBILE-HOST-ARRIVAL',
            'status' => 'confirmed',
            'check_in' => today(),
            'check_out' => today()->addDays(2),
            'adults' => 2,
            'currency' => 'XOF',
            'email' => 'mobile-host-guest@example.test',
            'total_amount' => 100000,
        ]);

        $this->actingAs($host)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('admin-stat-action', false)
            ->assertSee(route('admin.bookings.index', ['movement' => 'arrivals_today']), false)
            ->assertSee('host-today-agenda', false)
            ->assertSee('host-bottom-nav', false);

        $this->get(route('admin.bookings.index'))
            ->assertOk()
            ->assertSee('data-booking-filter-panel', false)
            ->assertSee('booking-mobile-list', false)
            ->assertSee('booking-mobile-card', false)
            ->assertSee($arrival->reservation_ref);

        $this->get(route('admin.bookings.index', ['movement' => 'arrivals_today']))
            ->assertOk()
            ->assertSee($arrival->reservation_ref)
            ->assertSee('booking-active-filters', false);
        $this->get(route('admin.bookings.index', ['view' => 'calendar', 'month' => today()->format('Y-m')]))
            ->assertOk()
            ->assertSee('reservation-mobile-agenda', false)
            ->assertSee('mobile-host-guest@example.test');

        $this->get(route('admin.arrivals.index', ['date' => today()->toDateString()]))
            ->assertOk()
            ->assertSee('occupancy-mobile-list', false)
            ->assertSee('occupancy-mobile-card', false)
            ->assertSee(__('messages.mobile_host.arrival_today'));
    }

    public function test_concierge_dashboard_shows_unconfirmed_arrival_status(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $property = \App\Models\Property::query()->firstOrFail();
        \App\Models\Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'DASHBOARD-UNCONFIRMED',
            'status' => 'unconfirmed',
            'check_in' => now()->addDay(),
            'check_out' => now()->addDays(3),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'dashboard-unconfirmed@example.test',
            'total_amount' => 50000,
        ]);

        $this->actingAs($concierge)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('dashboard-unconfirmed@example.test')
            ->assertSee(__('messages.admin.status_unconfirmed'))
            ->assertSee(__('messages.concierge.attention_title'))
            ->assertSee(__('messages.concierge.attention_unconfirmed'))
            ->assertSee('concierge-metrics', false)
            ->assertSee(__('messages.concierge.metrics_checkins'))
            ->assertSee(__('messages.concierge.shift_handoff'))
            ->assertSee('data-operations-alert-optin', false)
            ->assertSee('data-operations-notification-button', false)
            ->assertSee('/manifest.webmanifest', false);
    }

    public function test_checkin_status_has_an_explicit_label_distinct_from_reservation_confirmation(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();

        app()->setLocale('fr');
        $this->actingAs($concierge)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('Arrivée enregistrée');

        $this->assertSame('Réservation confirmée', __('messages.admin.status_confirmed'));
        $this->assertSame('Check-in confirmé', __('messages.admin.status_checked_in'));
    }

    public function test_concierge_dashboard_prioritizes_guest_names_and_exposes_upcoming_arrivals(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $property = \App\Models\Property::query()->firstOrFail();
        $guest = User::factory()->create([
            'name' => 'Amina Future Guest',
            'role' => 'customer',
            'tenant_id' => null,
        ]);
        $upcoming = \App\Models\Reservation::query()->create([
            'property_id' => $property->id,
            'user_id' => $guest->id,
            'reservation_ref' => 'UPCOMING-CONCIERGE-GUEST',
            'status' => 'confirmed',
            'check_in' => now()->addDays(5),
            'check_out' => now()->addDays(7),
            'adults' => 2,
            'currency' => 'XOF',
            'email' => $guest->email,
            'total_amount' => 50000,
        ]);
        $overdue = \App\Models\Reservation::query()->create([
            'property_id' => $property->id,
            'user_id' => $guest->id,
            'reservation_ref' => 'OVERDUE-CONCIERGE-REF',
            'status' => 'confirmed',
            'check_in' => now()->subDay(),
            'check_out' => now()->addDay(),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => $guest->email,
            'total_amount' => 50000,
        ]);
        \App\Models\Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'OUTSIDE-UPCOMING-WINDOW',
            'status' => 'confirmed',
            'check_in' => now()->addDays(20),
            'check_out' => now()->addDays(22),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'later@example.test',
            'total_amount' => 50000,
        ]);

        $this->actingAs($concierge)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('concierge-upcoming-arrivals', false)
            ->assertSee(__('messages.concierge.upcoming_arrivals'))
            ->assertSee($guest->name)
            ->assertSee($upcoming->reservation_ref)
            ->assertDontSee($overdue->reservation_ref)
            ->assertDontSee('OUTSIDE-UPCOMING-WINDOW');
    }

    public function test_concierge_can_quickly_dismiss_past_reservations(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $property = \App\Models\Property::query()->firstOrFail();
        $base = [
            'property_id' => $property->id,
            'adults' => 1,
            'currency' => 'XOF',
            'total_amount' => 50000,
        ];
        $noShow = \App\Models\Reservation::query()->create($base + [
            'reservation_ref' => 'QUICK-NO-SHOW',
            'status' => 'confirmed',
            'check_in' => now()->subDays(2),
            'check_out' => now()->addDay(),
            'email' => 'quick-no-show@example.test',
        ]);
        $cancelled = \App\Models\Reservation::query()->create($base + [
            'reservation_ref' => 'QUICK-CANCELLED',
            'status' => 'confirmed',
            'check_in' => now()->subDays(3),
            'check_out' => now()->addDay(),
            'email' => 'quick-cancelled@example.test',
        ]);
        $checkout = \App\Models\Reservation::query()->create($base + [
            'reservation_ref' => 'QUICK-CHECKOUT',
            'status' => 'checked_in',
            'check_in' => now()->subDays(4),
            'check_out' => now()->subDay(),
            'arrived_at' => now()->subDays(4),
            'arrived_by' => $concierge->id,
            'email' => 'quick-checkout@example.test',
        ]);

        $this->actingAs($concierge)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(__('messages.concierge.mark_no_show'))
            ->assertSee(__('messages.concierge.mark_cancelled'))
            ->assertSee(__('messages.concierge.mark_checked_out'));

        $this->patch(route('admin.reservations.update-status', $noShow), [
            'status' => 'no_show',
            'return_to' => 'concierge_dashboard',
        ])->assertRedirect(route('admin.dashboard'));
        $this->patch(route('admin.reservations.update-status', $cancelled), [
            'status' => 'cancelled',
            'return_to' => 'concierge_dashboard',
        ])->assertRedirect(route('admin.dashboard'));
        $this->patch(route('admin.reservations.update-status', $checkout), [
            'status' => 'completed',
            'return_to' => 'concierge_dashboard',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertDatabaseHas('reservations', ['id' => $noShow->id, 'status' => 'no_show']);
        $this->assertDatabaseHas('reservations', ['id' => $cancelled->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('reservations', ['id' => $checkout->id, 'status' => 'completed', 'departed_by' => $concierge->id]);
        $this->assertNotNull($checkout->fresh()->departed_at);
    }

    public function test_open_staff_sessions_receive_tenant_scoped_reservation_events(): void
    {
        $this->seed(DatabaseSeeder::class);
        $since = now()->subMinute()->toIso8601String();
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();
        $property = \App\Models\Property::query()->firstOrFail();
        $reservation = \App\Models\Reservation::query()->create([
            'property_id' => $property->id,
            'reservation_ref' => 'LIVE-STAFF-EVENT',
            'status' => 'confirmed',
            'check_in' => now()->addDay(),
            'check_out' => now()->addDays(3),
            'adults' => 2,
            'currency' => 'XOF',
            'email' => 'live-event-guest@example.test',
            'total_amount' => 100000,
        ]);
        \App\Models\ReservationGuest::query()->create(['full_name' => 'Live Event Guest', 'email' => $reservation->email]);

        $foreignTenant = \App\Models\Tenant::query()->create([
            'name' => 'Foreign alerts',
            'slug' => 'foreign-alerts',
            'status' => 'active',
        ]);
        $foreignEstablishment = \App\Models\Establishment::query()->create([
            'tenant_id' => $foreignTenant->id,
            'name' => 'Foreign hotel',
            'slug' => 'foreign-hotel-alerts',
            'is_active' => true,
            'is_published' => true,
        ]);
        $foreignProperty = \App\Models\Property::query()->create([
            'establishment_id' => $foreignEstablishment->id,
            'name' => 'Foreign apartment',
            'slug' => 'foreign-apartment-alerts',
            'property_type' => 'apartment',
            'status' => 'published',
            'is_published' => true,
            'is_active' => true,
            'currency' => 'XOF',
            'nightly_rate_xof' => 10000,
            'minimum_stay' => 1,
            'max_guests' => 2,
            'bedrooms' => 1,
            'bathrooms' => 1,
            'beds' => 1,
        ]);
        $foreign = \App\Models\Reservation::query()->create([
            'property_id' => $foreignProperty->id,
            'reservation_ref' => 'FOREIGN-LIVE-EVENT',
            'status' => 'confirmed',
            'check_in' => now()->addDay(),
            'check_out' => now()->addDays(2),
            'adults' => 1,
            'currency' => 'XOF',
            'email' => 'foreign-live@example.test',
            'total_amount' => 10000,
        ]);
        \App\Models\ReservationIncident::query()->create([
            'reservation_id' => $reservation->id,
            'reported_by' => $concierge->id,
            'category' => 'damage',
            'severity' => 'medium',
            'description' => 'Broken lamp in the living room.',
            'status' => 'open',
        ]);
        $messagingGuest = User::factory()->create(['role' => 'customer', 'name' => 'Live Messaging Guest']);
        $thread = \App\Models\MessageThread::query()->create([
            'customer_id' => $messagingGuest->id,
            'establishment_id' => $property->establishment_id,
        ]);
        $thread->messages()->create([
            'sender_id' => $messagingGuest->id,
            'reservation_id' => $reservation->id,
            'body' => 'What time is check-in?',
        ]);

        foreach (['admin@afrikappart.test', 'host@afrikappart.test'] as $staffEmail) {
            $this->actingAs(User::query()->where('email', $staffEmail)->firstOrFail())
                ->get(route('admin.dashboard'))
                ->assertOk()
                ->assertSee('staff-operations-feed-url', false);
        }
        $this->actingAs($concierge)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('staff-operations-feed-url', false);
        $this->actingAs($concierge)
            ->get(route('admin.operations-feed', ['since' => $since]))
            ->assertOk()
            ->assertJsonFragment(['type' => 'reservation_created', 'url' => route('admin.reservations.show', $reservation)])
            ->assertJsonFragment(['type' => 'incident_created'])
            ->assertJsonFragment(['type' => 'message_received', 'url' => route('admin.messages.show', $thread)])
            ->assertJsonMissing(['url' => route('admin.reservations.show', $foreign)]);

        $this->actingAs(User::factory()->create(['role' => 'customer']))
            ->get(route('admin.operations-feed', ['since' => $since]))
            ->assertForbidden();
    }

    public function test_concierge_can_save_shift_handoff_note(): void
    {
        $this->seed(DatabaseSeeder::class);
        $concierge = User::query()->where('role', 'concierge')->firstOrFail();

        $this->actingAs($concierge)
            ->post(route('admin.shift-handoff.store'), ['note' => 'Apartment 401 keys are at reception.'])
            ->assertRedirect(route('admin.dashboard'));

        $this->assertDatabaseHas('concierge_shift_handoffs', [
            'created_by' => $concierge->id,
            'note' => 'Apartment 401 keys are at reception.',
        ]);
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Apartment 401 keys are at reception.');
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('reservations', 'payment_due_at'));
    }

    public function test_admin_can_create_a_concierge_user(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();

        $this->actingAs($admin)
            ->post('/admin/users', [
                'name' => 'Front Desk',
                'email' => 'concierge@example.com',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'concierge',
                'locale' => 'fr',
            ])
            ->assertRedirect('/admin/users');

        $this->assertDatabaseHas('users', ['email' => 'concierge@example.com', 'role' => 'concierge', 'is_admin' => false]);
    }

    public function test_host_can_manage_establishments_and_properties_but_not_site_configuration(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();
        $host = User::factory()->create(['role' => 'host', 'is_admin' => false, 'tenant_id' => $admin->tenant_id]);

        $this->actingAs($host)->get('/admin')->assertOk();
        $this->actingAs($host)->get(route('admin.bookings.create'))->assertOk();
        $this->actingAs($host)->get(route('admin.establishments.index'))->assertOk();
        $this->actingAs($host)->get(route('admin.properties.index'))->assertOk();
        $this->actingAs($host)->get('/admin/reservations')->assertOk();
        $this->actingAs($host)->get(route('admin.preferences'))->assertOk();

        $this->actingAs($host)->get(route('admin.users.index'))->assertForbidden();
        $this->actingAs($host)->get(route('admin.settings'))->assertForbidden();
        $this->actingAs($host)->get(route('admin.amenities.index'))->assertForbidden();
        $this->actingAs($host)->get(route('admin.reviews'))->assertForbidden();

        $this->actingAs($host)->get('/admin')
            ->assertSee('href="' . route('admin.establishments.index') . '"', false)
            ->assertSee('href="' . route('admin.properties.index') . '"', false)
            ->assertDontSee('href="' . route('admin.users.index') . '"', false)
            ->assertDontSee('href="' . route('admin.settings') . '"', false);
    }

    public function test_admin_can_create_a_host_user(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();

        $this->actingAs($admin)
            ->post('/admin/users', [
                'name' => 'Property Host',
                'email' => 'host@example.com',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'host',
                'locale' => 'fr',
            ])
            ->assertRedirect('/admin/users');

        $createdHost = User::where('email', 'host@example.com')->firstOrFail();
        $this->assertSame('host', $createdHost->role);
        $this->assertFalse($createdHost->is_admin);
        $this->assertNotNull($createdHost->email_verified_at);
        $this->assertDatabaseHas('email_outbox', ['recipient_email' => 'host@example.com', 'template' => 'staff_account_invitation']);
    }

    public function test_admin_category_edit_redirects_back_to_category_list_and_shows_manage_equipment_action(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();

        $this->actingAs($admin);

        $category = \App\Models\AmenityCategory::query()->create([
            'tenant_id' => $admin->tenant_id,
            'slug' => 'bathroom',
            'name_en' => 'Bathroom',
            'name_fr' => 'Salle de bain',
            'sort_order' => 10,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.amenities.categories.edit', $category))
            ->assertOk()
            ->assertSee(route('admin.amenities.index'))
            ->assertSee(route('admin.amenities.categories.show', $category));

        $this->actingAs($admin)
            ->put(route('admin.amenities.categories.update', $category), [
                'name_en' => 'Bathroom updated',
                'name_fr' => 'Salle de bain mise à jour',
            ])
            ->assertRedirect(route('admin.amenities.index'));

        $this->assertDatabaseHas('amenity_categories', ['id' => $category->id, 'name_en' => 'Bathroom updated']);
    }

    public function test_duplicate_amenity_category_name_is_rejected_without_a_server_error(): void
    {
        $this->seed(DatabaseSeeder::class);
        $seededAdmin = User::where('email', 'admin@afrikappart.test')->firstOrFail();
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_admin' => true,
            'is_platform_admin' => false,
            'tenant_id' => $seededAdmin->tenant_id,
        ]);
        \App\Models\AmenityCategory::query()->create([
            'tenant_id' => $admin->tenant_id,
            'name_en' => 'Wellness',
            'name_fr' => 'Bien-être',
            'slug' => 'wellness',
            'sort_order' => 10,
        ]);
        $categoryCount = \App\Models\AmenityCategory::withoutGlobalScopes()->count();

        $this->actingAs($admin)
            ->from(route('admin.amenities.categories.create'))
            ->post(route('admin.amenities.categories.store'), [
                'name_en' => 'Wellness',
                'name_fr' => 'Bien-être',
            ])
            ->assertRedirect(route('admin.amenities.categories.create'))
            ->assertSessionHasErrors('slug');

        $this->assertSame($categoryCount, \App\Models\AmenityCategory::withoutGlobalScopes()->count());
    }

    public function test_host_is_scoped_to_their_assigned_establishment_only(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();
        $assigned = \App\Models\Establishment::query()->firstOrFail();
        $properties = \App\Models\Property::query()->where('establishment_id', $assigned->id)->orderBy('id')->take(2)->get();
        $this->assertGreaterThanOrEqual(2, $properties->count(), 'Sample data must seed at least two properties.');
        $ownProperty = $properties->first();
        $otherProperty = $properties->last();

        $other = \App\Models\Establishment::create([
            'tenant_id' => $assigned->tenant_id,
            'name' => 'Second Establishment',
            'slug' => 'second-establishment',
            'country_code' => 'BJ',
            'currency' => 'XOF',
        ]);
        $otherProperty->update(['establishment_id' => $other->id]);

        $host = User::factory()->create(['role' => 'host', 'is_admin' => false, 'tenant_id' => $admin->tenant_id]);
        $host->establishments()->sync([$assigned->id]);

        // Assigned establishment/property: allowed.
        $this->actingAs($host)->get(route('admin.establishments.edit', $assigned))->assertOk();
        $this->actingAs($host)->get(route('admin.properties.edit', $ownProperty))->assertOk();

        // Unassigned establishment/property: forbidden.
        $this->actingAs($host)->get(route('admin.establishments.edit', $other))->assertForbidden();
        $this->actingAs($host)->get(route('admin.properties.edit', $otherProperty))->assertForbidden();

        // Establishment/property lists only show the host's own establishment.
        $this->actingAs($host)->get(route('admin.establishments.index'))
            ->assertSee($assigned->name)
            ->assertDontSee($other->name);

        // Hosts cannot create new establishments; only assigned ones.
        $this->actingAs($host)->get(route('admin.establishments.create'))->assertForbidden();
        $this->actingAs($host)->post(route('admin.establishments.store'), ['name' => 'New Place'])->assertForbidden();
    }

    public function test_host_can_assign_and_remove_additional_hosts_on_their_own_establishment(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();
        $assigned = \App\Models\Establishment::query()->firstOrFail();
        $other = \App\Models\Establishment::create([
            'tenant_id' => $assigned->tenant_id,
            'name' => 'Second Establishment',
            'slug' => 'second-establishment-hosts',
            'country_code' => 'BJ',
            'currency' => 'XOF',
        ]);

        $host = User::factory()->create(['role' => 'host', 'is_admin' => false, 'tenant_id' => $admin->tenant_id]);
        $host->establishments()->sync([$assigned->id]);

        $this->actingAs($host)
            ->post(route('admin.establishments.hosts.store', $assigned), [
                'name' => 'Co-Host',
                'email' => 'co-host@example.com',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
            ])
            ->assertRedirect(route('admin.establishments.edit', $assigned) . '#hosts');

        $coHost = User::where('email', 'co-host@example.com')->firstOrFail();
        $this->assertSame('host', $coHost->role);
        $this->assertNotNull($coHost->email_verified_at);
        $this->assertDatabaseHas('email_outbox', ['recipient_email' => 'co-host@example.com', 'template' => 'staff_account_invitation']);
        $this->assertTrue($coHost->establishments()->whereKey($assigned->id)->exists());

        // The newly added co-host can now manage the same establishment.
        $this->actingAs($coHost)->get(route('admin.establishments.edit', $assigned))->assertOk();

        // A host cannot add a co-host to an establishment they don't manage.
        $this->actingAs($host)
            ->post(route('admin.establishments.hosts.store', $other), [
                'name' => 'Intruder',
                'email' => 'intruder@example.com',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
            ])
            ->assertForbidden();

        $this->actingAs($host)
            ->delete(route('admin.establishments.hosts.destroy', [$assigned, $coHost]))
            ->assertRedirect(route('admin.establishments.edit', $assigned) . '#hosts');

        $this->assertFalse($coHost->establishments()->whereKey($assigned->id)->exists());
    }

    public function test_host_reservations_and_messages_are_restricted_to_their_establishments(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('email', 'admin@afrikappart.test')->firstOrFail();
        $assigned = \App\Models\Establishment::query()->firstOrFail();
        $properties = \App\Models\Property::query()->where('establishment_id', $assigned->id)->orderBy('id')->take(2)->get();
        $ownProperty = $properties->first();
        $otherProperty = $properties->last();

        $other = \App\Models\Establishment::create([
            'tenant_id' => $assigned->tenant_id,
            'name' => 'Second Establishment',
            'slug' => 'second-establishment-reservations',
            'country_code' => 'BJ',
            'currency' => 'XOF',
        ]);
        $otherProperty->update(['establishment_id' => $other->id]);

        $host = User::factory()->create(['role' => 'host', 'is_admin' => false, 'tenant_id' => $admin->tenant_id]);
        $host->establishments()->sync([$assigned->id]);

        $ownReservation = \App\Models\Reservation::query()->create([
            'property_id' => $ownProperty->id,
            'reservation_ref' => 'OWN-REF-1',
            'status' => 'confirmed',
            'check_in' => '2026-10-01',
            'check_out' => '2026-10-03',
            'email' => 'own-guest@example.com',
        ]);
        $otherReservation = \App\Models\Reservation::query()->create([
            'property_id' => $otherProperty->id,
            'reservation_ref' => 'OTHER-REF-1',
            'status' => 'confirmed',
            'check_in' => '2026-10-01',
            'check_out' => '2026-10-03',
            'email' => 'other-guest@example.com',
        ]);

        $this->actingAs($host)->get(route('admin.reservations.index'))
            ->assertSee('own-guest@example.com')
            ->assertDontSee('other-guest@example.com');

        $this->actingAs($host)->get(route('admin.reservations.show', $ownReservation))->assertOk();
        $this->actingAs($host)->get(route('admin.reservations.show', $otherReservation))->assertForbidden();

        $customer = User::factory()->create(['role' => 'customer']);
        $ownThread = \App\Models\MessageThread::create(['customer_id' => $customer->id, 'establishment_id' => $assigned->id]);
        $otherThread = \App\Models\MessageThread::create(['customer_id' => $customer->id, 'establishment_id' => $other->id]);

        $this->actingAs($host)->get(route('admin.messages.index'))
            ->assertSee(route('admin.messages.show', $ownThread), false)
            ->assertDontSee(route('admin.messages.show', $otherThread), false);

        $this->actingAs($host)->get(route('admin.messages.show', $ownThread))->assertOk();
        $this->actingAs($host)->get(route('admin.messages.show', $otherThread))->assertForbidden();
    }
}
