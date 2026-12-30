@extends('layouts.admin')

@section('title', __('messages.imports.arrivals_title'))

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
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th>{{ __('messages.admin.guest') }}</th>
                                <th>{{ __('messages.admin.property') }}</th>
                                <th>{{ __('messages.imports.stay') }}</th>
                                <th>{{ __('messages.imports.price') }}</th>
                                <th>{{ __('messages.imports.presence') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($reservations as $reservation)
                                <tr>
                                    <td>
                                        <a class="inline-link" href="{{ route('admin.reservations.show', $reservation) }}"><strong>{{ $reservation->guest?->full_name ?: ($reservation->email ?: __('messages.imports.anonymous_guest')) }}</strong></a>
                                        <div>{{ $reservation->guest?->phone }}</div>
                                        @include('admin.reservations.partials.import-badges')
                                    </td>
                                    <td>{{ $reservation->property?->name }}</td>
                                    <td>{{ $reservation->check_in->translatedFormat('d M') }} → {{ $reservation->check_out->translatedFormat('d M Y') }}<div>{{ __('messages.admin.travelers_summary', ['adults' => $reservation->adults, 'children' => $reservation->children, 'infants' => $reservation->infants]) }}</div></td>
                                    <td>@include('admin.reservations.partials.price')</td>
                                    <td>
                                        @if ($reservation->isImported())
                                            @include('admin.reservations.partials.arrival-actions')
                                        @else
                                            {{ __('messages.admin.status_' . $reservation->status) }}
                                        @endif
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
