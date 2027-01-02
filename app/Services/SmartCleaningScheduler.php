<?php

namespace App\Services;

use App\Models\CleaningVisit;
use App\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class SmartCleaningScheduler
{
    public function schedule(
        Collection $reservations,
        string $timing,
        int $createdBy,
        ?string $assignee = null,
        int $durationMinutes = 90,
        int $bufferMinutes = 120,
    ): array {
        $assignee = trim($assignee ?: $this->defaultAssignee($reservations));
        $created = collect();
        $skipped = collect();

        $reservations
            ->filter(fn (Reservation $reservation) => in_array($reservation->status, ['unconfirmed', 'pending', 'pending_payment', 'pending_validation', 'confirmed', 'checked_in', 'completed'], true))
            ->sortBy(fn (Reservation $reservation) => $this->anchor($reservation, $timing, $bufferMinutes)->timestamp)
            ->groupBy(fn (Reservation $reservation) => $this->anchor($reservation, $timing, $bufferMinutes)->toDateString())
            ->each(function (Collection $dayReservations) use ($timing, $createdBy, $assignee, $durationMinutes, $bufferMinutes, $created, $skipped): void {
                $candidate = $dayReservations->min(fn (Reservation $reservation) => $this->anchor($reservation, $timing, $bufferMinutes)->timestamp);
                $candidate = Carbon::createFromTimestamp($candidate);

                foreach ($dayReservations->sortBy(fn (Reservation $reservation) => $this->anchor($reservation, $timing, $bufferMinutes)->timestamp) as $reservation) {
                    if (CleaningVisit::query()->where('reservation_id', $reservation->id)->where('status', '!=', 'cancelled')->exists()) {
                        $skipped->push($reservation->id);
                        continue;
                    }

                    $preferred = $this->anchor($reservation, $timing, $bufferMinutes);
                    $start = $candidate->greaterThan($preferred) ? $candidate : $preferred;
                    $start = $this->nextAvailableSlot($assignee, $start, $durationMinutes);
                    $created->push(CleaningVisit::query()->create([
                        'property_id' => $reservation->property_id,
                        'reservation_id' => $reservation->id,
                        'created_by' => $createdBy,
                        'assignee_name' => $assignee,
                        'scheduled_at' => $start,
                        'duration_minutes' => $durationMinutes,
                        'status' => 'scheduled',
                        'instructions' => $timing === 'before_checkin'
                            ? __('messages.cleaning.quick_instruction_before', ['reference' => $reservation->reservation_ref])
                            : __('messages.cleaning.quick_instruction_after', ['reference' => $reservation->reservation_ref]),
                    ]));
                    $candidate = $start->copy()->addMinutes($durationMinutes);
                }
            });

        return ['created' => $created, 'skipped' => $skipped];
    }

    private function anchor(Reservation $reservation, string $timing, int $bufferMinutes): Carbon
    {
        return $timing === 'before_checkin'
            ? $reservation->check_in->copy()->setTime(9, 0)->subMinutes($bufferMinutes)
            : $reservation->check_out->copy()->setTime(11, 0);
    }

    private function nextAvailableSlot(string $assignee, Carbon $start, int $durationMinutes): Carbon
    {
        $candidate = $start->copy();
        while (true) {
            $end = $candidate->copy()->addMinutes($durationMinutes);
            $conflict = CleaningVisit::query()
                ->where('status', '!=', 'cancelled')
                ->whereRaw('LOWER(TRIM(assignee_name)) = ?', [mb_strtolower($assignee)])
                ->whereBetween('scheduled_at', [$candidate->copy()->subDay(), $end])
                ->get()
                ->filter(fn (CleaningVisit $visit) => $visit->scheduled_at->lt($end) && $visit->scheduled_at->copy()->addMinutes($visit->duration_minutes)->gt($candidate))
                ->sortBy('scheduled_at')
                ->first();
            if (! $conflict) {
                return $candidate;
            }
            $candidate = $conflict->scheduled_at->copy()->addMinutes($conflict->duration_minutes);
        }
    }

    private function defaultAssignee(Collection $reservations): string
    {
        $propertyIds = $reservations->pluck('property_id')->filter()->unique();
        return CleaningVisit::query()
            ->whereIn('property_id', $propertyIds)
            ->whereNotNull('assignee_name')
            ->latest('scheduled_at')
            ->value('assignee_name') ?: __('messages.cleaning.default_team');
    }
}
