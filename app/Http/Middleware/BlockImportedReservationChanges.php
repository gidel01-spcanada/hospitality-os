<?php

namespace App\Http\Middleware;

use App\Models\Reservation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Imported reservations are managed on their source platform. Deny by default: staff may read them
 * and use the routes below; anything else touching one is refused.
 */
class BlockImportedReservationChanges
{
    private const STAFF_WRITE_ROUTES = [
        'admin.reservations.update',
        'admin.bookings.update',
        'admin.reservations.notes.update',
        'admin.reservations.internal-notes.store',
        'admin.reservations.arrival.update',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $reservation = $request->route('reservation');

        if ($reservation instanceof Reservation && $reservation->isImported() && ! $request->routeIs('reviews.submit*')) {
            $allowed = $request->user()?->canManageReservations()
                && ($request->isMethodSafe() || $request->routeIs(...self::STAFF_WRITE_ROUTES));
            abort_unless($allowed, 403, __('messages.imports.locked'));
        }

        return $next($request);
    }
}
