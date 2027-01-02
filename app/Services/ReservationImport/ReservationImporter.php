<?php

namespace App\Services\ReservationImport;

use App\Models\CleaningVisit;
use App\Models\ExternalCalendarFeed;
use App\Models\ImportListingMapping;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\ReservationImport;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Previews and applies parsed CSV rows. The preview and the apply step share the same analysis. */
class ReservationImporter
{
    /** Properties of the user's tenant; hosts are limited to their assigned establishments. */
    public function properties(User $user): Collection
    {
        return Property::query()
            ->whereHas('establishment', fn ($query) => $query->where('tenant_id', $user->tenant_id))
            ->when($user->isHost(), fn ($query) => $query->whereIn('establishment_id', $user->establishments()->pluck('establishments.id')))
            ->orderBy('name')
            ->get()
            ->keyBy('id');
    }

    /** @return array<string, int> listing name => property id */
    public function mappings(string $source, User $user): array
    {
        return ImportListingMapping::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('source', $source)
            ->pluck('property_id', 'listing_name')
            ->all();
    }

    /** @param array<string, int|string|null> $choices listing name => property id */
    public function saveMappings(array $choices, string $source, User $user): void
    {
        $properties = $this->properties($user);
        $current = $this->mappings($source, $user);

        foreach ($choices as $listing => $propertyId) {
            // A host cannot take over a listing that points at a property they do not manage.
            if (! $propertyId || ! $properties->has((int) $propertyId)
                || (isset($current[$listing]) && ! $properties->has($current[$listing]))) {
                continue;
            }
            ImportListingMapping::query()->updateOrCreate(
                ['tenant_id' => $user->tenant_id, 'source' => $source, 'listing_name' => (string) $listing],
                ['property_id' => (int) $propertyId],
            );
        }
    }

    public function preview(array $rows, string $source, User $user): Collection
    {
        $properties = $this->properties($user);
        $mappings = $this->mappings($source, $user);
        $synced = ExternalCalendarFeed::query()
            ->whereIn('property_id', $properties->keys())
            ->where('is_enabled', true)
            ->whereNull('last_sync_error')
            ->whereNotNull('last_successful_sync_at')
            ->pluck('property_id')
            ->flip();

        return collect($rows)->map(function (array $row) use ($source, $properties, $mappings, $synced): array {
            $item = $this->analyze($row, $source, $properties, $mappings);
            $item['calendar_warning'] = $item['property'] !== null && ! $synced->has($item['property']->id);

            return $item;
        });
    }

    /** @param array<string, string> $choices external reference => "create" or the id of the reservation to link */
    public function apply(array $rows, string $source, User $user, string $filename, array $choices = []): ReservationImport
    {
        return DB::transaction(function () use ($rows, $source, $user, $filename, $choices): ReservationImport {
            $properties = $this->properties($user);
            $mappings = $this->mappings($source, $user);
            $summary = ['created' => 0, 'updated' => 0, 'linked' => 0, 'unchanged' => 0, 'held' => []];

            foreach ($rows as $row) {
                $item = $this->analyze($row, $source, $properties, $mappings);
                $choice = (string) ($choices[$row['external_ref']] ?? '');

                if ($item['action'] === 'duplicate') {
                    if ($choice === 'create') {
                        $this->create($row, $source, $item['property'], 'possible_duplicate');
                        $summary['created']++;

                        continue;
                    }
                    $linked = $item['candidates']->firstWhere('id', (int) $choice);
                    if ($linked) {
                        $this->link($linked, $row, $source, $item['property']);
                        $summary['linked']++;

                        continue;
                    }
                    $item['reason'] = 'possible_duplicate';
                }

                match ($item['action']) {
                    'create' => $this->create($row, $source, $item['property']),
                    'update', 'unchanged' => $this->update($item['reservation'], $row, $item),
                    default => $summary['held'][] = [
                        'line' => $row['line'], 'reference' => $row['external_ref'], 'reason' => $item['reason'],
                    ],
                };
                $key = ['create' => 'created', 'update' => 'updated', 'unchanged' => 'unchanged'][$item['action']] ?? null;
                if ($key) {
                    $summary[$key]++;
                }
            }

            return ReservationImport::query()->create([
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'source' => $source,
                'filename' => mb_substr($filename, 0, 191),
                'summary' => $summary,
            ]);
        });
    }

