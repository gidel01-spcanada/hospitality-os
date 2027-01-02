<?php

namespace App\Console\Commands;

use App\Models\CleaningVisit;
use App\Models\EmailOutbox;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Console\Command;

class QueueOperationsReminders extends Command
{
    protected $signature = 'operations:queue-reminders';

    protected $description = 'Queue daily concierge operations reminder emails';

    public function handle(): int
    {
        $today = today();
        $tomorrow = $today->copy()->addDay();
        $queued = 0;

        User::query()
            ->where('is_active', true)
            ->where('email_operations_reminders', true)
            ->whereIn('role', ['concierge', 'host', 'admin'])
            ->each(function (User $user) use ($today, $tomorrow, &$queued): void {
                $establishmentIds = $user->isHost()
                    ? $user->establishments()->pluck('establishments.id')
                    : null;
                $reservationQuery = Reservation::query()
                    ->whereNotIn('status', ['cancelled', 'no_show'])
                    ->when(! $user->isPlatformAdmin(), fn ($query) => $query->whereHas(
                        'property.establishment',
                        fn ($establishments) => $establishments->where('tenant_id', $user->tenant_id),
                    ))
                    ->when($establishmentIds !== null, fn ($query) => $query->whereHas('property', fn ($property) => $property->whereIn('establishment_id', $establishmentIds)));

                $arrivals = (clone $reservationQuery)
                    ->whereDate('check_in', $today->toDateString())
                    ->with('property', 'guest')
                    ->orderBy('check_in')
                    ->get();
                $departures = (clone $reservationQuery)
                    ->whereDate('check_out', $today->toDateString())
                    ->whereNotNull('arrived_at')
                    ->whereNull('departed_at')
                    ->with('property', 'guest')
                    ->orderBy('check_out')
                    ->get();
                $payments = (clone $reservationQuery)
                    ->whereNotNull('payment_due_at')
                    ->whereDate('payment_due_at', '<=', $tomorrow->toDateString())
                    ->with('property', 'guest')
                    ->orderBy('payment_due_at')
                    ->get();
                $cleanings = CleaningVisit::query()
                    ->whereDate('scheduled_at', $today->toDateString())
                    ->where('status', 'scheduled')
                    ->when(! $user->isPlatformAdmin(), fn ($query) => $query->whereHas(
                        'property.establishment',
                        fn ($establishments) => $establishments->where('tenant_id', $user->tenant_id),
                    ))
                    ->when($establishmentIds !== null, fn ($query) => $query->whereHas('property', fn ($property) => $property->whereIn('establishment_id', $establishmentIds)))
                    ->with('property')
                    ->orderBy('scheduled_at')
                    ->get();

                if ($arrivals->isEmpty() && $departures->isEmpty() && $payments->isEmpty() && $cleanings->isEmpty()) {
                    return;
                }

                $payload = [
                    'locale' => $user->locale ?? config('app.locale'),
                    'recipient_name' => $user->name,
                    'date' => $today->toDateString(),
                    'dashboard_url' => route('admin.dashboard'),
                    'arrivals' => $arrivals->map(fn (Reservation $reservation) => [
                        'guest' => $reservation->guest?->full_name ?: $reservation->email,
                        'property' => $reservation->property?->name,
                        'reference' => $reservation->reservation_ref,
                    ])->all(),
                    'departures' => $departures->map(fn (Reservation $reservation) => [
                        'guest' => $reservation->guest?->full_name ?: $reservation->email,
                        'property' => $reservation->property?->name,
                        'reference' => $reservation->reservation_ref,
                    ])->all(),
                    'payments' => $payments->map(fn (Reservation $reservation) => [
                        'guest' => $reservation->guest?->full_name ?: $reservation->email,
                        'property' => $reservation->property?->name,
                        'due_at' => $reservation->payment_due_at?->toDateString(),
                        'reference' => $reservation->reservation_ref,
                    ])->all(),
                    'cleanings' => $cleanings->map(fn (CleaningVisit $visit) => [
                        'time' => $visit->scheduled_at->format('H:i'),
                        'property' => $visit->property?->name,
                        'assignee' => $visit->assignee_name,
                    ])->all(),
                ];

                $dedupe = 'operations_digest:' . $today->toDateString() . ':' . $user->id;
                if (EmailOutbox::query()
                    ->where('template', 'operations_digest')
                    ->where('recipient_email', $user->email)
                    ->whereDate('created_at', $today->toDateString())
                    ->exists()) {
                    return;
                }

                EmailOutbox::query()->create([
                    'template' => 'operations_digest',
                    'recipient_email' => $user->email,
                    'status' => 'queued',
                    'payload' => $payload + ['subject' => __('messages.operations.digest_subject', ['date' => $today->translatedFormat('d M Y')], $payload['locale']), 'dedupe' => $dedupe],
                ]);
                app(\App\Services\WebPushService::class)->send($user, [
                    'title' => __('messages.operations.digest_subject', ['date' => $today->translatedFormat('d M Y')], $payload['locale']),
                    'body' => __('messages.operations.push_summary', [
                        'arrivals' => $arrivals->count(),
                        'departures' => $departures->count(),
                        'payments' => $payments->count(),
                        'cleanings' => $cleanings->count(),
                    ], $payload['locale']),
                    'url' => route('admin.dashboard'),
                ]);
                $queued++;
            });

        $this->info("Queued {$queued} operations reminder(s).");

        return self::SUCCESS;
    }
}
