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
</style>
@endpush

@section('content')
<div class="admin-page-header">
    <h1 class="admin-page-title">{{ __('messages.imports.arrivals_title') }}</h1>
    <p class="admin-page-description">{{ __('messages.imports.arrivals_description') }}</p>
</div>

@if (session('status'))
    <div class="form-alert form-alert-success" role="status">{{ session('status') }}</div>
@endif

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
                                    <td data-label="{{ __('messages.imports.price') }}">@include('admin.reservations.partials.price')</td>
                                    <td data-label="{{ __('messages.imports.presence') }}">
                                        @if ($reservation->isImported())
                                            @include('admin.reservations.partials.arrival-actions')
                                        @else
                                            {{ __('messages.admin.status_' . $reservation->status) }}
                                        @endif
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