    private function analyze(array $row, string $source, Collection $properties, array $mappings): array
    {
        $item = [
            'row' => $row, 'action' => 'held', 'reason' => $row['error'], 'property' => null,
            'reservation' => null, 'changes' => [], 'candidates' => collect(),
        ];
        if ($row['error']) {
            return $item;
        }

        $propertyId = $mappings[$row['listing']] ?? null;
        if (! $propertyId) {
            return ['reason' => 'unmapped'] + $item;
        }
        $property = $properties->get($propertyId);
        $existing = Reservation::query()->with('guest')
            ->where('source', $source)->where('external_ref', $row['external_ref'])->first();
        if (! $property || ($existing && ! $properties->has($existing->property_id))) {
            return ['reason' => 'not_allowed'] + $item;
        }
        $item['property'] = $property;

        if ($existing) {
            $changes = $this->changes($existing, $row, $property);

            return ['action' => $changes ? 'update' : 'unchanged', 'reservation' => $existing, 'changes' => $changes] + $item;
        }

        $candidates = Reservation::query()->with('guest')
            ->where('property_id', $property->id)
            ->whereNull('external_ref')
            ->whereNotIn('status', ['cancelled', 'no_show'])
            ->whereDate('check_in', $row['check_in'])
            ->whereDate('check_out', $row['check_out'])
            ->get();

        if ($candidates->isNotEmpty()) {
            // Linking locks payment actions, so reservations with money recorded cannot be linked.
            $linkable = $candidates->reject(fn (Reservation $candidate) => $candidate->paymentAttempts()->exists()
                || $candidate->receipts()->exists())->values();

            return ['action' => 'duplicate', 'candidates' => $linkable] + $item;
        }

        return ['action' => 'create'] + $item;
    }

    /** @return array<string, array{0: mixed, 1: mixed}> */
    private function changes(Reservation $reservation, array $row, Property $property): array
    {
        $old = [
            'property_id' => (int) $reservation->property_id,
            'guest_name' => (string) $reservation->guest?->full_name,
            'check_in' => $reservation->check_in->toDateString(),
            'check_out' => $reservation->check_out->toDateString(),
            'adults' => (int) $reservation->adults,
            'children' => (int) $reservation->children,
            'infants' => (int) $reservation->infants,
            'status' => $reservation->status,
        ];
        $new = [
            'property_id' => (int) $property->id,
            'guest_name' => $row['guest_name'] !== '' ? $row['guest_name'] : $old['guest_name'],
            'check_in' => $row['check_in'],
            'check_out' => $row['check_out'],
            'adults' => $row['adults'],
            'children' => $row['children'],
            'infants' => $row['infants'],
            'status' => $this->nextStatus($reservation->status, $row['status']),
        ];
        if ($row['amount'] !== null) {
            $old['price'] = $reservation->price_provided ? $reservation->total_amount . ' ' . $reservation->currency : null;
            $new['price'] = $row['amount'] . ' ' . $row['currency'];
        }
        // The file only fills an empty phone number; a number entered by staff is never replaced.
        if ($row['phone'] && blank($reservation->guest?->phone)) {
            $old['phone'] = null;
            $new['phone'] = $row['phone'];
        }

        $changes = [];
        foreach ($new as $field => $value) {
            if ($old[$field] !== $value) {
                $changes[$field] = [$old[$field], $value];
            }
        }

        return $changes;
    }

    private function nextStatus(string $current, string $imported): string
    {
        if ($imported === 'unconfirmed') {
            return $current;
        }

        return $imported === 'confirmed' && in_array($current, ['completed', 'checked_in'], true) ? $current : $imported;
    }

