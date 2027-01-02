<?php

namespace App\Support;

use App\Models\CleaningVisit;
use App\Models\Reservation;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class ConciergeDailyMetrics
{
    public static function make(Collection $reservations, Collection $cleanings, CarbonInterface $date, ?int $tenantId): array
    {
        $expectedArrivals = $reservations->filter(fn (Reservation $reservation) => $reservation->check_in->isSameDay($date))->count();
        $completedArrivals = $reservations->filter(fn (Reservation $reservation) => $reservation->check_in->isSameDay($date) && $reservation->arrived_at)->count();
        $expectedDepartures = $reservations->filter(fn (Reservation $reservation) => $reservation->check_out->isSameDay($date))->count();
        $completedDepartures = $reservations->filter(fn (Reservation $reservation) => $reservation->check_out->isSameDay($date) && $reservation->departed_at)->count();
        $completedCleanings = $cleanings->filter(fn (CleaningVisit $visit) => $visit->status === 'completed')->count();
        $paymentCollectionsDue = Reservation::query()
            ->whereNotNull('payment_due_at')
            ->whereDate('payment_due_at', $date->toDateString())
            ->when($tenantId, fn ($query) => $query->whereHas('property.establishment', fn ($establishment) => $establishment->where('tenant_id', $tenantId)))
            ->count();
        $arrivalIds = $reservations
            ->filter(fn (Reservation $reservation) => $reservation->check_in->isSameDay($date) && $reservation->arrived_at)
            ->pluck('id');
        $withEvidence = Reservation::query()
            ->whereIn('id', $arrivalIds)
            ->whereHas('handoverDocuments', fn ($query) => $query->where('stage', 'arrival')->where('category', 'meter'))
            ->whereHas('handoverDocuments', fn ($query) => $query->where('stage', 'arrival')->where('category', 'signed_contract'))
            ->count();

        return [
            ['key' => 'checkins', 'label' => __('messages.concierge.metrics_checkins'), 'completed' => $completedArrivals, 'total' => $expectedArrivals],
            ['key' => 'checkouts', 'label' => __('messages.concierge.metrics_checkouts'), 'completed' => $completedDepartures, 'total' => $expectedDepartures],
            ['key' => 'cleanings', 'label' => __('messages.concierge.metrics_cleanings'), 'completed' => $completedCleanings, 'total' => $cleanings->count()],
            ['key' => 'evidence', 'label' => __('messages.concierge.metrics_evidence'), 'completed' => $withEvidence, 'total' => $completedArrivals],
            ['key' => 'payments', 'label' => __('messages.concierge.metrics_payments'), 'completed' => 0, 'total' => $paymentCollectionsDue],
        ];
    }
}
