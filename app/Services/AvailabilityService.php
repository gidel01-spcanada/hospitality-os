<?php

namespace App\Services;

use App\Models\AdminAvailabilityBlock;
use App\Models\ExternalCalendarEvent;
use App\Models\Property;
use App\Models\Reservation;
use Carbon\Carbon;

class AvailabilityService
{
    private const PENDING_HOLD_HOURS = 48;

    public function isAvailable(
        Property $property,
        Carbon $checkIn,
        Carbon $checkOut,
        ?int $ignoreReservationId = null,
        bool $ignoreExternalCalendarConflicts = false,
    ): bool
    {
        if ($checkOut->lte($checkIn) || $checkIn->diffInDays($checkOut) < max(1, (int) $property->minimum_stay)) {
            return false;
        }

        $conflicts = Reservation::query()
            ->native()
            ->where('property_id', $property->id)
            ->whereNotIn('status', ['cancelled', 'no_show'])
            ->where(function ($query): void {
                $query->whereNotIn('status', ['pending', 'pending_payment', 'payment_failed'])
                    ->orWhere('created_at', '>=', now()->subHours(self::PENDING_HOLD_HOURS));
            })
            ->when($ignoreReservationId, fn ($query) => $query->where('id', '!=', $ignoreReservationId))
            ->whereDate('check_in', '<', $checkOut->toDateString())
            ->whereDate('check_out', '>', $checkIn->toDateString())
            ->exists();

        if ($conflicts) {
            return false;
        }

        if (! $ignoreExternalCalendarConflicts && $this->hasExternalCalendarConflict($property, $checkIn, $checkOut)) {
            return false;
        }

        return ! AdminAvailabilityBlock::query()
            ->where('property_id', $property->id)
            ->whereDate('start_date', '<', $checkOut->toDateString())
            ->whereDate('end_date', '>', $checkIn->toDateString())
            ->exists();
    }

    public function hasExternalCalendarConflict(Property $property, Carbon $checkIn, Carbon $checkOut): bool
    {
        $hasStaleFeed = $property->calendarFeeds()
            ->where('is_enabled', true)
            ->where(function ($query): void {
                $query->whereNull('last_successful_sync_at')
                    ->orWhere('last_successful_sync_at', '<=', now()->subHour());
            })
            ->exists();

        if ($hasStaleFeed) {
            return true;
        }

        return ExternalCalendarEvent::query()
            ->whereHas('feed', fn ($query) => $query->where('property_id', $property->id)->where('is_enabled', true))
            ->whereDate('start_date', '<', $checkOut->toDateString())
            ->whereDate('end_date', '>', $checkIn->toDateString())
            ->exists();
    }
}
