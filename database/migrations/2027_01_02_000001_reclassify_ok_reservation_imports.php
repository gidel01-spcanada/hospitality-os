<?php

use App\Models\Reservation;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Reservation::query()
            ->whereIn('source', ['booking', 'airbnb'])
            ->where('status', 'confirmed')
            ->whereNotNull('external_status')
            ->orderBy('id')
            ->chunkById(100, function ($reservations): void {
                $ids = $reservations
                    ->filter(fn (Reservation $reservation) => strtolower(trim((string) $reservation->external_status)) === 'ok')
                    ->pluck('id');

                if ($ids->isNotEmpty()) {
                    Reservation::query()->whereIn('id', $ids)->update(['status' => 'unconfirmed']);
                }
            });
    }

    public function down(): void
    {
        // The prior confirmed state cannot be distinguished from a deliberate confirmation.
    }
};
