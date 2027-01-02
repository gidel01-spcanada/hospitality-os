<?php

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\Establishment;
use App\Models\Reservation;
use App\Models\SiteReview;
use App\Models\User;
use App\Models\MessageThread;
use App\Models\CleaningVisit;
use App\Support\BrandSettings;
use App\Support\CurrentTenant;
use App\Services\ReportingService;
use App\Services\AccountInvitationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Carbon\CarbonImmutable;

class AdminController extends Controller
{
    public function index(ReportingService $reporting): View
    {
        $user = auth()->user();
        $displayCurrency = request()->validate([
            'display_currency' => ['nullable', 'in:local,international'],
        ])['display_currency'] ?? 'local';
        if ($user?->isConciergeMode()) {
            $displayCurrency = 'local';
        }

        abort_unless($user && $user->canManageReservations(), 403, 'Admin access required.');

        // Property, Reservation, and User have no tenant_id of their own, so they're
        // filtered here through their establishment (or directly, for users).
        $tenantId = app(CurrentTenant::class)->id();
        if ($user->isConciergeMode()) {
            $today = CarbonImmutable::now()->startOfDay();
            $stats = [];
            $operationalReservations = Reservation::query()
                ->with(['property.establishment', 'guest', 'user'])
                ->when($tenantId, fn ($query) => $query->whereHas('property.establishment', fn ($q) => $q->where('tenant_id', $tenantId)))
                ->whereNotIn('status', ['cancelled', 'no_show'])
                ->where(function ($query) use ($today): void {
                    $query->whereDate('check_in', '<=', $today->addDay()->toDateString())
                        ->orWhereDate('check_out', '<=', $today->toDateString());
                })
                ->orderBy('check_in')
                ->get();
            $deferredPaymentReservations = Reservation::query()
                ->whereNotNull('payment_due_at')
                ->when($tenantId, fn ($query) => $query->whereHas('property.establishment', fn ($q) => $q->where('tenant_id', $tenantId)))
                ->with(['property', 'guest'])
                ->get();
            $todayArrivals = $operationalReservations
                ->filter(fn (Reservation $reservation) => $reservation->check_in->isSameDay($today) && ! $reservation->arrived_at);
            $tomorrowArrivals = $operationalReservations
                ->filter(fn (Reservation $reservation) => $reservation->check_in->isSameDay($today->addDay()) && ! $reservation->arrived_at);
            $todayDepartures = $operationalReservations
                ->filter(fn (Reservation $reservation) => $reservation->check_out->isSameDay($today) && $reservation->arrived_at && ! $reservation->departed_at);
            $inHouse = $operationalReservations
                ->filter(fn (Reservation $reservation) => $reservation->arrived_at && ! $reservation->departed_at);
            $upcomingArrivals = Reservation::query()
                ->with(['property.establishment', 'guest', 'user'])
                ->when($tenantId, fn ($query) => $query->whereHas('property.establishment', fn ($q) => $q->where('tenant_id', $tenantId)))
                ->whereNotIn('status', ['cancelled', 'no_show'])
                ->whereNull('arrived_at')
                ->when($user->isConcierge(), fn ($query) => $query
                    ->where(fn ($own) => $own->whereNull('user_id')->orWhere('user_id', '!=', $user->id))
                    ->where(fn ($own) => $own->whereNull('email')->orWhereRaw('LOWER(email) != ?', [strtolower($user->email)])))
                ->whereDate('check_in', '>=', $today->toDateString())
                ->whereDate('check_in', '<=', $today->addDays(14)->toDateString())
                ->orderBy('check_in')
                ->take(8)
                ->get();
            $messageThreads = MessageThread::query()
                ->whereIn('customer_id', $operationalReservations->pluck('user_id')->filter()->unique())
                ->whereIn('establishment_id', $operationalReservations->pluck('property.establishment_id')->filter()->unique())
                ->get()
                ->keyBy(fn (MessageThread $thread) => $thread->customer_id . ':' . $thread->establishment_id);
            $todayCleaningVisits = CleaningVisit::query()
                ->when($tenantId, fn ($query) => $query->whereHas('property.establishment', fn ($establishment) => $establishment->where('tenant_id', $tenantId)))
                ->whereDate('scheduled_at', $today->toDateString())
                ->where('status', '!=', 'cancelled')
                ->with('property')
                ->orderBy('scheduled_at')
                ->get();
            $attentionItems = collect();
            foreach ($operationalReservations as $reservation) {
                if ($reservation->status === 'unconfirmed') {
                    $attentionItems->push([
                        'priority' => 1,
                        'type' => 'unconfirmed',
                        'title' => __('messages.concierge.attention_unconfirmed'),
                        'detail' => $reservation->property?->name . ' · ' . ($reservation->guest?->full_name ?: $reservation->email),
                        'url' => route('admin.reservations.show', $reservation),
                    ]);
                }
                if ($reservation->check_in->lt($today) && ! $reservation->arrived_at) {
                    $attentionItems->push([
                        'priority' => 1,
                        'type' => 'checkin',
                        'title' => __('messages.concierge.attention_checkin_overdue'),
                        'detail' => $reservation->property?->name . ' · ' . ($reservation->guest?->full_name ?: $reservation->user?->name ?: $reservation->email ?: $reservation->reservation_ref),
                        'url' => route('admin.reservations.handover', [$reservation, 'check-in']),
                        'reservation' => $reservation,
                    ]);
                }
                if ($reservation->check_out->lt($today) && $reservation->arrived_at && ! $reservation->departed_at) {
                    $attentionItems->push([
                        'priority' => 1,
                        'type' => 'checkout',
                        'title' => __('messages.concierge.attention_checkout_overdue'),
                        'detail' => $reservation->property?->name . ' · ' . ($reservation->guest?->full_name ?: $reservation->user?->name ?: $reservation->email ?: $reservation->reservation_ref),
                        'url' => route('admin.reservations.handover', [$reservation, 'check-out']),
                        'reservation' => $reservation,
                    ]);
                }
            }
            foreach ($todayCleaningVisits->where('scheduled_at', '<', now()) as $visit) {
                if ($visit->status === 'scheduled') {
                    $attentionItems->push([
                        'priority' => 2,
                        'type' => 'cleaning',
                        'title' => __('messages.concierge.attention_cleaning_overdue'),
                        'detail' => $visit->property?->name . ' · ' . $visit->assignee_name,
                        'url' => route('admin.cleaning.index', ['date' => today()->toDateString(), 'mode' => 'week']),
                    ]);
                }
            }
            foreach ($deferredPaymentReservations as $reservation) {
                $attentionItems->push([
                    'priority' => $reservation->payment_due_at->isPast() ? 1 : 2,
                    'type' => 'payment',
                    'title' => $reservation->payment_due_at->isPast()
                        ? __('messages.concierge.payment_collection_overdue')
                        : __('messages.concierge.payment_collection_due', ['date' => $reservation->payment_due_at->translatedFormat('d M')]),
                    'detail' => $reservation->property?->name . ' · ' . ($reservation->guest?->full_name ?: $reservation->email),
                    'url' => route('admin.reservations.show', $reservation) . '#reservation-deferred-payment',
                ]);
            }
            foreach (Reservation::query()
                ->when($tenantId, fn ($query) => $query->whereHas('property.establishment', fn ($establishment) => $establishment->where('tenant_id', $tenantId)))
                ->whereHas('incidents', fn ($query) => $query->where('status', 'open'))
                ->with(['property', 'incidents' => fn ($query) => $query->where('status', 'open')->latest()])
                ->get() as $reservation) {
                $incident = $reservation->incidents->first();
                $attentionItems->push([
                    'priority' => in_array($incident?->severity, ['high', 'urgent'], true) ? 1 : 2,
                    'type' => 'incident',
                    'title' => __('messages.incidents.open_attention', ['severity' => __('messages.incidents.severity_' . $incident?->severity)]),
                    'detail' => $reservation->property?->name . ' · ' . \Illuminate\Support\Str::limit($incident?->description, 80),
                    'url' => route('admin.reservations.show', $reservation) . '#reservation-incidents',
                ]);
            }
            $attentionItems = $attentionItems->sortBy('priority')->take(6)->values();
            $operationsMetrics = \App\Support\ConciergeDailyMetrics::make($operationalReservations, $todayCleaningVisits, $today, $tenantId);
            $latestHandoff = \App\Models\ConciergeShiftHandoff::query()
                ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))
                ->latest()
                ->first();
            $shiftSummary = \App\Support\ConciergeShiftSummary::make(
                $operationsMetrics,
                $attentionItems,
                $today->translatedFormat('l d M Y'),
                $latestHandoff?->note,
            );
            request()->attributes->set('concierge_attention_count', $attentionItems->count());

