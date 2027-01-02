{{-- resources/views/admin/bookings/index.blade.php --}}
@extends('layouts.admin')

@section('title', __('messages.admin.reservations'))

@push('styles')
<style>
.reservation-calendar-item.is-cancelled {
    border-left-color: #b42318;
    background: #fee4e2;
    color: #7a271a;
}

.reservation-calendar-item.is-no-show {
    border-left-color: #b42318;
    background: #fee4e2;
    color: #7a271a;
}

.reservation-calendar-item.color-0 { border-left-color: #0f5b4c; background: #e7f5f0; color: #123d36; }
.reservation-calendar-item.color-1 { border-left-color: #1769aa; background: #eaf3fb; color: #123b5d; }
.reservation-calendar-item.color-2 { border-left-color: #7a3e9d; background: #f3eafa; color: #4c2863; }
.reservation-calendar-item.color-3 { border-left-color: #b54708; background: #fff1e7; color: #713b12; }
.reservation-calendar-item.color-4 { border-left-color: #b4236b; background: #fce7f2; color: #6f1946; }
.reservation-calendar-item.color-5 { border-left-color: #527a15; background: #edf7df; color: #344f0b; }
.reservation-calendar-item.color-6 { border-left-color: #087e8b; background: #e6f5f7; color: #07545d; }
.reservation-calendar-item.color-7 { border-left-color: #8a5b00; background: #fff7dc; color: #684500; }
.reservation-calendar-item.color-8 { border-left-color: #475467; background: #f2f4f7; color: #344054; }
.reservation-calendar-item.color-9 { border-left-color: #667085; background: #eaecf0; color: #344054; }
.reservation-calendar-item.color-10 { border-left-color: #98a2b3; background: #f9fafb; color: #475467; }
.reservation-calendar-item.color-11 { border-left-color: #344054; background: #e4e7ec; color: #1d2939; }
.reservation-calendar-item.color-12 { border-left-color: #0e7090; background: #e6f6fb; color: #07546b; }
.reservation-calendar-item.color-13 { border-left-color: #854a0e; background: #f8ead7; color: #5d3108; }
.reservation-calendar-item.color-14 { border-left-color: #9333ea; background: #f2e7fe; color: #6418ad; }
.reservation-calendar-item.color-15 { border-left-color: #e11d48; background: #ffe4ea; color: #9f1239; }
.reservation-calendar-item.color-16 { border-left-color: #15803d; background: #e7f7ed; color: #14532d; }
.reservation-calendar-item.color-17 { border-left-color: #a16207; background: #fef3c7; color: #713f12; }
.reservation-calendar-item.color-18 { border-left-color: #0369a1; background: #e0f2fe; color: #0c4a6e; }
.reservation-calendar-item.color-19 { border-left-color: #be185d; background: #fce7f3; color: #831843; }
.reservation-calendar-item.color-20 { border-left-color: #4d7c0f; background: #ecfccb; color: #3f6212; }
.reservation-calendar-item.color-21 { border-left-color: #0f766e; background: #ccfbf1; color: #134e4a; }
.reservation-calendar-item.color-22 { border-left-color: #6b7280; background: #f3f4f6; color: #374151; }
.reservation-calendar-item.color-23 { border-left-color: #57534e; background: #e7e5e4; color: #292524; }

@media (max-width: 767px) {
    .booking-page-header-content { flex-direction: column; }
    .booking-page-header-actions { width: 100%; justify-content: stretch; }
    .booking-page-header-actions > .btn, .reservation-view-switcher { flex: 1; }
    .reservation-view-switcher .btn { flex: 1; justify-content: center; }
    .booking-filters { grid-template-columns: 1fr; }
    .booking-filter-panel > summary { display: flex; }
    .booking-filter-grid { grid-template-columns: 1fr; }
    .booking-filters .admin-filter-actions { position: sticky; bottom: 0; align-items: stretch; padding-top: .65rem; background: var(--afrik-surface); }
    .booking-filters .admin-filter-actions .btn { flex: 1; }
    .reservation-calendar-toolbar { display: grid; grid-template-columns: 1fr; text-align: center; }
    .reservation-calendar-toolbar h2 { grid-row: 1; }
    .reservation-calendar-scroll { display: none; }
    .reservation-mobile-agenda { display: grid; }
}

@media (max-width: 700px) {
    .booking-list-section > .admin-table-wrap { display: none; }
    .booking-mobile-list { display: grid; }
}

@media (max-width: 420px) {
    .booking-page-header-actions { flex-direction: column; }
    .booking-page-header-actions > .btn, .reservation-view-switcher { width: 100%; }
}
</style>
@endpush

@section('content')
<!-- Page Header -->
<div class="admin-page-header">
    <div class="booking-page-header-content">
        <div>
            <h1 class="admin-page-title">{{ __('messages.admin.reservations') }}</h1>
            <p class="admin-page-description">{{ __('messages.admin.reservations_description') }}</p>
        </div>
        <div class="booking-page-header-actions">
            <div class="reservation-view-switcher" role="group" aria-label="{{ __('messages.admin.reservation_view') }}">
                <a class="btn btn-small {{ $viewMode === 'list' ? 'btn-primary' : 'btn-ghost' }}" href="{{ route('admin.bookings.index', array_merge(request()->except(['view', 'month']), ['view' => 'list'])) }}" aria-pressed="{{ $viewMode === 'list' ? 'true' : 'false' }}">{{ __('messages.admin.list_view') }}</a>
                <a class="btn btn-small {{ $viewMode === 'calendar' ? 'btn-primary' : 'btn-ghost' }}" href="{{ route('admin.bookings.index', array_merge(request()->except(['view', 'month']), ['view' => 'calendar', 'month' => $calendarMonth->format('Y-m')])) }}" aria-pressed="{{ $viewMode === 'calendar' ? 'true' : 'false' }}">{{ __('messages.admin.calendar_view') }}</a>
            </div>
            @if (auth()->user()?->canCreateReservations())
                <x-button tag="a" href="/admin/bookings/create" variant="primary">
                    <svg class="icon" fill="currentColor" viewBox="0 0 24 24">
                        <path fill-rule="evenodd" d="M12 3.75a.75.75 0 0 1 .75.75v6.75h6.75a.75.75 0 0 1 0 1.5h-6.75V20.25a.75.75 0 0 1-1.5 0v-6.75H4.5a.75.75 0 0 1 0-1.5h6.75V4.5a.75.75 0 0 1 .75-.75Z" clip-rule="evenodd" />
                    </svg>
                    <span>{{ __('messages.admin.new_booking') }}</span>
                </x-button>
            @endif
         </div>
    </div>
</div>

<!-- Filters -->
<x-card class="booking-list-card">
    <div class="card-body">
        @php
            $activeFilters = collect([
                'status' => request('status'),
                'source' => request('source'),
                'flag' => request('flag'),
                'date_from' => request('date_from'),
                'date_to' => request('date_to'),
                'movement' => request('movement'),
                'attention' => request('attention'),
            ])->filter(fn ($value) => filled($value));
        @endphp
        <form method="GET" action="{{ route('admin.reservations.index') }}" class="booking-filters" data-booking-filter-form>
            <input type="hidden" name="view" value="{{ $viewMode }}">
            @if (request()->filled('movement'))<input type="hidden" name="movement" value="{{ request('movement') }}">@endif
            @if (request()->filled('attention'))<input type="hidden" name="attention" value="{{ request('attention') }}">@endif
            @if (auth()->user()->isConcierge())
                <div class="concierge-recent-searches" data-recent-searches hidden aria-label="{{ __('messages.concierge.recent_searches') }}"></div>
            @endif
            <div>
                <x-input 
                    name="search" 
                    label="{{ __('messages.admin.search') }}"
                    placeholder="{{ __('messages.admin.global_reservation_search_placeholder') }}"
                    value="{{ request('search') }}"
                    data-concierge-search-input
                />
            </div>

            <details class="booking-filter-panel" open data-booking-filter-panel data-active-filter-count="{{ $activeFilters->count() }}">
                <summary><span>{{ __('messages.mobile_host.filters') }}</span><b>{{ $activeFilters->count() }}</b></summary>
                <div class="booking-filter-grid">
            <div>
                <label for="status" style="display: block; font-size: var(--font-sm); font-weight: var(--font-semibold); margin-bottom: var(--space-2);">{{ __('messages.admin.status') }}</label>
                <select name="status" id="status" class="input-md">
                    <option value="">{{ __('messages.admin.all_reservations') }}</option>
                    <option value="unconfirmed" {{ request('status') === 'unconfirmed' ? 'selected' : '' }}>{{ __('messages.admin.status_unconfirmed') }}</option>
                    <option value="pending" {{ request('status') === 'pending' ? 'selected' : '' }}>{{ __('messages.admin.status_pending') }}</option>
                    <option value="pending_payment" {{ request('status') === 'pending_payment' ? 'selected' : '' }}>{{ __('messages.admin.status_pending_payment') }}</option>
                    <option value="pending_validation" {{ request('status') === 'pending_validation' ? 'selected' : '' }}>{{ __('messages.admin.status_pending_validation') }}</option>
                    <option value="confirmed" {{ request('status') === 'confirmed' ? 'selected' : '' }}>{{ __('messages.admin.status_confirmed') }}</option>
                    <option value="checked_in" {{ request('status') === 'checked_in' ? 'selected' : '' }}>{{ __('messages.admin.status_checked_in') }}</option>
                    <option value="cancelled" {{ request('status') === 'cancelled' ? 'selected' : '' }}>{{ __('messages.admin.cancellations') }}</option>
                    <option value="no_show" {{ request('status') === 'no_show' ? 'selected' : '' }}>{{ __('messages.admin.status_no_show') }}</option>
                    <option value="completed" {{ request('status') === 'completed' ? 'selected' : '' }}>{{ __('messages.admin.status_completed') }}</option>
                </select>
            </div>

            <div>
                <label for="source" style="display: block; font-size: var(--font-sm); font-weight: var(--font-semibold); margin-bottom: var(--space-2);">{{ __('messages.imports.platform') }}</label>
                <select name="source" id="source" class="input-md">
                    <option value="">{{ __('messages.imports.all_sources') }}</option>
                    @foreach (['platform', 'booking', 'airbnb'] as $source)
                        <option value="{{ $source }}" @selected(request('source') === $source)>{{ __('messages.imports.source_' . $source) }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="flag" style="display: block; font-size: var(--font-sm); font-weight: var(--font-semibold); margin-bottom: var(--space-2);">{{ __('messages.imports.flag') }}</label>
                <select name="flag" id="flag" class="input-md">
                    <option value="">{{ __('messages.imports.all_flags') }}</option>
                    @foreach (['needs_review' => 'badge_review', 'modified' => 'badge_modified', 'updated' => 'badge_updated'] as $flag => $label)
                        <option value="{{ $flag }}" @selected(request('flag') === $flag)>{{ __('messages.imports.' . $label) }}</option>
                    @endforeach
                </select>
            </div>

            <div class="date-range-picker admin-date-range-picker" data-date-range-picker data-incomplete-message="{{ __('messages.home.select_both_dates') }}" data-past-message="{{ __('messages.home.past_dates') }}" data-start-label="{{ __('messages.admin.to') }}" data-end-label="{{ __('messages.admin.to') }}" data-placeholder="{{ __('messages.admin.from') }} / {{ __('messages.admin.to') }}">
                <label for="booking-date-range-trigger"><span>{{ __('messages.admin.from') }} / {{ __('messages.admin.to') }}</span><button type="button" id="booking-date-range-trigger" class="date-range-trigger" data-date-range-trigger aria-expanded="false"><span data-date-range-label>{{ request('date_from') && request('date_to') ? request('date_from') . ' → ' . request('date_to') : __('messages.admin.from') . ' / ' . __('messages.admin.to') }}</span></button></label>
                <input type="hidden" name="date_from" value="{{ request('date_from') }}" data-date-range-start>
                <input type="hidden" name="date_to" value="{{ request('date_to') }}" data-date-range-end>
                <div class="date-range-popover" data-date-range-popover hidden></div>
            </div>

            <div class="admin-filter-actions">
                <x-button type="submit" variant="primary">{{ __('messages.admin.filter') }}</x-button>
                <x-button tag="a" href="{{ route('admin.reservations.index') }}" variant="secondary">{{ __('messages.admin.reset') }}</x-button>
            </div>
                </div>
            </details>
        </form>
        @if ($activeFilters->isNotEmpty())
            <div class="booking-active-filters" aria-label="{{ __('messages.mobile_host.active_filters') }}">
                @foreach ($activeFilters as $key => $value)
                    @php
                        $filterValue = match ($key) {
                            'status' => __('messages.admin.status_' . $value),
                            'source' => __('messages.imports.source_' . $value),
                            'movement' => $value === 'arrivals_today' ? __('messages.mobile_host.arrivals_today') : __('messages.mobile_host.departures_today'),
                            'attention' => __('messages.mobile_host.payment_attention'),
                            'flag' => match ($value) {
                                'needs_review' => __('messages.imports.badge_review'),
                                'modified' => __('messages.imports.badge_modified'),
                                default => __('messages.imports.badge_updated'),
                            },
                            default => str_replace('_', ' ', $value),
                        };
                    @endphp
                    <a href="{{ route('admin.reservations.index', array_merge(request()->except([$key, 'page']), ['view' => $viewMode])) }}">
                        {{ __('messages.mobile_host.filter_' . $key) }}: {{ $filterValue }} <span aria-hidden="true">×</span>
                    </a>
                @endforeach
            </div>
        @endif
    </div>
    <div class="booking-list-section">
@if ($viewMode === 'calendar')
    <section class="reservation-calendar" data-reservation-view="calendar" aria-label="{{ __('messages.admin.calendar_view') }}">
        <div class="reservation-calendar-toolbar">
            <a class="btn btn-ghost btn-small" href="{{ route('admin.bookings.index', array_merge(request()->except(['view', 'month']), ['view' => 'calendar', 'month' => $calendarMonth->copy()->subMonth()->format('Y-m')])) }}">{{ __('messages.admin.previous_month') }}</a>
            <h2>{{ $calendarMonth->translatedFormat('F Y') }}</h2>
            <a class="btn btn-ghost btn-small" href="{{ route('admin.bookings.index', array_merge(request()->except(['view', 'month']), ['view' => 'calendar', 'month' => $calendarMonth->copy()->addMonth()->format('Y-m')])) }}">{{ __('messages.admin.next_month') }}</a>
        </div>
        @php
            $agendaGroups = $calendarReservations
                ->filter(fn ($booking) => $booking->check_in->isSameMonth($calendarMonth))
                ->groupBy(fn ($booking) => $booking->check_in->toDateString());
        @endphp
        <div class="reservation-mobile-agenda">
            @forelse ($agendaGroups as $date => $dayBookings)
                <section class="reservation-mobile-agenda-day">
                    <h3><time datetime="{{ $date }}">{{ \Carbon\Carbon::parse($date)->translatedFormat('l d M') }}</time><span>{{ $dayBookings->count() }}</span></h3>
                    @foreach ($dayBookings as $booking)
                        <a class="reservation-mobile-agenda-card" href="{{ route('admin.reservations.show', $booking) }}">
                            <span>
                                <strong>{{ $booking->guest?->full_name ?: $booking->email ?: __('messages.imports.anonymous_guest') }}</strong>
                                <small>{{ $booking->property?->name }} · {{ $booking->check_in->translatedFormat('d M') }} → {{ $booking->check_out->translatedFormat('d M') }}</small>
                            </span>
                            <x-badge variant="{{ in_array($booking->status, ['confirmed', 'checked_in'], true) ? 'success' : 'warning' }}" size="sm">{{ __('messages.admin.status_' . $booking->status) }}</x-badge>
                        </a>
                    @endforeach
                </section>
            @empty
                <p class="admin-table-empty">{{ __('messages.admin.no_reservations') }}</p>
            @endforelse
        </div>
        <div class="reservation-calendar-scroll">
            <div class="reservation-calendar-grid">
                @foreach ($calendarDays->take(7) as $weekday)
                    <div class="reservation-calendar-weekday">{{ $weekday->translatedFormat('D') }}</div>
                @endforeach
                @foreach ($calendarDays as $day)
                    <section class="reservation-calendar-day {{ $day->month === $calendarMonth->month ? '' : 'is-outside-month' }}">
                        <time datetime="{{ $day->toDateString() }}">{{ $day->day }}</time>
                        @foreach ($calendarReservations as $booking)
                            @if ($booking->check_in->lte($day) && $booking->check_out->gt($day))
                                @php
                                    $calendarColor = $calendarColorIndexes->get($booking->id, 0);
                                    $dynamicHue = fmod($calendarColor * 137.508, 360);
                                @endphp
                                <a class="reservation-calendar-item color-{{ $calendarColor % 24 }} {{ $booking->status === 'cancelled' ? 'is-cancelled' : ($booking->status === 'no_show' ? 'is-no-show' : '') }}"
                                    @if ($calendarColor >= 24) style="border-left-color:hsl({{ $dynamicHue }} 45% 38%);background:hsl({{ $dynamicHue }} 55% 94%);color:hsl({{ $dynamicHue }} 45% 25%)" @endif
                                    href="{{ route('admin.reservations.show', $booking) }}">
                                    <strong>{{ $booking->guest?->full_name ?? $booking->email ?? __('messages.imports.anonymous_guest') }}</strong>
                                    <span>{{ $booking->property?->name }}</span>
                                </a>
                            @endif
                        @endforeach
                    </section>
                @endforeach
            </div>
        </div>
    </section>
@else
<!-- Bookings Table -->
    <div class="booking-mobile-list">
        @forelse ($bookings as $booking)
            @php
                $mobileStatusColors = [
                    'unconfirmed' => 'warning', 'pending' => 'warning', 'pending_payment' => 'warning',
                    'pending_validation' => 'warning', 'confirmed' => 'success', 'cancelled' => 'error',
                    'no_show' => 'error', 'completed' => 'info', 'checked_in' => 'success',
                ];
            @endphp
            <article class="booking-mobile-card">
                <div class="booking-mobile-card-top">
                    <div>
                        <h3>{{ $booking->guest?->full_name ?: $booking->email ?: __('messages.imports.anonymous_guest') }}</h3>
                        <p>{{ $booking->property?->name ?? __('messages.common.not_available') }}</p>
                    </div>
                    <x-badge variant="{{ $mobileStatusColors[$booking->status] ?? 'neutral' }}" size="sm">{{ __('messages.admin.status_' . $booking->status) }}</x-badge>
                </div>
                <div class="booking-mobile-facts">
                    <span><b>{{ $booking->check_in->translatedFormat('d M') }}</b> → {{ $booking->check_out->translatedFormat('d M') }}</span>
                    <span>{{ trans_choice('messages.mobile_host.nights', $booking->check_in->diffInDays($booking->check_out), ['count' => $booking->check_in->diffInDays($booking->check_out)]) }}</span>
                    <strong>
                        @if ($booking->isImported())
                            @include('admin.reservations.partials.price', ['reservation' => $booking])
                        @else
                            {{ $booking->total_amount !== null ? number_format((float) $booking->total_amount, 0, ',', ' ') . ' ' . $booking->currency : __('messages.common.to_be_announced') }}
                        @endif
                    </strong>
                </div>
                <div class="booking-mobile-meta">
                    <small>{{ $booking->reservation_ref }}</small>
                    @if ($booking->isImported())<span>@include('admin.reservations.partials.import-badges', ['reservation' => $booking])</span>@endif
                </div>
                <div class="booking-mobile-actions">
                    @if ($booking->guest?->phone)
                        <a class="btn btn-ghost btn-small booking-mobile-icon" href="tel:{{ preg_replace('/[^0-9+]/', '', $booking->guest->phone) }}" aria-label="{{ __('messages.admin.phone') }}">☎</a>
                    @endif
                    <a class="btn btn-primary btn-small" href="{{ route('admin.reservations.show', $booking) }}">{{ __('messages.admin.view') }}</a>
                    @if (auth()->user()?->canCreateReservations())
                        <a class="btn btn-ghost btn-small" href="{{ route('admin.reservations.edit', $booking) }}">{{ __('messages.admin.edit') }}</a>
                    @endif
                </div>
            </article>
        @empty
            <div class="admin-table-empty"><p>{{ __('messages.admin.no_reservations') }}</p></div>
        @endforelse
    </div>
    <div class="admin-table-wrap" tabindex="0" role="region" aria-label="{{ __('messages.admin.reservations') }}">
        <table class="admin-table booking-reservations-table">
        <thead>
            <tr>
                <th>{{ __('messages.admin.property') }}</th>
                <th>{{ __('messages.admin.guest') }}</th>
                <th>{{ __('messages.admin.check_in') }}</th>
                <th>{{ __('messages.admin.check_out') }}</th>
                <th>{{ __('messages.admin.nights') }}</th>
                <th>{{ __('messages.admin.total') }}</th>
                <th>{{ __('messages.admin.status') }}</th>
                <th style="text-align: right;">{{ __('messages.admin.actions') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($bookings as $booking)
                <tr>
                    <td data-label="{{ __('messages.admin.property') }}"><strong>{{ $booking->property?->name ?? __('messages.common.not_available') }}</strong><div class="rsv-muted">{{ $booking->reservation_ref }}</div></td>
                    <td data-label="{{ __('messages.admin.guest') }}">
                        {{ $booking->guest?->full_name ?? $booking->email ?? __('messages.common.not_available') }}
                        @if ($booking->isImported())<div>@include('admin.reservations.partials.import-badges', ['reservation' => $booking])</div>@endif
                    </td>
                    <td data-label="{{ __('messages.admin.check_in') }}">{{ $booking->check_in->translatedFormat('d M Y') }}</td>
                    <td data-label="{{ __('messages.admin.check_out') }}">{{ $booking->check_out->translatedFormat('d M Y') }}</td>
                    <td data-label="{{ __('messages.admin.nights') }}" class="text-center">{{ $booking->check_in->diffInDays($booking->check_out) }}</td>
                    <td data-label="{{ __('messages.admin.total') }}" class="font-semibold">
                        @if ($booking->isImported())
                            @include('admin.reservations.partials.price', ['reservation' => $booking])
                        @else
                            {{ $booking->total_amount !== null ? number_format((float) $booking->total_amount, 2) . ' ' . ($booking->currency ?: $booking->property?->currency ?? 'XOF') : __('messages.common.to_be_announced') }}
                        @endif
                    </td>
                    <td data-label="{{ __('messages.admin.status') }}">
                        @php
                            $statusColors = [
                                'unconfirmed' => 'warning',
                                'pending' => 'warning',
                                'pending_payment' => 'warning',
                                'pending_validation' => 'warning',
                                'confirmed' => 'success',
                                'cancelled' => 'error',
                                'no_show' => 'error',
                                'completed' => 'info',
                                'checked_in' => 'success',
                            ];
                        @endphp
                        <x-badge variant="{{ $statusColors[$booking->status] ?? 'neutral' }}" size="sm">
                            {{ __('messages.admin.status_' . $booking->status, [], app()->getLocale()) }}
                        </x-badge>
                    </td>
                    <td data-label="{{ __('messages.admin.actions') }}" style="text-align: right;">
                        <div class="admin-row-actions">
                            <x-button tag="a" href="/admin/bookings/{{ $booking->id }}" variant="ghost" size="sm" class="btn-icon" title="{{ __('messages.admin.view') }}" aria-label="{{ __('messages.admin.view') }}">
                                <svg class="icon" fill="currentColor" viewBox="0 0 24 24">
                                    <path d="M12 15a3 3 0 100-6 3 3 0 000 6z" />
                                    <path fill-rule="evenodd" d="M1.646 4.646a.5.5 0 01.708 0L12 14.293l9.646-9.647a.5.5 0 11.708.708l-10 10a.5.5 0 01-.708 0l-10-10a.5.5 0 010-.708z" clip-rule="evenodd" />
                                </svg>
                            </x-button>

                            <x-button tag="a" href="/admin/bookings/{{ $booking->id }}/edit" variant="ghost" size="sm" class="btn-icon" title="{{ __('messages.admin.edit') }}" aria-label="{{ __('messages.admin.edit') }}">
                                <svg class="icon" fill="currentColor" viewBox="0 0 24 24">
                                    <path d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931zm0 0L19.5 7.125M18 9l-6.455 6.456M9 9l6 6" />
                                </svg>
                            </x-button>

                            @if (auth()->user()->isAdmin() && ! $booking->isImported())
                                <form method="POST" action="{{ route('admin.reservations.destroy', $booking) }}" data-confirm-message="{{ __('messages.admin.delete_reservation_confirmation') }}" style="display: inline;">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-danger btn-sm btn-icon" title="{{ __('messages.admin.delete_reservation') }}" aria-label="{{ __('messages.admin.delete_reservation') }}">
                                        <svg class="icon" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path fill-rule="evenodd" d="M9 3.75A2.25 2.25 0 0 1 11.25 1.5h1.5A2.25 2.25 0 0 1 15 3.75V5h3.75a.75.75 0 0 1 0 1.5h-.66l-.72 12.03A3.75 3.75 0 0 1 13.63 22H10.37a3.75 3.75 0 0 1-3.74-3.47L5.91 6.5h-.66a.75.75 0 0 1 0-1.5H9V3.75ZM10.5 5h3V3.75a.75.75 0 0 0-.75-.75h-1.5a.75.75 0 0 0-.75.75V5Zm-2.09 1.5.72 11.94a2.25 2.25 0 0 0 2.24 2.06h1.26a2.25 2.25 0 0 0 2.24-2.06l.72-11.94H8.41Z" clip-rule="evenodd" />
                                        </svg>
                                    </button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="admin-table-empty">
                        <p>{{ __('messages.admin.no_reservations') }}</p>
                    </td>
                </tr>
            @endforelse
        </tbody>
        </table>
    </div>

    @if ($bookings->hasPages())
        <div class="card-footer" style="justify-content: center;">
            {{ $bookings->links() }}
        </div>
    @endif
@endif
    </div>
</x-card>
@endsection
