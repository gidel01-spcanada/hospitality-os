@extends('layouts.admin')

@section('title', __('messages.admin.dashboard'))

@section('content')
@if ($user->isConciergeMode())
    @include('admin.concierge.today')
@else
<!-- Admin Page Header -->
<div class="admin-page-header">
    <h1 class="admin-page-title">{{ __('messages.admin.dashboard') }}</h1>
    <p class="admin-page-description">{{ __('messages.admin.dashboard_overview') }}</p>
    @if ($user->isEstablishmentManager())
        <form method="POST" action="{{ route('admin.concierge-mode.toggle') }}">
            @csrf
            <button type="submit" class="btn btn-primary">{{ __('messages.concierge.enter_mode') }}</button>
        </form>
    @endif
</div>

@if ($user->isEstablishmentManager())
    <form method="GET" action="{{ route('admin.dashboard') }}" class="currency-display-switcher">
        <label for="dashboard-display-currency">{{ __('messages.reports.display_currency') }}</label>
        <select id="dashboard-display-currency" name="display_currency" onchange="this.form.submit()">
            <option value="local" @selected($displayCurrency === 'local')>{{ __('messages.reports.currency_local') }}</option>
            <option value="international" @selected($displayCurrency === 'international')>{{ __('messages.reports.currency_international') }}</option>
        </select>
    </form>
@endif

<!-- Quick Stats Grid -->
@unless ($user->isConciergeMode())
<div class="admin-stats-grid">
    <x-card variant="elevated" clickable href="{{ route('admin.bookings.index', ['movement' => 'arrivals_today']) }}" class="admin-stat-action">
        <div class="stat-card">
            <span>{{ __('messages.mobile_host.arrivals_today') }}</span>
            <strong>{{ $stats['arrivals_today'] ?? 0 }}</strong>
            <small>{{ __('messages.mobile_host.open_list') }}</small>
        </div>
    </x-card>
    <x-card variant="elevated" clickable href="{{ route('admin.bookings.index', ['movement' => 'departures_today']) }}" class="admin-stat-action">
        <div class="stat-card">
            <span>{{ __('messages.mobile_host.departures_today') }}</span>
            <strong>{{ $stats['departures_today'] ?? 0 }}</strong>
            <small>{{ __('messages.mobile_host.open_list') }}</small>
        </div>
    </x-card>
    <x-card variant="elevated" clickable href="{{ route('admin.bookings.index', ['status' => 'checked_in']) }}" class="admin-stat-action">
        <div class="stat-card">
            <span>{{ __('messages.mobile_host.in_house') }}</span>
            <strong>{{ $stats['in_house'] ?? 0 }}</strong>
            <small>{{ __('messages.mobile_host.open_list') }}</small>
        </div>
    </x-card>
    <x-card variant="elevated" clickable href="{{ route('admin.bookings.index', ['status' => 'unconfirmed']) }}" class="admin-stat-action">
        <div class="stat-card">
            <span>{{ __('messages.mobile_host.awaiting_confirmation') }}</span>
            <strong>{{ $stats['awaiting_confirmation'] ?? 0 }}</strong>
            <small>{{ __('messages.mobile_host.review_now') }}</small>
        </div>
    </x-card>
    <x-card variant="elevated" clickable href="{{ route('admin.bookings.index', ['attention' => 'payments']) }}" class="admin-stat-action">
        <div class="stat-card">
            <span>{{ __('messages.mobile_host.payment_attention') }}</span>
            <strong>{{ $stats['payments_attention'] ?? 0 }}</strong>
            <small>{{ __('messages.mobile_host.review_now') }}</small>
        </div>
    </x-card>

    <x-card variant="elevated" class="admin-secondary-metric">
        <div class="stat-card">
            <span>{{ __('messages.admin.establishments') }}</span>
            <strong>{{ $stats['establishments'] ?? 0 }}</strong>
        </div>
    </x-card>

    <x-card variant="elevated" class="admin-secondary-metric">
        <div class="stat-card">
            <span>{{ __('messages.admin.total_bookings') }}</span>
            <strong>{{ $stats['bookings'] ?? 0 }}</strong>
        </div>
    </x-card>

    <x-card variant="elevated" class="admin-secondary-metric">
        <div class="stat-card">
            <span>{{ __('messages.admin.pending_approvals') }}</span>
            <strong>{{ $stats['pending'] ?? 0 }}</strong>
        </div>
    </x-card>

    <x-card variant="elevated" class="admin-secondary-metric">
        <div class="stat-card">
            <span>{{ __('messages.admin.active_users') }}</span>
            <strong>{{ $stats['active_users'] ?? 0 }}</strong>
        </div>
    </x-card>

    <x-card variant="elevated" class="admin-secondary-metric">
        <div class="stat-card">
            <span>{{ __('messages.admin.active_properties') }}</span>
            <strong>{{ $stats['properties'] ?? 0 }}</strong>
        </div>
    </x-card>

    <x-card variant="elevated" class="admin-secondary-metric">
        <div class="stat-card">
            <span>{{ __('messages.admin.active_reservations') }}</span>
            <strong>{{ $stats['active_bookings'] ?? 0 }}</strong>
        </div>
    </x-card>

    <x-card variant="elevated" class="admin-secondary-metric">
        <div class="stat-card">
            <span>{{ __('messages.admin.current_month_revenue') }}</span>
            <strong>@include('admin.reports._money', ['items' => $stats['current_month_revenue'] ?? collect()])</strong>
        </div>
    </x-card>

    <x-card variant="elevated" class="admin-secondary-metric">
        <div class="stat-card">
            <span>{{ __('messages.admin.current_year_revenue') }}</span>
            <strong>@include('admin.reports._money', ['items' => $stats['current_year_revenue'] ?? collect()])</strong>
        </div>
    </x-card>

    <x-card variant="elevated" class="admin-secondary-metric">
        <div class="stat-card">
            <span>{{ __('messages.admin.last_year_revenue') }}</span>
            <strong>@include('admin.reports._money', ['items' => $stats['last_year_revenue'] ?? collect()])</strong>
        </div>
    </x-card>

    <x-card variant="elevated" class="admin-secondary-metric">
        <div class="stat-card">
            <span>{{ __('messages.admin.next_month_bookings') }}</span>
            <strong>{{ $stats['next_month_bookings'] ?? 0 }}</strong>
        </div>
    </x-card>
