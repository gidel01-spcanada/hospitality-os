<div class="concierge-mobile-home">
    <header class="concierge-today-header">
        <div>
            <span class="concierge-eyebrow">{{ __('messages.concierge.today') }}</span>
            <h1>{{ __('messages.concierge.greeting', ['name' => \Illuminate\Support\Str::before($user->name, ' ')]) }}</h1>
            <p>{{ now()->translatedFormat('l d M Y') }}</p>
        </div>
        <a class="concierge-search-shortcut" href="{{ route('admin.reservations.index', ['focus_search' => 1]) }}" aria-label="{{ __('messages.admin.search_reservations') }}">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
        </a>
    </header>
    @if ($user->isEstablishmentManager())
        <form method="POST" action="{{ route('admin.concierge-mode.toggle') }}" class="concierge-mode-exit">
            @csrf
            <button type="submit" class="btn btn-ghost btn-small">{{ __('messages.concierge.exit_mode') }}</button>
        </form>
    @endif

    <div class="concierge-alert-optin" data-operations-alert-optin>
        <div>
            <strong>{{ __('messages.concierge.alerts_title') }}</strong>
            <span>{{ __('messages.concierge.alerts_description') }}</span>
        </div>
        <button type="button" class="btn btn-ghost btn-small" data-operations-notification-button
            data-enable-label="{{ __('messages.concierge.enable_alerts') }}"
            data-disable-label="{{ __('messages.concierge.disable_alerts') }}"
            data-enabled-label="{{ __('messages.concierge.alerts_enabled') }}"
            data-denied-label="{{ __('messages.concierge.alerts_denied') }}"
            data-unavailable-label="{{ __('messages.concierge.alerts_unavailable') }}">
            {{ __('messages.concierge.enable_alerts') }}
        </button>
    </div>

    @if ($upcomingArrivals->isNotEmpty())
        <section class="concierge-upcoming-arrivals" aria-labelledby="concierge-upcoming-arrivals-title">
            <div class="concierge-upcoming-heading">
                <div>
                    <strong id="concierge-upcoming-arrivals-title">{{ __('messages.concierge.upcoming_arrivals') }}</strong>
                    <span>{{ __('messages.concierge.prepare_upcoming_arrivals') }}</span>
                </div>
                <a href="{{ route('admin.arrivals.index') }}">{{ __('messages.concierge.view_all') }}</a>
            </div>
            <div class="concierge-upcoming-list">
                @foreach ($upcomingArrivals as $reservation)
                    @php($guestName = $reservation->guest?->full_name ?: $reservation->user?->name ?: $reservation->email ?: __('messages.imports.anonymous_guest'))
                    <a class="concierge-upcoming-card" href="{{ route('admin.reservations.show', $reservation) }}">
                        <time datetime="{{ $reservation->check_in->toDateString() }}">{{ $reservation->check_in->translatedFormat('d M') }}</time>
                        <h2>{{ $guestName }}</h2>
                        <span>{{ $reservation->property?->name }}</span>
                        <small>{{ $reservation->reservation_ref }}</small>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if ($attentionItems->isNotEmpty())
        <section class="concierge-attention" aria-labelledby="concierge-attention-title">
            <div class="concierge-attention-heading">
                <h2 id="concierge-attention-title">{{ __('messages.concierge.attention_title') }}</h2>
                <span>{{ $attentionItems->count() }}</span>
            </div>
            <div class="concierge-attention-list">
                @foreach ($attentionItems as $item)
                    <div class="concierge-attention-item is-{{ $item['type'] }}">
                        <a href="{{ $item['url'] }}" class="concierge-attention-main">
                            <strong>{{ $item['title'] }}</strong>
                            <span>{{ $item['detail'] }}</span>
                            <i aria-hidden="true">›</i>
                        </a>
                        @if (isset($item['reservation']) && in_array($item['type'], ['checkin', 'checkout'], true))
                            <div class="concierge-attention-actions">
                                @if ($item['type'] === 'checkin')
                                    @foreach (['no_show' => 'mark_no_show', 'cancelled' => 'mark_cancelled'] as $status => $label)
                                        <form method="POST" action="{{ route('admin.reservations.update-status', $item['reservation']) }}">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="status" value="{{ $status }}">
                                            <input type="hidden" name="return_to" value="concierge_dashboard">
                                            <button type="submit" class="btn btn-ghost btn-small" data-confirm-message="{{ __('messages.concierge.quick_status_confirm', ['status' => __('messages.admin.status_' . $status)]) }}">{{ __('messages.concierge.' . $label) }}</button>
                                        </form>
                                    @endforeach
                                @else
                                    <form method="POST" action="{{ route('admin.reservations.update-status', $item['reservation']) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="status" value="completed">
                                        <input type="hidden" name="return_to" value="concierge_dashboard">
                                        <button type="submit" class="btn btn-primary btn-small" data-confirm-message="{{ __('messages.concierge.quick_status_confirm', ['status' => __('messages.admin.status_completed')]) }}">{{ __('messages.concierge.mark_checked_out') }}</button>
                                    </form>
                                @endif
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <section class="concierge-metrics" aria-label="{{ __('messages.concierge.daily_metrics') }}">
        @foreach ($operationsMetrics as $metric)
            @php($percent = $metric['total'] > 0 ? min(100, round(($metric['completed'] / $metric['total']) * 100)) : 100)
            <article class="concierge-metric-card metric-{{ $metric['key'] }}">
                <div><strong>{{ $metric['completed'] }}</strong><span>/ {{ $metric['total'] }}</span></div>
                <p>{{ $metric['label'] }}</p>
                <i><b style="width: {{ $percent }}%"></b></i>
            </article>
        @endforeach
    </section>

    <section class="concierge-shift-handoff">
        <div>
            <strong>{{ __('messages.concierge.shift_handoff') }}</strong>
            <span>{{ __('messages.concierge.shift_handoff_help') }}</span>
        </div>
        <form method="POST" action="{{ route('admin.shift-handoff.store') }}">
            @csrf
            <textarea name="note" rows="3" maxlength="3000" required placeholder="{{ __('messages.concierge.shift_note_placeholder') }}">{{ old('note', $latestHandoff?->note) }}</textarea>
            <div class="concierge-shift-actions">
                <button type="button" class="btn btn-ghost" data-copy-text="{{ $shiftSummary }}" data-copy-success="{{ __('messages.concierge.shift_copied') }}" data-copy-error="{{ __('messages.concierge.shift_copy_failed') }}">{{ __('messages.concierge.copy_shift') }}</button>
                <a class="btn btn-ghost whatsapp-action" href="https://wa.me/?text={{ urlencode($shiftSummary) }}" target="_blank" rel="noopener"><x-social-icon network="whatsapp" />{{ __('messages.concierge.share_shift') }}</a>
                <button type="submit" class="btn btn-primary">{{ __('messages.concierge.save_shift') }}</button>
            </div>
        </form>
    </section>

    @if ($todayCleaningVisits->isNotEmpty())
        @php($cleaningShareText = $todayCleaningVisits->map(fn ($visit) => __('messages.cleaning.text_schedule_line', ['time' => $visit->scheduled_at->format('H:i'), 'property' => $visit->property->name, 'assignee' => $visit->assignee_name, 'duration' => $visit->duration_minutes, 'instructions' => filled($visit->instructions) ? ' · ' . $visit->instructions : '']))->prepend(__('messages.cleaning.text_schedule_heading', ['date' => today()->translatedFormat('l d M Y')]))->implode(PHP_EOL))
        <div class="concierge-cleaning-share">
            <div>
                <strong>{{ __('messages.cleaning.today_schedule') }}</strong>
                <span>{{ trans_choice('messages.cleaning.visit_count', $todayCleaningVisits->count(), ['count' => $todayCleaningVisits->count()]) }}</span>
            </div>
            <button type="button" class="btn btn-ghost" data-copy-text="{{ $cleaningShareText }}" data-copy-success="{{ __('messages.cleaning.schedule_copied') }}" data-copy-error="{{ __('messages.cleaning.schedule_copy_failed') }}">{{ __('messages.cleaning.copy_schedule') }}</button>
            <a class="btn btn-primary whatsapp-action" href="https://wa.me/?text={{ urlencode($cleaningShareText) }}" target="_blank" rel="noopener"><x-social-icon network="whatsapp" />{{ __('messages.cleaning.share_whatsapp') }}</a>
        </div>
    @endif

    <div class="concierge-tabs" role="tablist" aria-label="{{ __('messages.concierge.daily_work') }}">
        <button type="button" class="is-active" data-concierge-tab="arrivals">{{ __('messages.concierge.arrivals') }} <span>{{ $todayArrivals->count() }}</span></button>
        <button type="button" data-concierge-tab="departures">{{ __('messages.concierge.departures') }} <span>{{ $todayDepartures->count() }}</span></button>
        <button type="button" data-concierge-tab="tomorrow">{{ __('messages.imports.tomorrow') }} <span>{{ $tomorrowArrivals->count() }}</span></button>
        <button type="button" data-concierge-tab="payments">{{ __('messages.concierge.payments') }} <span>{{ $deferredPaymentReservations->count() }}</span></button>
    </div>

    @if ($todayArrivals->isNotEmpty())
        <form method="POST" action="{{ route('admin.cleaning.quick-schedule') }}" class="concierge-batch-cleaning">
            @csrf
            <input type="hidden" name="timing" value="before_checkin">
            @foreach ($todayArrivals as $reservation)<input type="hidden" name="reservation_ids[]" value="{{ $reservation->id }}">@endforeach
            <button type="submit" class="btn btn-primary btn-full">{{ trans_choice('messages.cleaning.quick_batch_before_checkin', $todayArrivals->count(), ['count' => $todayArrivals->count()]) }}</button>
        </form>
    @endif
    @if ($todayDepartures->isNotEmpty())
        <form method="POST" action="{{ route('admin.cleaning.quick-schedule') }}" class="concierge-batch-cleaning">
            @csrf
            <input type="hidden" name="timing" value="after_checkout">
            @foreach ($todayDepartures as $reservation)<input type="hidden" name="reservation_ids[]" value="{{ $reservation->id }}">@endforeach
            <button type="submit" class="btn btn-ghost btn-full">{{ trans_choice('messages.cleaning.quick_batch_after_checkout', $todayDepartures->count(), ['count' => $todayDepartures->count()]) }}</button>
        </form>
    @endif

    @foreach (['arrivals' => $todayArrivals, 'departures' => $todayDepartures, 'tomorrow' => $tomorrowArrivals, 'payments' => $deferredPaymentReservations] as $tab => $reservations)
        <section class="concierge-task-panel {{ $tab === 'arrivals' ? 'is-active' : '' }}" data-concierge-panel="{{ $tab }}">
            @forelse ($reservations as $reservation)
                @php($isCheckout = $tab === 'departures')
                @php($isPayment = $tab === 'payments')
                @php($summary = $isPayment ? \App\Support\ReservationSummary::make($reservation) : null)
                @php($thread = $messageThreads->get($reservation->user_id . ':' . $reservation->property?->establishment_id))
                <article class="concierge-task-card">
                    <div class="concierge-task-heading">
                        <div>
                            <span class="concierge-task-time">{{ ($isPayment ? $reservation->payment_due_at : ($isCheckout ? $reservation->check_out : $reservation->check_in))->translatedFormat('d M') }}</span>
                            <h2>{{ $reservation->guest?->full_name ?: $reservation->user?->name ?: $reservation->email ?: __('messages.imports.anonymous_guest') }}</h2>
                            <p>{{ $reservation->property?->name }} · {{ __('messages.admin.travelers_summary', ['adults' => $reservation->adults, 'children' => $reservation->children, 'infants' => $reservation->infants]) }}</p>
                        </div>
                        <x-badge variant="{{ in_array($reservation->status, ['confirmed', 'checked_in'], true) ? 'success' : 'warning' }}" size="sm">{{ __('messages.admin.status_' . $reservation->status) }}</x-badge>
                    </div>
                    <div class="concierge-task-meta">
                        <span>{{ \App\Support\ReservationSummary::money($summary['due'] ?? $reservation->total_amount, $reservation->currency) }}</span>
                        <span>{{ $reservation->reservation_ref }}</span>
                    </div>
                    <div class="concierge-task-actions">
                        @if ($reservation->guest?->phone)
                            <a class="btn btn-ghost concierge-icon-action" href="tel:{{ preg_replace('/[^0-9+]/', '', $reservation->guest->phone) }}" aria-label="{{ __('messages.admin.phone') }}">☎</a>
                            <a class="btn btn-ghost concierge-icon-action whatsapp-action" href="https://wa.me/{{ preg_replace('/\D+/', '', $reservation->guest->phone) }}" target="_blank" rel="noopener" aria-label="{{ __('messages.admin.contact_whatsapp') }}"><x-social-icon network="whatsapp" /></a>
                        @endif
                        @if ($thread)
                            <a class="btn btn-ghost concierge-icon-action" href="{{ route('admin.messages.show', $thread) }}" aria-label="{{ __('messages.messages.title') }}">✉</a>
                        @endif
                        <a class="btn btn-ghost" href="{{ route('admin.reservations.show', $reservation) }}">{{ __('messages.admin.view') }}</a>
                        <a class="btn btn-ghost" href="{{ route('admin.reservations.incidents.create', $reservation) }}">{{ __('messages.incidents.report') }}</a>
                        <form method="POST" action="{{ route('admin.cleaning.quick-schedule') }}" class="concierge-inline-cleaning">
                            @csrf
                            <input type="hidden" name="timing" value="{{ $isCheckout ? 'after_checkout' : 'before_checkin' }}">
                            <input type="hidden" name="reservation_ids[]" value="{{ $reservation->id }}">
                            <button type="submit" class="btn btn-ghost">{{ __('messages.cleaning.quick_schedule_one') }}</button>
                        </form>
                        @if ($isPayment)
                            @php($paymentReminder = __('messages.concierge.payment_reminder', ['name' => $reservation->guest?->full_name ?: $reservation->email, 'amount' => \App\Support\ReservationSummary::money($summary['due'] ?? 0, $reservation->currency), 'brand' => \App\Support\PlatformBrand::name()]))
                            @if ($reservation->guest?->phone)
                                <a class="btn btn-ghost whatsapp-action" href="https://wa.me/{{ preg_replace('/\D+/', '', $reservation->guest->phone) }}?text={{ urlencode($paymentReminder) }}" target="_blank" rel="noopener"><x-social-icon network="whatsapp" />{{ __('messages.concierge.send_payment_reminder') }}</a>
                            @endif
                            <a class="btn btn-primary concierge-primary-action" href="{{ route('admin.reservations.collect-payment', $reservation) }}">{{ __('messages.concierge.collect_payment') }}</a>
                        @else
                            <a class="btn btn-primary concierge-primary-action" href="{{ route('admin.reservations.handover', [$reservation, $isCheckout ? 'check-out' : 'check-in']) }}">{{ $isCheckout ? __('messages.concierge.start_checkout') : __('messages.concierge.start_checkin') }}</a>
                        @endif
                    </div>
                </article>
            @empty
                <div class="concierge-empty">
                    <strong>{{ $tab === 'departures' ? __('messages.concierge.no_departures') : __('messages.concierge.no_arrivals') }}</strong>
                </div>
            @endforelse
        </section>
    @endforeach
</div>
