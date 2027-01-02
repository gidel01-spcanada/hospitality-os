<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\Reservation;
use App\Models\ReservationIncident;
use App\Support\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaffOperationsEventController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $serverTime = now();
        $since = CarbonImmutable::parse($request->validate([
            'since' => ['required', 'date'],
        ])['since']);
        $user = $request->user();
        $tenantId = app(CurrentTenant::class)->id();
        $establishmentIds = $user->isHost()
            ? $user->establishments()->pluck('establishments.id')
            : null;

        $scopeReservations = fn ($query) => $query
            ->when(! $user->isPlatformAdmin(), fn ($items) => $items->whereHas(
                'property.establishment',
                fn ($establishments) => $establishments->where('tenant_id', $tenantId),
            ))
            ->when($establishmentIds !== null, fn ($items) => $items->whereHas(
                'property',
                fn ($properties) => $properties->whereIn('establishment_id', $establishmentIds),
            ));

        $reservations = $scopeReservations(Reservation::query())
            ->where('updated_at', '>=', $since)
            ->with(['property', 'guest', 'user'])
            ->latest('updated_at')
            ->limit(20)
            ->get()
            ->map(function (Reservation $reservation) use ($since): array {
                $isNew = $reservation->created_at->gte($since);
                $guest = $reservation->guest?->full_name ?: $reservation->user?->name ?: $reservation->email ?: __('messages.imports.anonymous_guest');

                return [
                    'id' => 'reservation:' . $reservation->id . ':' . $reservation->updated_at->format('U'),
                    'type' => $isNew ? 'reservation_created' : 'reservation_updated',
                    'title' => __($isNew ? 'messages.operations.new_reservation_title' : 'messages.operations.reservation_updated_title'),
                    'message' => __('messages.operations.reservation_event_body', [
                        'guest' => $guest,
                        'property' => $reservation->property?->name,
                        'date' => $reservation->check_in?->translatedFormat('d M'),
                    ]),
                    'url' => route('admin.reservations.show', $reservation),
                    'occurred_at' => $reservation->updated_at->toIso8601String(),
                ];
            });

        $incidents = ReservationIncident::query()
            ->where('created_at', '>=', $since)
            ->when(! $user->isPlatformAdmin(), fn ($query) => $query->whereHas(
                'reservation.property.establishment',
                fn ($establishments) => $establishments->where('tenant_id', $tenantId),
            ))
            ->when($establishmentIds !== null, fn ($query) => $query->whereHas(
                'reservation.property',
                fn ($properties) => $properties->whereIn('establishment_id', $establishmentIds),
            ))
            ->with('reservation.property')
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn (ReservationIncident $incident) => [
                'id' => 'incident:' . $incident->id,
                'type' => 'incident_created',
                'title' => __('messages.operations.incident_title'),
                'message' => __('messages.operations.incident_body', ['property' => $incident->reservation?->property?->name]),
                'url' => route('admin.reservations.show', $incident->reservation) . '#reservation-incidents',
                'occurred_at' => $incident->created_at->toIso8601String(),
            ]);

        $messages = Message::query()
            ->where('created_at', '>=', $since)
            ->where('sender_id', '!=', $user->id)
            ->whereHas('thread.establishment', function ($establishments) use ($tenantId, $user, $establishmentIds): void {
                $establishments
                    ->when(! $user->isPlatformAdmin(), fn ($query) => $query->where('tenant_id', $tenantId))
                    ->when($establishmentIds !== null, fn ($query) => $query->whereIn('establishments.id', $establishmentIds));
            })
            ->with('thread.customer')
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn (Message $message) => [
                'id' => 'message:' . $message->id,
                'type' => 'message_received',
                'title' => __('messages.operations.message_title'),
                'message' => __('messages.operations.message_body', ['guest' => $message->thread?->customer?->name ?: __('messages.imports.anonymous_guest')]),
                'url' => route('admin.messages.show', $message->thread),
                'occurred_at' => $message->created_at->toIso8601String(),
            ]);

        return response()->json([
            'events' => $reservations->concat($incidents)->concat($messages)
                ->sortByDesc('occurred_at')
                ->take(20)
                ->values(),
            'server_time' => $serverTime->toIso8601String(),
        ]);
    }
}