</div>
@endunless

@if ($user->isEstablishmentManager() && $upcomingArrivals->isNotEmpty())
    <section class="host-today-agenda admin-dashboard-section" aria-labelledby="host-today-agenda-title">
        <div class="host-today-agenda-heading">
            <div>
                <h3 id="host-today-agenda-title">{{ __('messages.mobile_host.upcoming_agenda') }}</h3>
                <p>{{ __('messages.mobile_host.upcoming_agenda_help') }}</p>
            </div>
            <a class="inline-link" href="{{ route('admin.arrivals.index') }}">{{ __('messages.concierge.view_all') }}</a>
        </div>
        <div class="host-agenda-list">
            @foreach ($upcomingArrivals->take(5) as $arrival)
                <a class="host-agenda-item" href="{{ route('admin.reservations.show', $arrival) }}">
                    <time datetime="{{ $arrival->check_in->toDateString() }}">{{ $arrival->check_in->translatedFormat('d M') }}</time>
                    <span>
                        <strong>{{ $arrival->guest?->full_name ?: $arrival->user?->name ?: $arrival->email ?: __('messages.imports.anonymous_guest') }}</strong>
                        <small>{{ $arrival->property?->name }}</small>
                    </span>
                    <x-badge variant="{{ in_array($arrival->status, ['confirmed', 'checked_in'], true) ? 'success' : 'warning' }}" size="sm">{{ __('messages.admin.status_' . $arrival->status) }}</x-badge>
                </a>
            @endforeach
        </div>
    </section>
@endif

<!-- Key Activities -->
@if ($user->isAdmin())
<div class="admin-dashboard-section">
    <x-card>
        <div class="card-header">
            <h3>{{ __('messages.admin.key_activities') }}</h3>
            <p class="admin-dashboard-section-description">{{ __('messages.admin.admin_responsibilities') }}</p>
        </div>

        <div class="card-body">
            <ul class="admin-activity-list">
                <li>
                    <div>
                        <strong>{{ __('messages.admin.validate_property_listings') }}</strong>
                        <p>{{ __('messages.admin.validate_property_listings_help') }}</p>
                    </div>
                    <x-button tag="a" href="/admin/properties" variant="secondary" size="sm">{{ __('messages.admin.manage') }}</x-button>
                </li>
                <li>
                    <div>
                        <strong>{{ __('messages.admin.monitor_bookings') }}</strong>
                        <p>{{ __('messages.admin.monitor_bookings_help') }}</p>
                    </div>
                    <x-button tag="a" href="/admin/bookings" variant="secondary" size="sm">{{ __('messages.admin.view') }}</x-button>
                </li>
                <li>
                    <div>
                        <strong>{{ __('messages.admin.user_management') }}</strong>
                        <p>{{ __('messages.admin.user_management_help') }}</p>
                    </div>
                    <x-button tag="a" href="/admin/users" variant="secondary" size="sm">{{ __('messages.admin.manage') }}</x-button>
                </li>
            </ul>
        </div>
    </x-card>
</div>
@elseif ($user->isEstablishmentManager())
<div class="admin-dashboard-section">
    <x-card>
        <div class="card-header">
            <h3>{{ __('messages.admin.key_activities') }}</h3>
            <p class="admin-dashboard-section-description">{{ __('messages.admin.host_responsibilities') }}</p>
        </div>

        <div class="card-body">
            <ul class="admin-activity-list">
                <li>
                    <div>
                        <strong>{{ __('messages.admin.validate_property_listings') }}</strong>
                        <p>{{ __('messages.admin.validate_property_listings_help') }}</p>
                    </div>
                    <x-button tag="a" href="/admin/properties" variant="secondary" size="sm">{{ __('messages.admin.manage') }}</x-button>
                </li>
                <li>
                    <div>
                        <strong>{{ __('messages.admin.monitor_bookings') }}</strong>
                        <p>{{ __('messages.admin.monitor_bookings_help') }}</p>
                    </div>
                    <x-button tag="a" href="/admin/bookings" variant="secondary" size="sm">{{ __('messages.admin.view') }}</x-button>
                </li>
            </ul>
        </div>
    </x-card>