    private function create(array $row, string $source, Property $property, ?string $reviewReason = null): void
    {
        $guest = $this->newGuest($row);

        Reservation::query()->create($this->attributes($row, $property) + [
            'source' => $source,
            'external_ref' => $row['external_ref'],
            'guest_id' => $guest->id,
            'reservation_ref' => 'AFK-' . strtoupper(Str::random(6)) . '-' . now()->format('ymd'),
            'status' => $row['status'],
            'needs_review_reason' => $reviewReason,
            'last_imported_at' => now(),
        ]);
    }

    private function link(Reservation $reservation, array $row, string $source, Property $property): void
    {
        $guest = $this->newGuest($row, $reservation->guest);
        $reservation->priceLines()->delete();
        $reservation->update($this->attributes($row, $property) + [
            'source' => $source,
            'external_ref' => $row['external_ref'],
            'guest_id' => $guest->id,
            'status' => $this->nextStatus($reservation->status, $row['status']),
            'last_imported_at' => now(),
            'import_changed_at' => now(),
        ]);
    }

    /** Each imported reservation gets its own guest record, so anonymous or repeat guests are never merged. */
    private function newGuest(array $row, ?ReservationGuest $previous = null): ReservationGuest
    {
        return ReservationGuest::query()->create([
            'full_name' => $row['guest_name'] !== '' ? $row['guest_name'] : __('messages.imports.anonymous_guest'),
            'email' => $previous?->email,
            'phone' => $previous?->phone ?: $row['phone'],
            'country' => $previous?->country,
        ]);
    }

    private function attributes(array $row, Property $property): array
    {
        $amount = $row['amount'] ?? 0;

        return [
            'property_id' => $property->id,
            'external_status' => $row['external_status'],
            'check_in' => $row['check_in'],
            'check_out' => $row['check_out'],
            'adults' => $row['adults'],
            'children' => $row['children'],
            'infants' => $row['infants'],
            'currency' => $row['currency'] ?? ($property->currency ?: 'XOF'),
            'subtotal' => $amount,
            'fees' => 0,
            'taxes' => 0,
            'total_amount' => $amount,
            'price_provided' => $row['amount'] !== null,
        ];
    }

    private function update(Reservation $reservation, array $row, array $item): void
    {
        $changes = $item['changes'];
        $attributes = [
            'external_status' => $row['external_status'],
            'last_imported_at' => now(),
            'import_changed_at' => $changes ? now() : null,
        ];
        foreach (['property_id', 'check_in', 'check_out', 'adults', 'children', 'infants', 'status'] as $field) {
            if (isset($changes[$field])) {
                $attributes[$field] = $changes[$field][1];
            }
        }
        if (isset($changes['price'])) {
            $attributes += [
                'subtotal' => $row['amount'], 'total_amount' => $row['amount'],
                'currency' => $row['currency'], 'price_provided' => true,
            ];
        }
        if (($changes['status'][1] ?? null) === 'cancelled' && $reservation->arrived_at) {
            $attributes['needs_review_reason'] = 'cancelled_after_arrival';
        }

        if (isset($changes['guest_name']) || isset($changes['phone'])) {
            $guest = $reservation->guest ?: $this->newGuest($row);
            $guest->update([
                'full_name' => $changes['guest_name'][1] ?? $guest->full_name,
                'phone' => $changes['phone'][1] ?? $guest->phone,
            ]);
            $attributes['guest_id'] = $guest->id;
        }

        $reservation->update($attributes);
        $this->syncCleaningVisits($reservation, $changes);
    }

    private function syncCleaningVisits(Reservation $reservation, array $changes): void
    {
        if (! array_intersect_key($changes, array_flip(['property_id', 'check_out', 'status']))) {
            return;
        }

        CleaningVisit::query()
            ->where('reservation_id', $reservation->id)
            ->where('status', 'scheduled')
            ->get()
            ->each(function (CleaningVisit $visit) use ($reservation, $changes): void {
                if ($reservation->status === 'cancelled') {
                    $visit->update(['status' => 'cancelled']);

                    return;
                }
                $attributes = ['property_id' => $reservation->property_id];
                if (isset($changes['check_out'])) {
                    $attributes['scheduled_at'] = $reservation->check_out->copy()->setTimeFrom($visit->scheduled_at);
                }
                $visit->update($attributes);
            });
    }
}
