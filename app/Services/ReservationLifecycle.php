<?php

namespace App\Services;

use App\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class ReservationLifecycle
{
    private const TRANSITIONS = [
        'unconfirmed' => ['pending_payment', 'confirmed', 'checked_in', 'cancelled', 'no_show'],
        'pending' => ['pending_payment', 'pending_validation', 'confirmed', 'cancelled'],
        'pending_payment' => ['pending_validation', 'unconfirmed', 'confirmed', 'cancelled'],
        'pending_validation' => ['pending_payment', 'unconfirmed', 'confirmed', 'cancelled'],
        'payment_failed' => ['pending_payment', 'cancelled'],
        'confirmed' => ['checked_in', 'completed', 'cancelled', 'no_show'],
        'checked_in' => ['completed', 'cancelled'],
        'completed' => [],
        'cancelled' => ['unconfirmed', 'pending_payment', 'confirmed'],
        'no_show' => ['unconfirmed', 'checked_in', 'confirmed'],
    ];

    public function assertTransition(Reservation $reservation, string $nextStatus, AvailabilityService $availability): void
    {
        $currentStatus = (string) $reservation->status;
        if ($currentStatus === $nextStatus) {
            return;
        }

        if (! in_array($nextStatus, self::TRANSITIONS[$currentStatus] ?? [], true)) {
            throw ValidationException::withMessages([
                'status' => __('messages.errors.reservation_invalid_transition'),
            ]);
        }

        if (in_array($currentStatus, ['cancelled', 'no_show'], true)) {
            $property = $reservation->property()->with('establishment')->firstOrFail();
            if (! $availability->isAvailable(
                $property,
                Carbon::parse($reservation->check_in),
                Carbon::parse($reservation->check_out),
                $reservation->id,
            )) {
                throw ValidationException::withMessages([
                    'status' => __('messages.errors.property_unavailable'),
                ]);
            }
        }
    }
}