</div>
@else
<div class="admin-dashboard-section">
    <x-card variant="outlined">
        <div class="card-header">
            <h3>{{ __('messages.imports.arrivals_title') }}</h3>
            <p class="admin-dashboard-section-description">{{ __('messages.imports.arrivals_description') }}</p>
        </div>
        <div class="card-body">
            @forelse ($upcomingArrivals as $arrival)
                <div class="report-summary-row">
                    <span>
                        <strong>{{ $arrival->guest?->full_name ?: ($arrival->email ?: __('messages.imports.anonymous_guest')) }}</strong>
                        <small>{{ $arrival->property?->name }}</small>
                        <small>{{ \App\Support\DisplayCurrency::reservation($arrival, 'local') }}</small>
                        <x-badge variant="{{ in_array($arrival->status, ['confirmed', 'checked_in'], true) ? 'success' : 'warning' }}" size="sm">
                            {{ __('messages.admin.status_' . $arrival->status) }}
                        </x-badge>
                    </span>
                    <time datetime="{{ $arrival->check_in->toDateString() }}">{{ $arrival->check_in->translatedFormat('d M Y') }}</time>
                </div>
            @empty
                <p class="empty-note">{{ __('messages.imports.no_movement') }}</p>
            @endforelse
            <div class="form-actions">
                <x-button tag="a" href="{{ route('admin.arrivals.index') }}" variant="primary">{{ __('messages.admin.view') }}</x-button>
                <x-button tag="a" href="{{ route('admin.reservations.index') }}" variant="secondary">{{ __('messages.admin.open_reservations') }}</x-button>
            </div>
        </div>
    </x-card>
</div>
@endif

<!-- Quick Actions -->
<div class="admin-dashboard-section">
    <h3 class="admin-dashboard-section-title">{{ __('messages.admin.quick_actions') }}</h3>
    <div class="admin-quick-actions">
        @if ($user->isConcierge())
            <x-card clickable href="{{ route('admin.reservations.index') }}">
                <h4>{{ __('messages.admin.reservations') }}</h4>
                <p>{{ __('messages.admin.open_reservations') }}</p>
            </x-card>
            <x-card clickable href="{{ route('admin.arrivals.index') }}">
                <h4>{{ __('messages.imports.arrivals_title') }}</h4>
                <p>{{ __('messages.imports.arrivals_description') }}</p>
            </x-card>
            <x-card clickable href="{{ route('admin.messages.index') }}">
                <h4>{{ __('messages.messages.title') }}</h4>
                <p>{{ __('messages.dashboard.staff_message') }}</p>
            </x-card>
            <x-card clickable href="{{ route('admin.cleaning.index') }}">
                <h4>{{ __('messages.cleaning.title') }}</h4>
                <p>{{ __('messages.cleaning.description') }}</p>
            </x-card>
        @endif

        @if ($user->canCreateReservations())
        <x-card clickable href="/admin/bookings/create">
            <div style="padding: var(--space-4); text-align: center;">
                <svg class="icon icon-lg" style="margin-bottom: var(--space-3); color: var(--theme-primary);" fill="currentColor" viewBox="0 0 24 24">
                    <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm5 11h-4v4h-2v-4H7v-2h4V7h2v4h4v2z" />
                </svg>
                <h4 style="margin: 0 0 var(--space-2) 0;">{{ __('messages.admin.new_booking') }}</h4>
                <p style="margin: 0; color: var(--text-secondary); font-size: var(--font-sm);">{{ __('messages.admin.new_booking_help') }}</p>
            </div>
        </x-card>
        @endif

        @if ($user->isAdmin())
        <x-card clickable href="/admin/users/create">
            <div style="padding: var(--space-4); text-align: center;">
                <svg class="icon icon-lg" style="margin-bottom: var(--space-3); color: var(--theme-primary);" fill="currentColor" viewBox="0 0 24 24">
                    <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 3c1.66 0 3 1.34 3 3s-1.34 3-3 3-3-1.34-3-3 1.34-3 3-3zm0 14.2c-2.5 0-4.71-1.28-6-3.22.03-1.99 4-3.08 6-3.08 1.99 0 5.97 1.09 6 3.08-1.29 1.94-3.5 3.22-6 3.22z" />
                </svg>
                <h4 style="margin: 0 0 var(--space-2) 0;">{{ __('messages.admin.add_team_member') }}</h4>
                <p style="margin: 0; color: var(--text-secondary); font-size: var(--font-sm);">{{ __('messages.admin.add_team_member_help') }}</p>
            </div>
        </x-card>
        @endif

    </div>
</div>
@endif

@endsection
