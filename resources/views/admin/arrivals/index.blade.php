@extends('layouts.admin')

@section('title', __('messages.imports.arrivals_title'))

@push('styles')
<style>
@media (max-width: 700px) {
    .admin-table-wrap:has(.arrival-table) { overflow: visible; border: 0; border-radius: 0; background: transparent; box-shadow: none; }
    .arrival-table, .arrival-table tbody, .arrival-table tr, .arrival-table td { display: block; width: 100%; min-width: 0; }
    .arrival-table { border-collapse: separate; }
    .arrival-table thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
    .arrival-table tbody { display: grid; gap: 0.9rem; }
    .arrival-table tr { overflow: hidden; border: 1px solid rgba(15, 91, 76, 0.14); border-radius: 18px; background: var(--afrik-surface); box-shadow: 0 8px 20px rgba(20, 29, 32, 0.05); }
    .arrival-table td { position: relative; padding: 0.8rem 1rem 0.8rem 43%; min-height: 48px; overflow-wrap: anywhere; border-bottom: 1px solid rgba(19, 31, 35, 0.06); }
    .arrival-table td::before { content: attr(data-label); position: absolute; left: 1rem; top: 0.8rem; width: calc(43% - 1.5rem); color: var(--afrik-muted); font-size: 0.76rem; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; }
    .arrival-table td:last-child { border-bottom: 0; }
    .arrival-table .admin-row-actions { flex-direction: column; align-items: stretch; gap: 0.5rem; margin-top: 0.65rem; white-space: normal; }
    .arrival-table .admin-row-actions form, .arrival-table .admin-row-actions .btn { width: 100%; }
    .arrival-table .admin-row-actions .btn { min-height: 44px; }
}
@media (max-width: 420px) {
    .arrival-table td { padding-left: 1rem; padding-top: 2.15rem; }
    .arrival-table td::before { top: 0.7rem; width: calc(100% - 2rem); }
}

    .occupancy-toolbar { display: flex; align-items: end; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; }
    .occupancy-form { display: flex; align-items: end; gap: 0.65rem; }
    .occupancy-form label { display: block; margin-bottom: 0.35rem; font-size: 0.8rem; font-weight: 700; }
    .occupancy-form input { min-height: 42px; }
    .occupancy-day-nav { display: flex; gap: 0.45rem; margin: 0.65rem 0; }
    .occupancy-day-nav .btn { flex: 1; justify-content: center; min-height: 42px; }
    .occupancy-stats { display: flex; gap: 0.65rem; flex-wrap: wrap; color: var(--afrik-muted); font-size: 0.85rem; }
    .occupancy-status { display: inline-flex; align-items: center; padding: 0.2rem 0.55rem; border-radius: 999px; font-size: 0.78rem; font-weight: 700; }
    .occupancy-status.is-occupied { background: #fee4e2; color: #b42318; }
    .occupancy-status.is-vacant { background: #d1fadf; color: #027a48; }
    .occupancy-guest { margin-top: 0.25rem; color: var(--afrik-muted); font-size: 0.84rem; }
    .occupancy-mobile-list { display: none; gap: 0.65rem; margin-top: 0.9rem; }
    .occupancy-mobile-card { display: grid; grid-template-columns: 9px minmax(0, 1fr) auto; gap: 0.7rem; padding: 0.8rem; border: 1px solid rgba(15,91,76,.12); border-radius: 14px; background: white; color: var(--afrik-text); text-decoration: none; box-shadow: 0 5px 14px rgba(20,29,32,.05); }
    .occupancy-mobile-indicator { border-radius: 999px; background: #98a2b3; }
    .occupancy-mobile-indicator.is-vacant { background: #12b76a; }
    .occupancy-mobile-indicator.is-occupied { background: #f04438; }
    .occupancy-mobile-indicator.is-arrival { background: #f79009; }
    .occupancy-mobile-indicator.is-departure { background: #2e90fa; }
    .occupancy-mobile-card h3, .occupancy-mobile-card p { margin: 0; }
    .occupancy-mobile-card h3 { font-size: .96rem; }
    .occupancy-mobile-card p { margin-top: .15rem; color: var(--afrik-muted); font-size: .78rem; }
    .occupancy-mobile-card > div:last-child { align-self: center; color: var(--afrik-muted); font-size: 1.2rem; }
    @media (max-width: 700px) {
        .occupancy-toolbar, .occupancy-form { align-items: stretch; flex-direction: column; }
        .occupancy-form .btn { width: 100%; }
        .occupancy-table-wrap { display: none; }
        .occupancy-mobile-list { display: grid; }
    }
</style>
@endpush

@section('content')
<div class="admin-page-header">
    <h1 class="admin-page-title">{{ __('messages.imports.arrivals_title') }}</h1>
    <p class="admin-page-description">{{ __('messages.imports.arrivals_description') }}</p>
</div>

@if (auth()->user()->isEstablishmentManager())
    <form method="GET" action="{{ route('admin.arrivals.index') }}" class="currency-display-switcher">
        <input type="hidden" name="date" value="{{ $occupancyDate->toDateString() }}">
        <label for="arrival-display-currency">{{ __('messages.reports.display_currency') }}</label>
        <select id="arrival-display-currency" name="display_currency" onchange="this.form.submit()">
            <option value="local" @selected($displayCurrency === 'local')>{{ __('messages.reports.currency_local') }}</option>
            <option value="international" @selected($displayCurrency === 'international')>{{ __('messages.reports.currency_international') }}</option>
        </select>
    </form>
@endif

@if (session('status'))
    <div class="form-alert form-alert-success" role="status">{{ session('status') }}</div>
@endif

<x-card>
    <div class="occupancy-toolbar">
        <div>
            <h2>{{ __('messages.imports.occupancy_title') }}</h2>
            <p class="rsv-muted">{{ __('messages.imports.occupancy_description') }}</p>
        </div>
        <form method="GET" action="{{ route('admin.arrivals.index') }}" class="occupancy-form">
            <div>
                <label for="occupancy-date">{{ __('messages.imports.occupancy_date') }}</label>
                <input id="occupancy-date" class="input-md" type="date" name="date" value="{{ $occupancyDate->toDateString() }}" required>
            </div>
            <button type="submit" class="btn btn-primary">{{ __('messages.admin.filter') }}</button>
        </form>
    </div>
    @php
        $occupiedCount = $occupancyProperties->filter(fn ($property) => $property->reservations->isNotEmpty())->count();
    @endphp
    <div class="occupancy-stats">
        <strong>{{ $occupancyDate->translatedFormat('l d M Y') }}</strong>
        <span>{{ __('messages.imports.occupancy_occupied_count', ['count' => $occupiedCount]) }}</span>
        <span>{{ __('messages.imports.occupancy_vacant_count', ['count' => $occupancyProperties->count() - $occupiedCount]) }}</span>
    </div>
    <div class="occupancy-day-nav">
        <a class="btn btn-ghost btn-small" href="{{ route('admin.arrivals.index', ['date' => $occupancyDate->copy()->subDay()->toDateString()]) }}">← {{ $occupancyDate->copy()->subDay()->translatedFormat('d M') }}</a>
        <a class="btn btn-ghost btn-small" href="{{ route('admin.arrivals.index', ['date' => today()->toDateString()]) }}">{{ __('messages.concierge.today') }}</a>
        <a class="btn btn-ghost btn-small" href="{{ route('admin.arrivals.index', ['date' => $occupancyDate->copy()->addDay()->toDateString()]) }}">{{ $occupancyDate->copy()->addDay()->translatedFormat('d M') }} →</a>
    </div>
    <div class="occupancy-mobile-list">
        @foreach ($occupancyProperties as $property)
            @php
                $occupyingReservation = $property->reservations->first();
                $arrivalReservation = $occupancyArrivals->get($property->id);
                $departureReservation = $occupancyDepartures->get($property->id);
                $featuredReservation = $occupyingReservation ?: $departureReservation ?: $arrivalReservation;
                $occupancyState = $occupyingReservation
                    ? ($arrivalReservation ? 'arrival' : 'occupied')
                    : ($departureReservation ? 'departure' : 'vacant');
                $occupancyLabel = match ($occupancyState) {
                    'arrival' => __('messages.mobile_host.arrival_today'),
                    'departure' => __('messages.mobile_host.departure_today'),
                    'occupied' => __('messages.imports.occupancy_occupied'),
                    default => __('messages.imports.occupancy_vacant'),
                };
            @endphp
            <a class="occupancy-mobile-card" href="{{ $featuredReservation ? route('admin.reservations.show', $featuredReservation) : route('admin.bookings.create', ['property' => $property->id]) }}">
                <i class="occupancy-mobile-indicator is-{{ $occupancyState }}" aria-hidden="true"></i>
                <div>
                    <h3>{{ $property->name }}</h3>
                    <span class="occupancy-status is-{{ in_array($occupancyState, ['occupied', 'arrival'], true) ? 'occupied' : 'vacant' }}">{{ $occupancyLabel }}</span>
                    @if ($featuredReservation)
                        <p>{{ $featuredReservation->guest?->full_name ?: $featuredReservation->email ?: __('messages.imports.anonymous_guest') }} · {{ $featuredReservation->check_in->translatedFormat('d M') }} → {{ $featuredReservation->check_out->translatedFormat('d M') }}</p>
                    @else
                        <p>{{ __('messages.mobile_host.ready_for_booking') }}</p>
                    @endif
                </div>
                <div aria-hidden="true">›</div>
            </a>
        @endforeach
    </div>
    <div class="admin-table-wrap occupancy-table-wrap" tabindex="0" role="region" aria-label="{{ __('messages.imports.occupancy_title') }}">
        <table class="admin-table">
            <thead>
                <tr>
                    <th>{{ __('messages.admin.property') }}</th>
                    <th>{{ __('messages.imports.occupancy_status') }}</th>
                    <th>{{ __('messages.admin.guest') }}</th>
                    <th>{{ __('messages.imports.stay') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($occupancyProperties as $property)
                    @php($occupyingReservation = $property->reservations->first())
                    <tr>
                        <td><strong>{{ $property->name }}</strong></td>
                        <td>
                            <span class="occupancy-status {{ $occupyingReservation ? 'is-occupied' : 'is-vacant' }}">
                                {{ $occupyingReservation ? __('messages.imports.occupancy_occupied') : __('messages.imports.occupancy_vacant') }}
                            </span>
                        </td>
                        <td>
                            @if ($occupyingReservation)
                                <a class="inline-link" href="{{ route('admin.reservations.show', $occupyingReservation) }}">
                                    {{ $occupyingReservation->guest?->full_name ?: ($occupyingReservation->email ?: __('messages.imports.anonymous_guest')) }}
                                </a>
                                <div class="occupancy-guest">{{ $occupyingReservation->reservation_ref }}</div>
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            @if ($occupyingReservation)
                                {{ $occupyingReservation->check_in->translatedFormat('d M') }} → {{ $occupyingReservation->check_out->translatedFormat('d M Y') }}
                                <div class="occupancy-guest">{{ __('messages.admin.travelers_summary', ['adults' => $occupyingReservation->adults, 'children' => $occupyingReservation->children, 'infants' => $occupyingReservation->infants]) }}</div>
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="admin-table-empty">{{ __('messages.admin.no_properties') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-card>

@foreach (['arrivals' => $arrivals, 'departures' => $departures] as $movement => $periods)
    <x-card>
        <h2>{{ __('messages.imports.' . $movement) }}</h2>
        @foreach ($periods as $period => $reservations)
            <h3>{{ __('messages.imports.' . $period) }} ({{ $reservations->count() }})</h3>
            @if ($reservations->isEmpty())
                <p class="rsv-muted">{{ __('messages.imports.no_movement') }}</p>
            @else
                <div class="admin-table-wrap" tabindex="0" role="region" aria-label="{{ __('messages.imports.' . $movement) }} {{ __('messages.imports.' . $period) }}">
                    <table class="admin-table arrival-table">
                        <thead>
                            <tr>
                                <th>{{ __('messages.admin.guest') }}</th>
                                <th>{{ __('messages.admin.property') }}</th>
                                <th>{{ __('messages.imports.stay') }}</th>
                                <th>{{ __('messages.imports.price') }}</th>
                                <th>{{ __('messages.admin.status') }}</th>
                                <th>{{ __('messages.imports.presence') }}</th>
                                <th>{{ __('messages.admin.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($reservations as $reservation)
                                <tr>
                                    <td data-label="{{ __('messages.admin.guest') }}">
                                        <a class="inline-link" href="{{ route('admin.reservations.show', $reservation) }}"><strong>{{ $reservation->guest?->full_name ?: ($reservation->email ?: __('messages.imports.anonymous_guest')) }}</strong></a>
                                        <div>{{ $reservation->guest?->phone }}</div>
                                        @include('admin.reservations.partials.import-badges')
                                    </td>
                                    <td data-label="{{ __('messages.admin.property') }}">{{ $reservation->property?->name }}</td>
                                    <td data-label="{{ __('messages.imports.stay') }}">{{ $reservation->check_in->translatedFormat('d M') }} → {{ $reservation->check_out->translatedFormat('d M Y') }}<div>{{ __('messages.admin.travelers_summary', ['adults' => $reservation->adults, 'children' => $reservation->children, 'infants' => $reservation->infants]) }}</div></td>
                                    <td data-label="{{ __('messages.imports.price') }}">{{ \App\Support\DisplayCurrency::reservation($reservation, $displayCurrency) }}</td>
                                    <td data-label="{{ __('messages.admin.status') }}"><x-badge variant="{{ $reservation->status === 'confirmed' || $reservation->status === 'checked_in' ? 'success' : 'warning' }}" size="sm">{{ __('messages.admin.status_' . $reservation->status) }}</x-badge></td>
                                    <td data-label="{{ __('messages.imports.presence') }}">
                                        @include('admin.reservations.partials.arrival-actions')
                                     </td>
                                    <td data-label="{{ __('messages.admin.actions') }}">
                                        <div class="admin-row-actions">
                                            <x-button tag="a" href="{{ route('admin.reservations.show', $reservation) }}" variant="ghost" size="sm">
                                                {{ __('messages.admin.view') }}
                                            </x-button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endforeach
    </x-card>
@endforeach
@endsection
