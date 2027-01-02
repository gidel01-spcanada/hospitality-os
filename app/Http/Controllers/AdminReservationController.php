<?php

namespace App\Http\Controllers;

use App\Models\MessageThread;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\ReservationPriceLine;
use App\Models\Property;
use App\Models\PropertyFeature;
use App\Models\User;
use App\Notifications\GuestAccountSetupNotification;
use App\Services\AvailabilityService;
use App\Services\PricingCalculator;
use App\Services\ReservationHandoverService;
use App\Services\SmartCleaningScheduler;
use App\Services\PaymentProofService;
use App\Services\ReservationEmailService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminReservationController extends Controller
{
    public function create(Request $request): View
    {
        abort_unless($request->user()?->canCreateReservations(), 403);

        $propertyId = $request->integer('property_id');
        $property = $propertyId ? $this->ownedProperty($propertyId) : null;

        return view('admin.reservations.form', [
            'reservation' => new Reservation(['property_id' => $property?->id, 'adults' => 1, 'children' => 0, 'infants' => 0]),
            'properties' => $this->tenantProperties(),
        ]);
    }

    public function store(Request $request, AvailabilityService $availabilityService, ReservationEmailService $emailService): RedirectResponse
    {
        abort_unless($request->user()?->canCreateReservations(), 403);

        $validated = $this->validateReservation($request);
        $property = $this->ownedProperty($validated['property_id']);
        $checkIn = Carbon::parse($validated['check_in']);
        $checkOut = Carbon::parse($validated['check_out']);
        $ignoreExternalConflicts = $request->boolean('ignore_external_calendar_conflicts');

        $this->ensureReservationRules($property, $checkIn, $checkOut, $validated);
        $this->authorizeExternalCalendarOverride($ignoreExternalConflicts);
        $externalConflictOverridden = $ignoreExternalConflicts
            && $availabilityService->hasExternalCalendarConflict($property, $checkIn, $checkOut);
        if (! $availabilityService->isAvailable($property, $checkIn, $checkOut, null, $ignoreExternalConflicts)) {
            throw ValidationException::withMessages([
                'check_in' => __('messages.errors.property_unavailable'),
            ]);
        }
        if ($externalConflictOverridden) {
            $validated['notes'] = $this->appendExternalCalendarOverrideAudit($validated['notes'] ?? null);
        }

        $reservation = $this->persistReservation($validated, $property, $checkIn, $checkOut);
        $emailService->queueForReservation($reservation, 'reservation_created');

        return redirect()->route('admin.reservations.show', $reservation)->with('success', __('messages.flash.reservation_created_email_queued'));
    }

    public function edit(Reservation $reservation): View
    {
        $this->ownedReservation($reservation);
        $reservation->load('guest');

        if ($reservation->isImported()) {
            return view('admin.reservations.contact', compact('reservation'));
        }

        return view('admin.reservations.form', [
            'reservation' => $reservation,
            'properties' => $this->tenantProperties(),
        ]);
    }

    public function update(Request $request, Reservation $reservation, AvailabilityService $availabilityService): RedirectResponse
    {
        $this->ownedReservation($reservation);
        if ($reservation->isImported()) {
            return $this->updateImportedContact($request, $reservation);
        }
        $validated = $this->validateReservation($request, $reservation);
        $property = $this->ownedProperty($validated['property_id']);
        $checkIn = Carbon::parse($validated['check_in']);
        $checkOut = Carbon::parse($validated['check_out']);
        $ignoreExternalConflicts = $request->boolean('ignore_external_calendar_conflicts');

        $this->ensureReservationRules($property, $checkIn, $checkOut, $validated);
        $this->authorizeExternalCalendarOverride($ignoreExternalConflicts);
        $externalConflictOverridden = $ignoreExternalConflicts
            && $availabilityService->hasExternalCalendarConflict($property, $checkIn, $checkOut);
        abort_unless(
            $availabilityService->isAvailable($property, $checkIn, $checkOut, $reservation->id, $ignoreExternalConflicts),
            422,
            __('messages.errors.property_unavailable'),
        );
        if ($externalConflictOverridden) {
            $validated['notes'] = $this->appendExternalCalendarOverrideAudit($validated['notes'] ?? null);
        }

        $guest = $reservation->guest ?: new ReservationGuest();
        $guest->fill([
            'full_name' => $validated['full_name'],
            'email' => strtolower($validated['email']),
            'phone' => $validated['phone'] ?? null,
            'country' => $validated['country'] ?? null,
        ])->save();

        $selectedFeatures = (int) $reservation->property_id === (int) $property->id
            ? $this->existingReservationFeatures($reservation)
            : collect();
        $pricing = $this->calculatePricing(
            $property,
            $checkIn,
            $checkOut,
            (int) $validated['adults'],
            (int) ($validated['children'] ?? 0),
            $selectedFeatures,
        );

        DB::transaction(function () use ($reservation, $property, $guest, $validated, $checkIn, $checkOut, $pricing): void {
            $reservation->update([
                'property_id' => $property->id,
                'guest_id' => $guest->id,
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'adults' => $validated['adults'],
                'children' => $validated['children'] ?? 0,
                'infants' => $validated['infants'] ?? 0,
                'currency' => $pricing['currency'],
                'email' => strtolower($validated['email']),
                'locale' => $validated['locale'] ?? null,
                'subtotal' => $pricing['subtotal'],
                'fees' => $pricing['fees'],
                'taxes' => $pricing['taxes'],
                'total_amount' => $pricing['total_amount'],
                'notes' => $validated['notes'] ?? null,
                'customer_note' => $validated['customer_note'] ?? null,
            ]);

            $reservation->priceLines()->delete();
            ReservationPriceLine::query()->insert($this->priceLines($reservation, $pricing));
        });

        return redirect()->route('admin.reservations.show', $reservation)->with('success', 'Reservation updated successfully.');
    }

    private function updateImportedContact(Request $request, Reservation $reservation): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);
        $email = filled($validated['email'] ?? null) ? strtolower($validated['email']) : null;

        DB::transaction(function () use ($reservation, $validated, $email): void {
            // Never matched or merged by email: anonymous imported guests each keep their own record.
            $guest = $reservation->guest ?: new ReservationGuest(['full_name' => __('messages.imports.anonymous_guest')]);
            $guest->fill(['email' => $email, 'phone' => $validated['phone'] ?? null]);
            $changed = $guest->isDirty(['email', 'phone']) || $reservation->email !== $email;
            $guest->save();
            $reservation->update(['guest_id' => $guest->id, 'email' => $email]);
            if ($changed) {
                $reservation->markLocallyModified(auth()->id());
            }
        });

        return redirect()->route('admin.reservations.show', $reservation)->with('status', __('messages.imports.contact_saved'));
    }

    public function updateArrival(Request $request, Reservation $reservation, ReservationHandoverService $handoverService, SmartCleaningScheduler $cleaningScheduler): RedirectResponse
    {
        $this->ownedReservation($reservation);
        $validated = $request->validate([
            'action' => ['required', 'in:arrived,departed,undo_arrived,undo_departed,reviewed'],
            'guided' => ['nullable', 'boolean'],
            'submission_id' => ['nullable', 'uuid'],
            'schedule_cleaning' => ['nullable', 'boolean'],
            'tour_confirmed' => ['sometimes', 'accepted'],
            'departure_review_confirmed' => ['sometimes', 'accepted'],
            'arrival_meter_reading' => ['nullable', 'string', 'max:50'],
            'arrival_meter_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'customer_id_photos' => ['nullable', 'array', 'max:10'],
            'customer_id_photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'signed_contract_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'arrival_payment_type' => ['nullable', 'in:deposit,payment'],
            'arrival_payment_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'arrival_payment_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'defer_payment' => ['nullable', 'boolean'],
            'payment_due_at' => ['nullable', 'date', 'after_or_equal:today'],
            'payment_deferred_reason' => ['nullable', 'string', 'max:1000'],
            'departure_meter_reading' => ['nullable', 'string', 'max:50'],
            'departure_meter_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'electricity_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'electricity_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'closing_balance_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'closing_balance_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);
        $action = $validated['action'];
        if ($request->boolean('defer_payment')) {
            if (blank($validated['payment_due_at'] ?? null) || blank($validated['payment_deferred_reason'] ?? null)) {
                throw ValidationException::withMessages([
                    'payment_due_at' => __('messages.concierge.defer_payment_required'),
                ]);
            }
        }
        $submissionId = $validated['submission_id'] ?? null;
        if ($submissionId && in_array($submissionId, (array) $reservation->handover_submission_ids, true)) {
            return redirect()->route('admin.dashboard')
                ->with('status', $action === 'arrived' ? __('messages.handover.checkin_complete') : __('messages.handover.checkout_complete'));
        }
        if ($request->boolean('guided')) {
            if ($action === 'arrived' && ! $request->boolean('tour_confirmed')) {
                throw ValidationException::withMessages(['tour_confirmed' => __('messages.concierge.tour_required')]);
            }
            if ($action === 'departed' && ! $request->boolean('departure_review_confirmed')) {
                throw ValidationException::withMessages(['departure_review_confirmed' => __('messages.concierge.departure_review_required')]);
            }
        }
        if ($action === 'reviewed') {
            abort_unless($reservation->isImported(), 404);
            $reservation->update(['needs_review_reason' => null]);

            return back()->with('status', __('messages.imports.reviewed'));
        }
        abort_if(in_array($reservation->status, ['cancelled', 'no_show'], true), 422, __('messages.imports.arrival_unavailable'));
        abort_if($action === 'departed' && ! $reservation->arrived_at, 422, __('messages.handover.departure_unavailable'));

        $changes = match ($action) {
            'arrived' => $reservation->arrived_at ? [] : ['arrived_at' => now(), 'arrived_by' => auth()->id()],
            'departed' => ! $reservation->arrived_at || $reservation->departed_at ? [] : ['departed_at' => now(), 'departed_by' => auth()->id()],
            'undo_departed' => ['departed_at' => null, 'departed_by' => null],
            'undo_arrived' => $reservation->departed_at ? [] : ['arrived_at' => null, 'arrived_by' => null],
        };
        if (! $reservation->isImported()) {
            $changes['status'] = match ($action) {
                'arrived' => in_array($reservation->status, ['unconfirmed', 'confirmed'], true) ? 'checked_in' : $reservation->status,
                'departed' => $reservation->arrived_at ? 'completed' : $reservation->status,
                'undo_departed' => $reservation->departed_at ? 'checked_in' : $reservation->status,
                'undo_arrived' => $reservation->status === 'checked_in' ? 'confirmed' : $reservation->status,
            };
        }
        DB::transaction(function () use ($reservation, $changes, $action, $validated, $handoverService, $submissionId): void {
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            $submissionIds = (array) $locked->handover_submission_ids;
            if ($submissionId && in_array($submissionId, $submissionIds, true)) {
                return;
            }
            if ($submissionId) {
                $submissionIds[] = $submissionId;
                $submissionIds = array_slice(array_unique($submissionIds), -20);
            }
            $locked->update($changes + ['handover_submission_ids' => $submissionIds]);
            if (in_array($action, ['arrived', 'departed'], true)) {
                $handoverService->capture(
                    $locked,
                    $action === 'arrived' ? 'arrival' : 'departure',
                    $validated,
                    auth()->id(),
                );
            }
            if ($action === 'arrived' && ! empty($validated['defer_payment'])) {
                $locked->update([
                    'payment_due_at' => $validated['payment_due_at'],
                    'payment_deferred_reason' => $validated['payment_deferred_reason'],
                ]);
            } elseif ($action === 'arrived') {
                $locked->update([
                    'payment_due_at' => null,
                    'payment_deferred_reason' => null,
                ]);
            }
        });
        if ($request->boolean('schedule_cleaning') && in_array($action, ['arrived', 'departed'], true)) {
            $cleaningScheduler->schedule(
                collect([$reservation]),
                $action === 'departed' ? 'after_checkout' : 'before_checkin',
                (int) auth()->id(),
            );
        }

        return $request->boolean('return_to_dashboard')
            ? redirect()->route('admin.dashboard')->with('status', $action === 'arrived' ? __('messages.handover.checkin_complete') : __('messages.handover.checkout_complete'))
            : back()->with('status', __('messages.imports.arrival_saved'));
    }

    public function handover(Reservation $reservation, string $stage): View
    {
        $this->ownedReservation($reservation);
        abort_unless(in_array($stage, ['check-in', 'check-out'], true), 404);
        if ($stage === 'check-in') {
            abort_if($reservation->arrived_at, 409, __('messages.handover.checkin_already_complete'));
        } else {
            abort_unless($reservation->arrived_at && ! $reservation->departed_at, 409, __('messages.handover.checkout_unavailable'));
        }
        $reservation->load(['property.establishment', 'guest', 'user', 'handoverDocuments.capturedBy']);

        return view('admin.reservations.handover', compact('reservation', 'stage'));
    }

    public function collectPayment(Reservation $reservation): View
    {
        $this->ownedReservation($reservation);
        abort_unless($reservation->payment_due_at, 404);
        $reservation->load(['property.establishment', 'guest', 'paymentAttempts', 'priceLines']);

        return view('admin.concierge.collect-payment', [
            'reservation' => $reservation,
            'summary' => \App\Support\ReservationSummary::make($reservation),
        ]);
    }

    public function createIncident(Reservation $reservation): View
    {
        $this->ownedReservation($reservation);
        $reservation->load('property.establishment');

        return view('admin.concierge.incident', compact('reservation'));
    }

    public function storeIncident(Request $request, Reservation $reservation): RedirectResponse
    {
        $this->ownedReservation($reservation);
        $validated = $request->validate([
            'category' => ['required', 'in:damage,missing_item,maintenance,safety,cleanliness,other'],
            'severity' => ['required', 'in:low,medium,high,urgent'],
            'description' => ['required', 'string', 'max:3000'],
            'estimated_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'photos' => ['nullable', 'array', 'max:10'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $incident = $reservation->incidents()->create(collect($validated)->except('photos')->all() + [
            'reported_by' => auth()->id(),
            'currency' => filled($validated['estimated_amount'] ?? null) ? $reservation->currency : null,
        ]);
        foreach ($validated['photos'] ?? [] as $photo) {
            $path = $photo->store('reservation-incidents/' . $reservation->id, 'local');
            $incident->photos()->create(['file_path' => $path, 'original_name' => $photo->getClientOriginalName()]);
        }

        return redirect()->route('admin.reservations.show', $reservation)
            ->with('status', __('messages.incidents.created'));
    }

    public function resolveIncident(Request $request, Reservation $reservation, \App\Models\ReservationIncident $incident): RedirectResponse
    {
        $this->ownedReservation($reservation);
        abort_unless($incident->reservation_id === $reservation->id, 404);
        $validated = $request->validate(['resolution_note' => ['nullable', 'string', 'max:2000']]);
        $incident->update([
            'status' => 'resolved',
            'resolution_note' => $validated['resolution_note'] ?? null,
            'resolved_at' => now(),
            'resolved_by' => auth()->id(),
        ]);

        return back()->with('status', __('messages.incidents.resolved'));
    }

    public function handoverDocument(
        Reservation $reservation,
        \App\Models\ReservationHandoverDocument $handoverDocument,
        ReservationHandoverService $handoverService,
    ): \Symfony\Component\HttpFoundation\BinaryFileResponse {
        $this->ownedReservation($reservation);
        $path = $handoverService->resolve($reservation, $handoverDocument);
        abort_unless($path, 404);
        $downloadName = basename($handoverDocument->original_name ?: $path);

        return response()->file($path, [
            'Content-Disposition' => \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition('inline', $downloadName, Str::ascii($downloadName) ?: 'handover-document'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function updateWelcomeGuide(Request $request, Reservation $reservation): RedirectResponse
    {
        $this->ownedReservation($reservation);
        $validated = $request->validate([
            'guide_cards' => ['required', 'array', 'min:1', 'max:12'],
            'guide_cards.*.title' => ['required', 'string', 'max:120'],
            'guide_cards.*.body' => ['nullable', 'string', 'max:1000'],
            'guide_cards.*.id' => ['nullable', 'string', 'max:80'],
        ]);

        $existingCards = collect($reservation->property?->establishment?->welcomeGuideCards())->keyBy('id');
        $cards = collect($validated['guide_cards'])->map(function (array $card) use ($existingCards): array {
            $id = (string) ($card['id'] ?? '');
            if (! $id || ! $existingCards->has($id)) {
                $id = (string) Str::uuid();
            }

            return [
                'id' => $id,
                'title' => trim($card['title']),
                'body' => trim((string) ($card['body'] ?? '')),
            ];
        })->unique('id')->values()->all();

        $reservation->property?->establishment?->update(['welcome_guide' => $cards]);

        return redirect()->to(route('admin.reservations.show', $reservation) . '#reservation-welcome-guide')
            ->with('status', __('messages.welcome_guide.saved'));
    }

    public function updateWelcomeChecklist(Request $request, Reservation $reservation): RedirectResponse
    {
        $this->ownedReservation($reservation);
        $validated = $request->validate([
            'card_id' => ['required', 'string', 'max:80'],
            'completed' => ['sometimes', 'boolean'],
        ]);
        $cards = collect($reservation->property?->establishment?->welcomeGuideCards());
        abort_unless($cards->contains('id', $validated['card_id']), 422);

        $checklist = (array) $reservation->welcome_checklist;
        if ($request->boolean('completed')) {
            $checklist[$validated['card_id']] = [
                'completed_at' => now()->toIso8601String(),
                'completed_by' => auth()->id(),
            ];
        } else {
            unset($checklist[$validated['card_id']]);
        }
        $reservation->update(['welcome_checklist' => $checklist]);

        return redirect()->to(route('admin.reservations.show', $reservation) . '#reservation-welcome-guide')
            ->with('status', __('messages.welcome_guide.progress_saved'));
    }

    public function index(Request $request): View
    {
        $user = auth()->user();
        $tenantId = app(\App\Support\CurrentTenant::class)->id();
        $viewOptions = $request->validate([
            'view' => ['nullable', 'in:list,calendar'],
            'month' => ['nullable', 'date_format:Y-m'],
            'search' => ['nullable', 'string', 'max:255'],
            'movement' => ['nullable', 'in:arrivals_today,departures_today'],
            'attention' => ['nullable', 'in:payments'],
        ]);
        $viewMode = $viewOptions['view'] ?? 'list';
        $calendarMonth = Carbon::createFromFormat('!Y-m', $viewOptions['month'] ?? now()->format('Y-m'));
        $calendarStart = $calendarMonth->copy()->startOfWeek(Carbon::MONDAY);
        $calendarEnd = $calendarMonth->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);

        $reservationQuery = Reservation::query()
            ->when(! $user?->isPlatformAdmin(), fn ($query) => $query->whereHas(
                'property.establishment',
                fn ($establishments) => $establishments->where('tenant_id', $tenantId),
            ))
            ->when($user && $user->isHost(), fn ($query) => $query->whereHas('property', fn ($q) => $q->whereIn('establishment_id', $user->establishments()->pluck('establishments.id'))))
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = $request->string('search')->trim()->toString();
                $search = '%' . $term . '%';
                $phoneDigits = preg_replace('/\D+/', '', $term);

                $query->where(function ($query) use ($search, $phoneDigits): void {
                    $query->where('reservation_ref', 'like', $search)
                        ->orWhere('email', 'like', $search)
                        ->orWhereHas('property', fn ($property) => $property->where('name', 'like', $search))
                        ->orWhereHas('user', fn ($user) => $user
                            ->where('name', 'like', $search)
                            ->orWhere('email', 'like', $search))
                        ->orWhereHas('guest', function ($guest) use ($search, $phoneDigits): void {
                            $guest->where('full_name', 'like', $search)
                                ->orWhere('email', 'like', $search)
                                ->orWhere('phone', 'like', $search);

                            if (filled($phoneDigits)) {
                                $guest->orWhereRaw(
                                    "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', ''), '+', '') LIKE ?",
                                    ['%' . $phoneDigits . '%'],
                                );
                            }
                        });
                });
            })
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->when(! $request->filled('status'), fn ($query) => $query->whereNotIn('status', ['cancelled', 'no_show']))
            ->when($request->query('movement') === 'arrivals_today', fn ($query) => $query
                ->whereDate('check_in', today()->toDateString())
                ->whereNotIn('status', ['cancelled', 'no_show', 'completed'])
                ->whereNull('arrived_at'))
            ->when($request->query('movement') === 'departures_today', fn ($query) => $query
                ->whereDate('check_out', today()->toDateString())
                ->whereIn('status', ['checked_in', 'confirmed', 'completed'])
                ->whereNull('departed_at'))
            ->when($request->query('attention') === 'payments', fn ($query) => $query
                ->where(function ($payments) {
                    $payments->whereIn('status', ['pending_payment', 'pending_validation', 'payment_failed'])
                        ->orWhere(fn ($due) => $due->whereNotNull('payment_due_at')->whereDate('payment_due_at', '<=', today()->toDateString()));
                }))
            ->when(in_array($request->query('source'), ['booking', 'airbnb', 'platform'], true), fn ($query) => $request->query('source') === 'platform'
                ? $query->native()
                : $query->where('source', $request->query('source')))
            ->when($request->query('flag') === 'needs_review', fn ($query) => $query->whereNotNull('needs_review_reason'))
            ->when($request->query('flag') === 'modified', fn ($query) => $query->whereNotNull('locally_modified_at'))
            ->when($request->query('flag') === 'updated', fn ($query) => $query->whereNotNull('import_changed_at'))
            ->when($request->filled('date_from'), fn ($query) => $query->whereDate('check_in', '>=', $request->date('date_from')))
            ->when($request->filled('date_to'), fn ($query) => $query->whereDate('check_out', '<=', $request->date('date_to')));

        $reservations = (clone $reservationQuery)
            ->with(['property', 'guest'])
            ->latest()
            ->paginate(15)
            ->withQueryString();

        $calendarDays = collect();
        $calendarReservations = collect();
        if ($viewMode === 'calendar') {
            for ($day = $calendarStart->copy(); $day->lte($calendarEnd); $day->addDay()) {
                $calendarDays->push($day->copy());
            }

            $calendarReservations = (clone $reservationQuery)
                ->with(['property', 'guest'])
                ->whereDate('check_in', '<=', $calendarEnd->toDateString())
                ->whereDate('check_out', '>', $calendarStart->toDateString())
                ->orderBy('check_in')
                ->get();
            $calendarColorIndexes = $this->calendarColorIndexes($calendarReservations);
        }
        $calendarColorIndexes ??= collect();

        return view('admin.bookings.index', compact('reservations', 'calendarReservations', 'calendarColorIndexes', 'calendarDays', 'calendarMonth', 'viewMode') + ['bookings' => $reservations]);
    }

    public function show(Reservation $reservation): View
    {
        $this->ownedReservation($reservation);

        $reservation->load(['property.establishment', 'guest', 'user', 'priceLines', 'paymentAttempts', 'receipts', 'internalNotes.user', 'handoverDocuments.capturedBy', 'incidents.photos', 'incidents.reporter']);
        $customerThread = $this->ensureCustomerThread($reservation);
        $overview = \App\Support\ReservationAdminOverview::make($reservation);
        if (auth()->user()?->isConciergeMode()) {
            $overview['timeline'] = collect($overview['timeline'])
                ->reject(fn ($event) => in_array($event['type'], ['payment', 'proof', 'refund', 'receipt'], true))
                ->values();
        }
        $user = auth()->user();
        $customerReservations = blank($reservation->email) && ! $reservation->user_id ? collect() : Reservation::query()
            ->with('property')
            ->whereKeyNot($reservation->id)
            ->where(fn ($query) => $query
                ->when(filled($reservation->email), fn ($inner) => $inner->where('email', $reservation->email))
                ->when($reservation->user_id, fn ($inner) => $inner->orWhere('user_id', $reservation->user_id)))
            ->when(! $user->isPlatformAdmin(), fn ($query) => $query->whereHas(
                'property.establishment',
                fn ($establishments) => $establishments->where('tenant_id', $user->tenant_id),
            ))
            ->when($user->isHost(), fn ($query) => $query->whereHas('property', fn ($inner) => $inner->whereIn('establishment_id', $user->establishments()->pluck('establishments.id'))))
            ->latest('check_in')
            ->get();

        return view('admin.reservations.show', compact('reservation', 'customerThread', 'customerReservations') + $overview);
    }

    private function calendarColorIndexes(Collection $reservations): Collection
    {
        $active = collect();

        return $reservations->sortBy([['check_in', 'asc'], ['id', 'asc']])->mapWithKeys(function (Reservation $reservation) use ($active): array {
            $finished = $active->filter(fn (Reservation $activeReservation) => $activeReservation->check_out->lte($reservation->check_in))->keys();
            $active->forget($finished->all());
            $used = $active->pluck('calendar_color')->all();
            $color = 0;
            while (in_array($color, $used, true)) {
                $color++;
            }
            $reservation->setAttribute('calendar_color', $color);
            $active->put($reservation->id, $reservation);

            return [$reservation->id => $color];
        });
    }

    public function storeInternalNote(Request $request, Reservation $reservation): RedirectResponse
    {
        $this->ownedReservation($reservation);
        $validated = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        $reservation->internalNotes()->create(['user_id' => auth()->id(), 'body' => trim($validated['body'])]);
        $reservation->markLocallyModified(auth()->id());

        return redirect()->to(route('admin.reservations.show', $reservation) . '#reservation-notes')
            ->with('status', __('messages.admin.internal_note_added'));
    }

    public function validatePayment(Reservation $reservation, \App\Models\PaymentAttempt $attempt, ReservationEmailService $emailService): RedirectResponse
    {
        $this->ownedReservation($reservation);
        abort_unless((int) $attempt->reservation_id === (int) $reservation->id, 404);

        if (! $this->validateSubmittedProof($reservation, $attempt)) {
            return redirect()->route('admin.reservations.show', $reservation)->with('status', __('messages.receipts.no_paid_attempt'));
        }
        if (in_array($reservation->status, ['unconfirmed', 'pending', 'pending_payment', 'pending_validation', 'payment_failed'], true)) {
            $reservation->update(['status' => 'confirmed']);
            $emailService->queueStatusUpdate($reservation, 'confirmed');
        }
        $emailService->issueReceiptAndQueueEmail($reservation, $attempt->fresh(), auth()->user()?->email);

        return redirect()->route('admin.reservations.show', $reservation)
            ->with('status', __('messages.admin.payment_validated'));
    }

    private function ensureCustomerThread(Reservation $reservation): ?MessageThread
    {
        $customerUser = $reservation->user?->role === 'customer' ? $reservation->user : null;
        $email = strtolower(trim((string) $reservation->email));
        $createdCustomer = false;

        if (! $customerUser && filled($email)) {
            $customerUser = User::query()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->first();

            if ($customerUser && $customerUser->role !== 'customer') {
                return null;
            }

            if (! $customerUser) {
                $customerUser = User::query()->create([
                    'name' => $reservation->guest?->full_name ?: $reservation->email,
                    'email' => $email,
                    'password' => bcrypt(Str::random(24)),
                    'role' => 'customer',
                    'tenant_id' => $reservation->property?->establishment?->tenant_id,
                    'locale' => $reservation->locale ?: app()->getLocale(),
                    'email_booking_updates' => true,
                    'email_message_updates' => true,
                ]);
                $createdCustomer = true;
            }
        }

        if (! $customerUser) {
            return null;
        }

        if (! $reservation->isImported() && $reservation->user_id !== $customerUser->id) {
            $reservation->update(['user_id' => $customerUser->id]);
            $reservation->setRelation('user', $customerUser);
        }

        $establishmentId = $reservation->property?->establishment_id;
        if (! $establishmentId) {
            return null;
        }

        $thread = MessageThread::query()->firstOrCreate([
            'customer_id' => $customerUser->id,
            'establishment_id' => $establishmentId,
        ]);

        if ($createdCustomer) {
            try {
                $customerUser->notify(new GuestAccountSetupNotification(
                    Password::broker()->createToken($customerUser),
                    $reservation->reservation_ref,
                ));
            } catch (\Throwable $exception) {
                Log::warning('Guest account setup notification for messaging could not be sent.', [
                    'reservation_id' => $reservation->id,
                    'user_id' => $customerUser->id,
                    'exception' => $exception,
                ]);
            }
        }

        return $thread;
    }

    public function destroy(Reservation $reservation): RedirectResponse
    {
        abort_unless(auth()->user()?->isAdmin(), 403, __('messages.errors.admin_required'));
        $this->ownedReservation($reservation);
        $reservation->load(['paymentAttempts', 'guest']);

        DB::transaction(function () use ($reservation): void {
            foreach ($reservation->paymentAttempts as $attempt) {
                app(PaymentProofService::class)->delete($reservation, $attempt);
            }

            $guest = $reservation->guest;
            $reservation->delete();

            if ($guest && ! $guest->reservations()->exists()) {
                $guest->delete();
            }
        });

        Log::notice('Reservation deleted by administrator', ['reservation_id' => $reservation->id, 'reservation_ref' => $reservation->reservation_ref, 'deleted_by' => auth()->id()]);

        return redirect()->route('admin.reservations.index')->with('status', __('messages.flash.reservation_deleted'));
    }

    public function uploadPaymentProof(Request $request, Reservation $reservation): RedirectResponse
    {
        $this->ownedReservation($reservation);
        $validated = $request->validate([
            'payment_proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        $attempt = $reservation->paymentAttempts()->where('status', '!=', 'rejected')->latest('id')->first();
        if (! $attempt) {
            $attempt = $reservation->paymentAttempts()->create([
                'provider' => 'offline',
                'provider_reference' => 'offline-' . Str::lower(Str::random(12)),
                'currency' => $reservation->currency,
                'amount' => $reservation->total_amount,
                'status' => 'created',
                'idempotency_key' => 'offline-' . $reservation->id . '-' . Str::lower(Str::random(24)),
                'payload' => [],
            ]);
        }

        app(PaymentProofService::class)->attach($reservation, $attempt, $validated['payment_proof'], auth()->id());

        return back()->with('status', __('messages.receipts.proof_uploaded'));
    }

    public function rejectPaymentProof(Request $request, Reservation $reservation, \App\Models\PaymentAttempt $attempt, ReservationEmailService $emailService): RedirectResponse
    {
        $this->ownedReservation($reservation);
        abort_unless((int) $attempt->reservation_id === (int) $reservation->id, 404);
        if (is_string($request->input('reason'))) {
            $request->merge(['reason' => trim($request->input('reason'))]);
        }
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        DB::transaction(function () use ($reservation, $attempt, $validated, $emailService): void {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            $attempt = $reservation->paymentAttempts()->lockForUpdate()->findOrFail($attempt->id);
            abort_unless(
                $reservation->status === 'pending_validation'
                && in_array($attempt->provider, PaymentProofService::REFUND_PROOF_PROVIDERS, true)
                && in_array($attempt->status, ['awaiting_validation', 'pending_validation'], true)
                && data_get($attempt->payload, 'payment_proof.path')
                && ! data_get($attempt->payload, 'is_guarantee'),
                409,
                __('messages.receipts.proof_rejection_unavailable'),
            );
            $otherPendingProof = $reservation->paymentAttempts()->whereKeyNot($attempt->id)
                ->whereIn('status', ['awaiting_validation', 'pending_validation'])->get()
                ->contains(fn ($other) => data_get($other->payload, 'payment_proof.path') && ! data_get($other->payload, 'is_guarantee'));
            abort_if($otherPendingProof, 409, __('messages.receipts.proof_rejection_multiple'));

            $attempt->update([
                'status' => 'rejected',
                'payload' => array_merge((array) $attempt->payload, [
                    'proof_rejection' => ['reason' => $validated['reason'], 'rejected_by' => auth()->id(), 'rejected_at' => now()->toIso8601String()],
                ]),
            ]);
            $reservation->update(['status' => 'pending_payment']);
            $emailService->queueProofRejected($reservation, $validated['reason']);
        });

        return redirect()->route('admin.reservations.show', $reservation)->with('status', __('messages.receipts.proof_rejected'));
    }

    public function updateStatus(
        Request $request,
        Reservation $reservation,
        ReservationEmailService $emailService,
        AvailabilityService $availabilityService,
        \App\Services\ReservationLifecycle $reservationLifecycle,
    ): RedirectResponse
    {
        $this->ownedReservation($reservation);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:unconfirmed,pending,pending_payment,pending_validation,payment_failed,confirmed,checked_in,completed,cancelled,no_show'],
            'notes' => ['nullable', 'string', 'max:500'],
            'payment_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'refund_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'refund_reference' => ['nullable', 'string', 'max:120'],
            'return_to' => ['nullable', 'in:concierge_dashboard'],
        ]);

        $oldStatus = $reservation->status;
        $newStatus = $validated['status'];
        $reservationLifecycle->assertTransition($reservation, $newStatus, $availabilityService);
        if ($oldStatus === 'pending_validation' && in_array($newStatus, ['pending', 'pending_payment'], true)
            && $reservation->paymentAttempts()->whereIn('provider', PaymentProofService::REFUND_PROOF_PROVIDERS)
                ->whereIn('status', ['awaiting_validation', 'pending_validation'])->get()
                ->contains(fn ($attempt) => data_get($attempt->payload, 'payment_proof.path') && ! data_get($attempt->payload, 'is_guarantee'))) {
            throw ValidationException::withMessages(['status' => __('messages.receipts.proof_rejection_required')]);
        }
        $refundableAttempts = $newStatus === 'cancelled' && $oldStatus !== 'cancelled' ? $this->refundableManualAttempts($reservation) : collect();
        if ($refundableAttempts->isNotEmpty() && ! isset($validated['refund_proof'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['refund_proof' => __('messages.receipts.refund_proof_required')]);
        }
        $cancellationFee = $newStatus === 'cancelled'
            ? ($reservation->property?->establishment?->cancellationFeeFor($reservation) ?? 0.0)
            : 0.0;
        $cancellationFeeRate = (float) $reservation->total_amount > 0
            ? min(1, $cancellationFee / (float) $reservation->total_amount)
            : 0.0;

        $reservation->update([
            'status' => $newStatus,
            'departed_at' => $newStatus === 'completed' && $reservation->arrived_at && ! $reservation->departed_at
                ? now()
                : $reservation->departed_at,
            'departed_by' => $newStatus === 'completed' && $reservation->arrived_at && ! $reservation->departed_at
                ? auth()->id()
                : $reservation->departed_by,
        ]);

        if (filled($validated['notes'] ?? null)) {
            $reservation->internalNotes()->create(['user_id' => auth()->id(), 'body' => trim($validated['notes'])]);
        }

        if (isset($validated['payment_proof'])) {
            $attempt = $reservation->paymentAttempts()->where('status', '!=', 'rejected')->latest('id')->first();
            if (! $attempt) {
                $attempt = $reservation->paymentAttempts()->create([
                    'provider' => 'offline',
                    'provider_reference' => 'offline-' . Str::lower(Str::random(12)),
                    'currency' => $reservation->currency,
                    'amount' => $reservation->total_amount,
                    'status' => 'created',
                    'idempotency_key' => 'offline-' . $reservation->id . '-' . Str::lower(Str::random(24)),
                    'payload' => [],
                ]);
            }

            app(PaymentProofService::class)->attach($reservation, $attempt, $validated['payment_proof'], auth()->id());
        }

        foreach ($refundableAttempts as $attempt) {
            app(PaymentProofService::class)->attach($reservation, $attempt, $validated['refund_proof'], auth()->id(), [], PaymentProofService::REFUND);
            $attemptCancellationFee = round((float) $attempt->amount * $cancellationFeeRate, 2);
            $refundAmount = max(0, round((float) $attempt->amount - $attemptCancellationFee, 2));
            $attempt->update([
                'status' => 'refunded',
                'payload' => array_merge((array) $attempt->fresh()->payload, array_filter([
                    'refunded_by' => auth()->id(),
                    'refunded_at' => now()->toIso8601String(),
                    'refund_reference' => filled($validated['refund_reference'] ?? null) ? trim($validated['refund_reference']) : null,
                    'refund_amount' => number_format($refundAmount, 2, '.', ''),
                    'refund_currency' => $attempt->currency,
                    'cancellation_fee_amount' => number_format($attemptCancellationFee, 2, '.', ''),
                    'cancellation_fee_currency' => $attempt->currency,
                ])),
            ]);
        }

        if ($oldStatus !== $newStatus) {
            $emailService->queueForReservation($reservation, 'reservation_status_updated');
        }

        $paidStatuses = ['confirmed', 'checked_in', 'completed'];
        if (in_array($newStatus, $paidStatuses, true) && ! in_array($oldStatus, $paidStatuses, true)
            && ($attempt = $this->validateSubmittedProof($reservation))) {
            $emailService->issueReceiptAndQueueEmail($reservation, $attempt, auth()->user()?->email);
        }

        $redirect = ($validated['return_to'] ?? null) === 'concierge_dashboard'
            ? redirect()->route('admin.dashboard')
            : redirect()->route('admin.reservations.show', $reservation);

        return $redirect
            ->with('status', __('messages.flash.reservation_status_updated'));
    }

    public function updateNotes(Request $request, Reservation $reservation): RedirectResponse
    {
        $this->ownedReservation($reservation);
        $validated = $request->validate(['notes' => ['nullable', 'string', 'max:5000']]);
        $reservation->update(['notes' => $validated['notes'] ?? null]);
        if ($reservation->wasChanged('notes')) {
            $reservation->markLocallyModified(auth()->id());
        }

        return redirect()->route('admin.reservations.show', $reservation)
            ->with('status', __('messages.flash.reservation_notes_saved'));
    }

    public function sendPaymentLink(Reservation $reservation, ReservationEmailService $emailService): RedirectResponse
    {
        $this->ownedReservation($reservation);
        abort_unless($reservation->canSendPaymentLink(), 403);

        $emailService->queuePaymentLink($reservation);

        return redirect()->route('admin.reservations.show', $reservation)
            ->with('status', __('messages.flash.payment_link_queued'));
    }

    public function generateReceipt(Request $request, Reservation $reservation, ReservationEmailService $emailService): RedirectResponse
    {
        $this->ownedReservation($reservation);
        $validated = $request->validate(['provider_reference' => ['nullable', 'string', 'max:120']]);

        $attempt = $reservation->paymentAttempts()->whereIn('status', ['paid', 'completed'])->latest('id')->get()
            ->first(fn ($attempt) => ! data_get($attempt->payload, 'is_guarantee'));
        if (! $attempt && ($attempt = $this->validateSubmittedProof($reservation))
            && in_array($reservation->status, ['unconfirmed', 'pending', 'pending_payment', 'pending_validation', 'payment_failed'], true)) {
            $reservation->update(['status' => 'confirmed']);
            $emailService->queueStatusUpdate($reservation, 'confirmed');
        }

        if (! $attempt) {
            return redirect()->route('admin.reservations.show', $reservation)
                ->with('status', __('messages.receipts.no_paid_attempt'));
        }

        if (filled($validated['provider_reference'] ?? null)) {
            $attempt->update(['provider_reference' => trim($validated['provider_reference'])]);
        }

        $emailService->issueReceiptAndQueueEmail($reservation, $attempt, auth()->user()?->email);

        return redirect()->route('admin.reservations.show', $reservation)
            ->with('status', __('messages.receipts.generated_and_sent'));
    }

    public function updatePaymentReference(Request $request, Reservation $reservation, \App\Models\PaymentAttempt $attempt): RedirectResponse
    {
        $this->ownedReservation($reservation);
        abort_unless((int) $attempt->reservation_id === (int) $reservation->id, 404);
        $validated = $request->validate(['provider_reference' => ['required', 'string', 'max:120']]);

        $attempt->update([
            'provider_reference' => trim($validated['provider_reference']),
            'payload' => array_merge((array) $attempt->payload, ['reference_updated_by' => auth()->id(), 'reference_updated_at' => now()->toIso8601String()]),
        ]);

        return redirect()->route('admin.reservations.show', $reservation)
            ->with('status', __('messages.receipts.reference_updated'));
    }

    private function refundableManualAttempts(Reservation $reservation): \Illuminate\Support\Collection
    {
        return $reservation->paymentAttempts()->whereIn('status', ['paid', 'completed'])
            ->whereIn('provider', PaymentProofService::MANUAL_REFUND_PROVIDERS)->get()
            ->reject(fn ($attempt) => (bool) data_get($attempt->payload, 'is_guarantee'))
            ->values();
    }

    /** Generating a receipt or confirming the stay is the staff validation of the guest's submitted proof. */
    private function validateSubmittedProof(Reservation $reservation, ?\App\Models\PaymentAttempt $only = null): ?\App\Models\PaymentAttempt
    {
        $attempt = $reservation->paymentAttempts()->whereIn('status', ['awaiting_validation', 'pending_validation'])
            ->when($only, fn ($query) => $query->whereKey($only->id))
            ->latest('id')->get()
            ->first(fn ($attempt) => data_get($attempt->payload, 'payment_proof.path') && ! data_get($attempt->payload, 'is_guarantee'));

        $attempt?->update([
            'status' => 'paid',
            'payload' => array_merge((array) $attempt->payload, ['confirmed_by' => auth()->id(), 'confirmed_at' => now()->toIso8601String()]),
        ]);

        return $attempt;
    }

    private function tenantProperties()
    {
        $user = auth()->user();

        return Property::query()
            ->when(! $user?->isPlatformAdmin(), fn ($query) => $query->whereHas(
                'establishment',
                fn ($establishments) => $establishments->where('tenant_id', $user?->tenant_id),
            ))
            ->when($user && $user->isHost(), fn ($query) => $query->whereIn('establishment_id', $user->establishments()->pluck('establishments.id')))
            ->orderBy('name')
            ->get();
    }

    /**
     * Property has no tenant_id of its own, so a manual lookup (not route-model binding) needs
     * its own tenant check -- otherwise staff could assign a reservation to another tenant's property.
     */
    private function ownedProperty(int $propertyId): Property
    {
        $user = auth()->user();
        $property = Property::query()
            ->whereKey($propertyId)
            ->when(! $user?->isPlatformAdmin(), fn ($query) => $query->whereHas(
                'establishment',
                fn ($establishments) => $establishments->where('tenant_id', $user?->tenant_id),
            ))
            ->firstOrFail();

        $user = auth()->user();
        if ($user && $user->isHost()) {
            abort_unless($user->managesEstablishment($property->establishment_id), 403, __('messages.errors.establishment_manager_required'));
        }

        return $property;
    }

    private function ownedReservation(Reservation $reservation): Reservation
    {
        $user = auth()->user();
        $tenantId = app(\App\Support\CurrentTenant::class)->id();
        abort_unless(
            $user?->isPlatformAdmin()
                || $reservation->property?->establishment?->tenant_id === $tenantId,
            404,
        );

        if ($user && $user->isHost()) {
            abort_unless($user->managesEstablishment($reservation->property?->establishment_id), 403, __('messages.errors.establishment_manager_required'));
        }

        return $reservation;
    }

    private function validateReservation(Request $request, ?Reservation $reservation = null): array
    {
        return $request->validate([
            'property_id' => ['required', 'integer', 'exists:properties,id'],
            'full_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'country' => ['nullable', 'string', 'max:80'],
            'locale' => ['nullable', 'in:fr,en'],
            'check_in' => ['required', 'date', $reservation ? 'date' : 'after_or_equal:today'],
            'check_out' => ['required', 'date', 'after:check_in'],
            'adults' => ['required', 'integer', 'min:1', 'max:8'],
            'children' => ['nullable', 'integer', 'min:0', 'max:8'],
            'infants' => ['nullable', 'integer', 'min:0', 'max:4'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'customer_note' => ['nullable', 'string', 'max:2000'],
            'ignore_external_calendar_conflicts' => ['sometimes', 'boolean'],
        ]);
    }

    private function authorizeExternalCalendarOverride(bool $requested): void
    {
        abort_if($requested && ! auth()->user()?->isEstablishmentManager(), 403, __('messages.errors.establishment_manager_required'));
    }

    private function appendExternalCalendarOverrideAudit(?string $notes): string
    {
        $audit = __('messages.admin.external_calendar_override_audit', [
            'user' => auth()->user()->name,
            'date' => now()->toDateTimeString(),
        ]);

        return trim(trim((string) $notes).PHP_EOL.$audit);
    }

    private function ensureReservationRules(Property $property, Carbon $checkIn, Carbon $checkOut, array $validated): void
    {
        $nights = $checkIn->diffInDays($checkOut);
        $guests = (int) $validated['adults'] + (int) ($validated['children'] ?? 0);

        if ($nights < (int) ($property->minimum_stay ?? 1)) {
            throw ValidationException::withMessages([
                'check_out' => __('messages.properties.minimum_stay_error', ['nights' => $property->minimum_stay]),
            ]);
        }

        if ($property->max_guests && $guests > $property->max_guests) {
            throw ValidationException::withMessages([
                'adults' => __('messages.errors.reservation_capacity_exceeded'),
            ]);
        }
    }

    private function persistReservation(array $validated, Property $property, Carbon $checkIn, Carbon $checkOut): Reservation
    {
        $pricing = $this->calculatePricing($property, $checkIn, $checkOut, (int) $validated['adults'], (int) ($validated['children'] ?? 0));
        $guest = ReservationGuest::query()->firstOrCreate(
            ['email' => strtolower($validated['email'])],
            ['full_name' => $validated['full_name'], 'phone' => $validated['phone'] ?? null, 'country' => $validated['country'] ?? null]
        );

        return DB::transaction(function () use ($validated, $property, $checkIn, $checkOut, $guest, $pricing): Reservation {
            $reservation = Reservation::query()->create([
                'property_id' => $property->id,
                'guest_id' => $guest->id,
                'reservation_ref' => 'AFK-' . strtoupper(Str::random(6)) . '-' . now()->format('ymd'),
                'status' => 'pending',
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'adults' => $validated['adults'],
                'children' => $validated['children'] ?? 0,
                'infants' => $validated['infants'] ?? 0,
                'currency' => $pricing['currency'],
                'email' => strtolower($validated['email']),
                'locale' => $validated['locale'] ?? null,
                'subtotal' => $pricing['subtotal'],
                'fees' => $pricing['fees'],
                'taxes' => $pricing['taxes'],
                'total_amount' => $pricing['total_amount'],
                'source' => 'admin',
                'notes' => $validated['notes'] ?? null,
                'customer_note' => $validated['customer_note'] ?? null,
            ]);

            ReservationPriceLine::query()->insert($this->priceLines($reservation, $pricing));

            return $reservation;
        });
    }

    private function calculatePricing(
        Property $property,
        Carbon $checkIn,
        Carbon $checkOut,
        int $adults = 1,
        int $children = 0,
        Collection|array $features = [],
    ): array
    {
        return PricingCalculator::calculate($property, $checkIn, $checkOut, $adults, $children, $features);
    }

    private function existingReservationFeatures(Reservation $reservation): Collection
    {
        $prefixes = collect(['en', 'fr'])->map(
            fn (string $locale): string => rtrim(__('messages.pricing.extra_option', ['name' => ''], $locale)),
        );

        return $reservation->priceLines()
            ->get()
            ->map(function (ReservationPriceLine $line) use ($prefixes): ?PropertyFeature {
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($line->label, $prefix)) {
                        $name = trim(substr($line->label, strlen($prefix)), " :\t\n\r\0\x0B");

                        if ($name !== '') {
                            return new PropertyFeature([
                                'name' => $name,
                                'cost_xof' => $line->amount,
                            ]);
                        }
                    }
                }

                return null;
            })
            ->filter()
            ->values();
    }

    private function priceLines(Reservation $reservation, array $pricing): array
    {
        $timestamp = now();

        return array_map(function (array $line) use ($reservation, $timestamp): array {
            return array_merge($line, [
                'reservation_id' => $reservation->id,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
        }, $pricing['price_lines']);
    }
}
