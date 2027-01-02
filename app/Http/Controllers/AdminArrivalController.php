<?php

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminArrivalController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $tenantId = app(\App\Support\CurrentTenant::class)->id();
        $displayCurrency = $request->validate([
            'display_currency' => ['nullable', 'in:local,international'],
        ])['display_currency'] ?? 'local';
        if ($user->isConciergeMode()) {
            $displayCurrency = 'local';
        }
        $today = today();
        $end = $today->copy()->addDays(7);
        $occupancyDate = Carbon::parse($request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ])['date'] ?? $today->toDateString());

        $query = Reservation::query()
            ->with(['property', 'guest', 'arrivedBy', 'departedBy'])
            ->whereIn('status', ['unconfirmed', 'confirmed', 'checked_in', 'completed'])
            ->when(! $user->isPlatformAdmin(), fn ($query) => $query->whereHas(
                'property.establishment',
                fn ($establishments) => $establishments->where('tenant_id', $tenantId),
            ))
            ->when($user->isHost(), fn ($query) => $query->whereHas('property', fn ($inner) => $inner->whereIn('establishment_id', $user->establishments()->pluck('establishments.id'))));

        $movements = fn (string $column) => (clone $query)
            ->whereDate($column, '>=', $today->toDateString())
            ->whereDate($column, '<=', $end->toDateString())
            ->orderBy($column)
            ->get();

        $periods = fn ($reservations, string $column) => [
            'today' => $reservations->filter(fn ($reservation) => $reservation->{$column}->isSameDay($today)),
            'tomorrow' => $reservations->filter(fn ($reservation) => $reservation->{$column}->isSameDay($today->copy()->addDay())),
            'next_days' => $reservations->filter(fn ($reservation) => $reservation->{$column}->gt($today->copy()->addDay())),
        ];

        $occupancyProperties = Property::query()
            ->when(! $user->isPlatformAdmin(), fn ($properties) => $properties->whereHas(
                'establishment',
                fn ($establishments) => $establishments->where('tenant_id', $tenantId),
            ))
            ->when($user->isHost(), fn ($properties) => $properties->whereIn('establishment_id', $user->establishments()->pluck('establishments.id')))
            ->with(['reservations' => fn ($reservations) => $reservations
                ->with('guest')
                ->whereIn('status', ['confirmed', 'checked_in', 'completed'])
                ->whereDate('check_in', '<=', $occupancyDate->toDateString())
                ->whereDate('check_out', '>', $occupancyDate->toDateString())
                ->orderBy('check_in')])
            ->orderBy('name')
            ->get();
        $occupancyArrivals = (clone $query)
            ->whereDate('check_in', $occupancyDate->toDateString())
            ->get()
            ->keyBy('property_id');
        $occupancyDepartures = (clone $query)
            ->whereDate('check_out', $occupancyDate->toDateString())
            ->get()
            ->keyBy('property_id');

        return view('admin.arrivals.index', [
            'arrivals' => $periods($movements('check_in'), 'check_in'),
            'departures' => $periods($movements('check_out'), 'check_out'),
            'occupancyDate' => $occupancyDate,
            'occupancyProperties' => $occupancyProperties,
            'occupancyArrivals' => $occupancyArrivals,
            'occupancyDepartures' => $occupancyDepartures,
            'displayCurrency' => $displayCurrency,
        ]);
    }
}