            return view('admin.dashboard', compact(
                'user',
                'stats',
                'upcomingArrivals',
                'displayCurrency',
                'todayArrivals',
                'tomorrowArrivals',
                'todayDepartures',
                'inHouse',
                'messageThreads',
                'todayCleaningVisits',
                'attentionItems',
                'operationsMetrics',
                'deferredPaymentReservations',
                'latestHandoff',
                'shiftSummary',
            ));
        }

        $ownedByTenant = fn ($query) => $query->whereHas('establishment', fn ($q) => $q->where('tenant_id', $tenantId));
        $dashboardProperties = Property::query()
            ->when($tenantId, $ownedByTenant)
            ->when($user->isHost(), fn ($query) => $query->whereIn('establishment_id', $user->establishments()->pluck('establishments.id')))
            ->with('establishment')
            ->get();
        $today = CarbonImmutable::now()->startOfDay();
        $currentMonthStart = $today->startOfMonth();
        $currentMonthEnd = $today->endOfMonth();
        $currentYearStart = $today->startOfYear();
        $currentYearEnd = $today->endOfYear();
        $previousYearStart = $currentYearStart->subYear();
        $previousYearEnd = $previousYearStart->endOfYear();
        $nextMonthStart = $currentMonthStart->addMonth();
        $nextMonthEnd = $nextMonthStart->endOfMonth();
        $scopedReservations = Reservation::query()
            ->when($tenantId, fn ($query) => $query->whereHas(
                'property.establishment',
                fn ($q) => $q->where('tenant_id', $tenantId),
            ))
            ->when($user->isHost(), fn ($query) => $query->whereHas(
                'property',
                fn ($q) => $q->whereIn('establishment_id', $user->establishments()->pluck('establishments.id')),
            ));

        $stats = [
            'establishments' => $user->isHost()
                ? $user->establishments()->count()
                : Establishment::query()->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))->count(),
            'properties' => $dashboardProperties->count(),
            'bookings' => (clone $scopedReservations)->count(),
            'active_bookings' => (clone $scopedReservations)
                ->whereNotIn('status', ['cancelled', 'no_show', 'completed'])
                ->count(),
            'current_month_revenue' => $reporting->bookedRevenue($dashboardProperties, $currentMonthStart, $currentMonthEnd, $displayCurrency),
            'current_year_revenue' => $reporting->bookedRevenue($dashboardProperties, $currentYearStart, $currentYearEnd, $displayCurrency),
            'last_year_revenue' => $reporting->bookedRevenue($dashboardProperties, $previousYearStart, $previousYearEnd, $displayCurrency),
            'next_month_bookings' => (clone $scopedReservations)
                ->whereNotIn('status', ['cancelled', 'no_show', 'completed'])
                ->whereDate('check_in', '>=', $nextMonthStart->toDateString())
                ->whereDate('check_in', '<=', $nextMonthEnd->toDateString())
                ->count(),
            'active_users' => User::query()->when($tenantId, fn ($query) => $query->where(fn ($users) => $users->where('tenant_id', $tenantId)->orWhereNull('tenant_id')))->count(),
            'pending' => (clone $scopedReservations)
                ->whereIn('status', ['pending', 'pending_payment'])
                ->count(),
            'arrivals_today' => (clone $scopedReservations)
                ->whereDate('check_in', $today->toDateString())
                ->whereNull('arrived_at')
                ->whereNotIn('status', ['cancelled', 'no_show', 'completed'])
                ->count(),
            'departures_today' => (clone $scopedReservations)
                ->whereDate('check_out', $today->toDateString())
                ->whereNull('departed_at')
                ->whereIn('status', ['confirmed', 'checked_in', 'completed'])
                ->count(),
            'in_house' => (clone $scopedReservations)
                ->where('status', 'checked_in')
                ->whereNull('departed_at')
                ->count(),
            'awaiting_confirmation' => (clone $scopedReservations)
                ->whereIn('status', ['unconfirmed', 'pending'])
                ->count(),
            'payments_attention' => (clone $scopedReservations)
                ->where(function ($query) {
                    $query->whereIn('status', ['pending_payment', 'pending_validation', 'payment_failed'])
                        ->orWhere(fn ($due) => $due->whereNotNull('payment_due_at')->whereDate('payment_due_at', '<=', today()->toDateString()));
                })
                ->count(),
        ];

        $upcomingArrivals = Reservation::query()
            ->with(['property', 'guest'])
            ->when($tenantId, fn ($query) => $query->whereHas('property.establishment', fn ($q) => $q->where('tenant_id', $tenantId)))
            ->when($user->isHost(), fn ($query) => $query->whereHas('property', fn ($q) => $q->whereIn('establishment_id', $user->establishments()->pluck('establishments.id'))))
            ->whereIn('status', ['unconfirmed', 'confirmed', 'checked_in'])
            ->whereDate('check_in', '>=', $today->toDateString())
            ->whereDate('check_in', '<=', $today->copy()->addDays(7)->toDateString())
            ->orderBy('check_in')
            ->limit(8)
            ->get();

        return view('admin.dashboard', compact('user', 'stats', 'upcomingArrivals', 'displayCurrency'));
    }

    public function toggleConciergeMode(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user?->isConcierge() || $user?->isEstablishmentManager(), 403);

        if ($user->isConcierge()) {
            return redirect()->route('admin.dashboard');
        }

        $request->session()->put('concierge_mode', ! (bool) $request->session()->get('concierge_mode', false));

        return redirect()->route('admin.dashboard');
    }

    public function storeShiftHandoff(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user?->canManageReservations(), 403);
        $validated = $request->validate(['note' => ['required', 'string', 'max:3000']]);
        $tenantId = app(CurrentTenant::class)->id()
            ?? ($user->isConciergeMode() ? \App\Models\Tenant::query()->where('status', 'active')->value('id') : null);
        abort_unless($tenantId, 422);
        \App\Models\ConciergeShiftHandoff::query()->create([
            'tenant_id' => $tenantId,
            'created_by' => $user->id,
            'shift_date' => today(),
            'note' => trim($validated['note']),
        ]);

        return redirect()->route('admin.dashboard')->with('status', __('messages.concierge.shift_saved'));
    }

    public function settings(): View
    {
        $user = auth()->user();

        abort_unless($user && $user->isAdmin(), 403, 'Admin access required.');

        $brand = BrandSettings::all();

        return view('admin.settings', compact('user', 'brand'));
    }

    public function users(Request $request): View
    {
        $tenantId = app(CurrentTenant::class)->id();
        $user = $request->user();

        $users = User::query()
            // Staff belong to one tenant; customers (tenant_id null) are shared platform users.
            ->when($tenantId && ! ($user?->isPlatformAdmin() ?? false), fn ($query) => $query->where(function ($query) use ($tenantId): void {
                $query->where('tenant_id', $tenantId)->orWhereNull('tenant_id');
            }))
            ->when($request->filled('search'), function ($query) use ($request): void {
                $search = '%' . $request->string('search')->trim() . '%';
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', $search)
                        ->orWhere('email', 'like', $search)
                        ->orWhere('role', 'like', $search);
                });
            })
            ->when($request->filled('role'), fn ($query) => $query->where('role', $request->string('role')->toString()))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return view('admin.users.index', compact('users'));
    }

    public function editUser(User $managedUser): View
    {
        $user = auth()->user();
        $this->authorizeManagedUser($managedUser);

        return view('admin.users.edit', [
            'managedUser' => $managedUser,
            'establishments' => Establishment::query()
                ->when($user && ! $user->isPlatformAdmin() && $user->tenant_id, fn ($query) => $query->where('tenant_id', $user->tenant_id))
                ->orderBy('name')->get(),
            'assignedEstablishmentIds' => $managedUser->exists ? $managedUser->establishments()->pluck('establishments.id')->all() : [],
        ]);
    }

    public function createUser(): View
    {
        $user = auth()->user();

        return view('admin.users.edit', [
            'managedUser' => new User(['role' => 'customer', 'locale' => 'fr']),
            'establishments' => Establishment::query()
                ->when($user && ! $user->isPlatformAdmin() && $user->tenant_id, fn ($query) => $query->where('tenant_id', $user->tenant_id))
                ->orderBy('name')->get(),
            'assignedEstablishmentIds' => [],
        ]);
    }

    public function storeUser(Request $request, AccountInvitationService $invitations): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'role' => ['required', 'in:customer,admin,concierge,host'],
            'locale' => ['required', 'in:fr,en'],
            'email_booking_updates' => ['nullable', 'boolean'],
            'email_message_updates' => ['nullable', 'boolean'],
            'email_operations_reminders' => ['nullable', 'boolean'],
            'email_marketing' => ['nullable', 'boolean'],
            'email_newsletter' => ['nullable', 'boolean'],
            'email_verified' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'establishments' => ['nullable', 'array'],
            'establishments.*' => [
                'integer',
                Rule::exists('establishments', 'id')->where(fn ($query) => $query->where('tenant_id', auth()->user()?->tenant_id)),
            ],
        ]);

        $managedUser = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'role' => $validated['role'],
            'is_admin' => $validated['role'] === 'admin',
            // Customers are shared platform users; only staff belong to the creating admin's tenant.
            'tenant_id' => $validated['role'] !== 'customer' ? app(CurrentTenant::class)->id() : null,
            'locale' => $validated['locale'],
            'email_booking_updates' => $request->boolean('email_booking_updates'),
            'email_message_updates' => $request->boolean('email_message_updates'),
            'email_operations_reminders' => $request->boolean('email_operations_reminders'),
            'email_marketing' => $request->boolean('email_marketing'),
            'email_newsletter' => $request->boolean('email_newsletter'),
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
        ]);
        $managedUser->forceFill(['email_verified_at' => now()])->save();

        if ($validated['role'] === 'host') {
            $managedUser->establishments()->sync($validated['establishments'] ?? []);
        }

        $invitations->send($managedUser);

        return redirect()->route('admin.users.index')->with('status', __('messages.flash.user_created_invitation_sent'));
    }

    public function updateUser(Request $request, User $managedUser): RedirectResponse
    {
        $this->authorizeManagedUser($managedUser);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,' . $managedUser->id],
            'role' => ['required', 'in:customer,admin,concierge,host'],
            'locale' => ['required', 'in:fr,en'],
            'email_booking_updates' => ['nullable', 'boolean'],
            'email_message_updates' => ['nullable', 'boolean'],
            'email_operations_reminders' => ['nullable', 'boolean'],
            'email_marketing' => ['nullable', 'boolean'],
            'email_newsletter' => ['nullable', 'boolean'],
            'email_verified' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'establishments' => ['nullable', 'array'],
            'establishments.*' => [
                'integer',
                Rule::exists('establishments', 'id')->where(fn ($query) => $query->where('tenant_id', auth()->user()?->tenant_id)),
            ],
        ]);

        if ($managedUser->is($request->user()) && $validated['role'] !== 'admin') {
            return back()->withErrors(['role' => __('messages.errors.self_admin_access')]);
        }

        $isActive = $request->has('is_active') ? $request->boolean('is_active') : $managedUser->is_active;

        if ($managedUser->is($request->user()) && ! $isActive) {
            return back()->withErrors(['is_active' => __('messages.errors.self_deactivation')]);
        }

        $managedUser->forceFill([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
            'is_admin' => $validated['role'] === 'admin',
            // Customers are shared platform users; promoting one to staff assigns it to this tenant.
            'tenant_id' => $validated['role'] !== 'customer' ? ($managedUser->tenant_id ?? app(CurrentTenant::class)->id()) : null,
            'locale' => $validated['locale'],
            'email_booking_updates' => $request->boolean('email_booking_updates'),
            'email_message_updates' => $request->boolean('email_message_updates'),
            'email_operations_reminders' => $request->boolean('email_operations_reminders'),
            'email_marketing' => $request->boolean('email_marketing'),
            'email_newsletter' => $request->boolean('email_newsletter'),
            'email_verified_at' => $request->boolean('email_verified') ? ($managedUser->email_verified_at ?? now()) : null,
            'is_active' => $isActive,
        ])->save();

        $managedUser->establishments()->sync($validated['role'] === 'host' ? ($validated['establishments'] ?? []) : []);

        return redirect()->route('admin.users.index')->with('status', __('messages.flash.user_updated'));
    }

    public function deleteUser(User $managedUser): RedirectResponse
    {
        $this->authorizeManagedUser($managedUser);
        abort_if($managedUser->is(auth()->user()), 422, __('messages.errors.self_deactivation'));

        DB::transaction(function () use ($managedUser): void {
            // Preserve reservation/payment/audit history; remove account-owned data and pivots.
            DB::table('password_reset_tokens')->where('email', $managedUser->email)->delete();
            DB::table('mobile_access_tokens')->where('user_id', $managedUser->id)->delete();
            DB::table('property_favorites')->where('user_id', $managedUser->id)->delete();
            DB::table('establishment_host')->where('user_id', $managedUser->id)->delete();
            DB::table('audit_logs')->where('user_id', $managedUser->id)->update(['user_id' => null]);
            DB::table('reservations')->where('user_id', $managedUser->id)->update(['user_id' => null]);
            DB::table('cleaning_visits')->where('created_by', $managedUser->id)->update(['created_by' => null]);
            DB::table('cleaning_schedule_shares')->where('created_by', $managedUser->id)->update(['created_by' => null]);
            $managedUser->delete();
        });

        return redirect()->route('admin.users.index')->with('success', __('messages.flash.user_deleted_cascade'));
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $user = auth()->user();

        abort_unless($user && $user->isAdmin(), 403, 'Admin access required.');

        $rules = [
            'site_name' => ['required', 'string', 'max:255'],
            'site_icon' => ['required', 'string', 'max:3'],
            'site_favicon_url' => ['nullable', 'url', 'max:2048'],
            'clear_site_favicon' => ['nullable', 'boolean'],
            'site_icon_only' => ['nullable', 'boolean'],
            'site_tagline' => ['nullable', 'string', 'max:255'],
            'footer_copyright' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['required', 'email', 'max:255'],
            'support_phone' => ['nullable', 'string', 'max:255'],
            'social_facebook_url' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'social_instagram_url' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'social_tiktok_url' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'social_youtube_url' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'social_x_url' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'social_linkedin_url' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'social_whatsapp_url' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'default_locale' => ['required', 'in:fr,en'],
            'secondary_locale' => ['required', 'in:fr,en'],
            'review_source_booking_url' => ['nullable', 'url', 'max:2048'],
            'review_source_google_url' => ['nullable', 'url', 'max:2048'],
            'email_sender_name' => ['nullable', 'string', 'max:255'],
            'email_sender_email' => ['nullable', 'email', 'max:255'],
            'guest_account_setup_subject' => ['nullable', 'string', 'max:255'],
            'guest_account_setup_message' => ['nullable', 'string'],
            'customer_confirmation_subject' => ['nullable', 'string', 'max:255'],
            'customer_confirmation_message' => ['nullable', 'string'],
            'pre_arrival_subject' => ['nullable', 'string', 'max:255'],
            'pre_arrival_message' => ['nullable', 'string'],
            'post_stay_subject' => ['nullable', 'string', 'max:255'],
            'post_stay_message' => ['nullable', 'string'],
        ];

        $rules['customer_theme'] = config('platform.mode') === 'on_premise'
            ? ['required', 'in:emerald-gold,ocean-coral,terracotta-teal,sunrise-ink']
            : ['nullable', 'in:emerald-gold,ocean-coral,terracotta-teal,sunrise-ink'];

        $rules['homepage_background_image'] = ['nullable', 'url', 'max:2048'];
        $rules['restore_homepage_background_image'] = ['nullable', 'boolean'];

        if ($request->boolean('restore_homepage_background_image')) {
            unset($rules['homepage_background_image']);
        }

        $validated = $request->validate($rules);

        $clearSiteFavicon = $request->boolean('clear_site_favicon');
        unset($validated['clear_site_favicon']);
        $validated['site_icon_only'] = $request->boolean('site_icon_only') ? '1' : '0';

        $restoreHomepageBackground = $request->boolean('restore_homepage_background_image');
        unset($validated['restore_homepage_background_image']);

        BrandSettings::set($validated);
        foreach (['facebook', 'instagram', 'tiktok', 'youtube', 'x', 'linkedin', 'whatsapp'] as $network) {
            $key = 'social_' . $network . '_url';
            if (blank($validated[$key] ?? null)) {
                BrandSettings::forget($key);
            }
        }
        if ($clearSiteFavicon) {
            BrandSettings::forget('site_favicon_url');
        }
        if ($restoreHomepageBackground) {
            BrandSettings::forget('homepage_background_image');
        }
        config()->set('app.name', $validated['site_name']);

        return redirect()->route('admin.settings')->with('status', __('messages.flash.settings_saved'));
    }

    public function reviews(): View
    {
        $user = auth()->user();

        abort_unless($user && $user->isAdmin(), 403, 'Admin access required.');

        $filters = request()->validate([
            'property' => ['nullable', 'integer', 'exists:properties,id'],
            'source' => ['nullable', 'in:booking,google,airbnb,website'],
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);
        $reviews = SiteReview::query()
            ->when(! $user->isPlatformAdmin(), fn ($query) => $query->where('tenant_id', $user->tenant_id))
            ->with(['property', 'establishment'])
            ->when($filters['property'] ?? null, fn ($query, $property) => $query->where('property_id', $property))
            ->when($filters['source'] ?? null, fn ($query, $source) => $query->where('source', $source))
            ->when($filters['rating'] ?? null, fn ($query, $rating) => $query->where('rating', $rating))
            ->when($filters['date_from'] ?? null, fn ($query, $date) => $query->whereDate('reviewed_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, $date) => $query->whereDate('reviewed_at', '<=', $date))
            ->orderByDesc('reviewed_at')->get();
        $properties = Property::query()
            ->when(! $user->isPlatformAdmin(), fn ($query) => $query->whereHas(
                'establishment',
                fn ($establishments) => $establishments->where('tenant_id', $user->tenant_id),
            ))
            ->with('establishment')->orderBy('name')->get();
        $brand = BrandSettings::all();

        return view('admin.reviews', compact('user', 'reviews', 'properties', 'brand', 'filters'));
    }

    public function storeReview(Request $request): RedirectResponse
    {
        $user = auth()->user();

        abort_unless($user && $user->isAdmin(), 403, 'Admin access required.');

        $validated = $request->validate([
            'source' => ['required', 'in:booking,google,airbnb'],
            'reviewer_name' => ['required', 'string', 'max:255'],
            'property_id' => ['nullable', 'integer', 'exists:properties,id'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'review_text' => ['nullable', 'string', 'max:2000'],
            'source_url' => ['nullable', 'url', 'max:2048'],
            'reviewed_at' => ['nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        SiteReview::query()->create([
            'property_id' => $this->adminReviewProperty($validated['property_id'] ?? null),
            'source' => $validated['source'],
            'reviewer_name' => $validated['reviewer_name'],
            'rating' => $validated['rating'],
            'review_text' => $validated['review_text'] ?? null,
            'source_url' => $validated['source_url'] ?? null,
            'reviewed_at' => $validated['reviewed_at'] ?? now(),
            'is_active' => $request->boolean('is_active', true),
        ]);

        return redirect()->route('admin.reviews')->with('status', __('messages.flash.review_saved'));
    }

    public function updateReview(Request $request, SiteReview $review): RedirectResponse
    {
        $this->authorizeReview($review);

        $validated = $request->validate([
            'source' => ['required', 'in:booking,google,airbnb'],
            'reviewer_name' => ['required', 'string', 'max:255'],
            'property_id' => ['nullable', 'integer', 'exists:properties,id'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'review_text' => ['nullable', 'string', 'max:2000'],
            'source_url' => ['nullable', 'url', 'max:2048'],
            'reviewed_at' => ['nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $review->update([
            'property_id' => $this->adminReviewProperty($validated['property_id'] ?? null),
            'source' => $validated['source'],
            'reviewer_name' => $validated['reviewer_name'],
            'rating' => $validated['rating'],
            'review_text' => $validated['review_text'] ?? null,
            'source_url' => $validated['source_url'] ?? null,
            'reviewed_at' => $validated['reviewed_at'] ?? $review->reviewed_at ?? now(),
            'is_active' => $request->boolean('is_active', $review->is_active),
        ]);

        return redirect()->route('admin.reviews')->with('status', __('messages.flash.review_updated'));
    }

    public function deleteReview(SiteReview $review): RedirectResponse
    {
        $this->authorizeReview($review);

        $review->delete();

        return redirect()->route('admin.reviews')->with('status', __('messages.flash.review_deleted'));
    }

    private function adminReviewProperty(?int $propertyId): ?int
    {
        if (! $propertyId) {
            return null;
        }

        $user = auth()->user();
        $propertyQuery = Property::query()->whereKey($propertyId);
        if ($user && ! $user->isPlatformAdmin()) {
            $propertyQuery->whereHas('establishment', fn ($query) => $query->where('tenant_id', $user->tenant_id));
        }

        abort_unless($propertyQuery->exists(), 422);

        return $propertyId;
    }

    private function authorizeReview(SiteReview $review): void
    {
        $user = auth()->user();

        abort_unless($user && $user->isAdmin(), 403, 'Admin access required.');
        abort_unless($user->isPlatformAdmin() || $review->tenant_id === $user->tenant_id, 404);
    }

    private function authorizeManagedUser(User $managedUser): void
    {
        $user = auth()->user();

        abort_unless($user && $user->isAdmin(), 403, 'Admin access required.');
        abort_unless(
            $user->isPlatformAdmin()
                || $managedUser->tenant_id === null
                || $managedUser->tenant_id === $user->tenant_id,
            404,
        );
    }

    public function importReviews(Request $request): RedirectResponse
    {
        $user = auth()->user();

        abort_unless($user && $user->isAdmin(), 403, 'Admin access required.');

        $csv = trim((string) $request->input('csv'));
        if ($csv === '') {
            return back()->withErrors(['csv' => 'Le contenu CSV est requis.']);
        }

        $inserted = app(\App\Services\ReviewImportService::class)->importGenericCsv($csv, null, null);

        return redirect()->route('admin.reviews')->with('status', __('messages.flash.reviews_imported', ['count' => $inserted]));
    }
}
