@php($isCheckIn = $stage === 'check-in')
@extends('layouts.app')

@section('title', ($isCheckIn ? __('messages.handover.arrival_capture') : __('messages.handover.departure_capture')) . ' · ' . $reservation->reservation_ref)

@section('content')
<div class="container concierge-handover-page">
    <a class="concierge-handover-back" href="{{ route('admin.dashboard') }}">← {{ __('messages.concierge.back_today') }}</a>
    <header class="concierge-handover-header">
        <span>{{ $reservation->property?->name }}</span>
        <h1>{{ $isCheckIn ? __('messages.concierge.checkin_title') : __('messages.concierge.checkout_title') }}</h1>
        <p>{{ $reservation->guest?->full_name ?: $reservation->email }} · {{ $reservation->reservation_ref }}</p>
        <div class="concierge-progress"><span>{{ $isCheckIn ? 1 : 1 }}</span><div><i style="width: 12%"></i></div><span>{{ $isCheckIn ? 6 : 5 }}</span></div>
    </header>

    <form method="POST" action="{{ route('admin.reservations.arrival.update', $reservation) }}" enctype="multipart/form-data" class="concierge-handover-form" data-concierge-handover-form data-draft-key="concierge-handover-{{ $reservation->id }}-{{ $stage }}" data-draft-saved-label="{{ __('messages.concierge.draft_saved') }}" data-draft-restored-label="{{ __('messages.concierge.draft_restored') }}" data-offline-message="{{ __('messages.concierge.offline_saved') }}" data-queued-label="{{ __('messages.concierge.offline_queued') }}" data-syncing-label="{{ __('messages.concierge.syncing_evidence') }}">
        @csrf
        @method('PATCH')
        <input type="hidden" name="action" value="{{ $isCheckIn ? 'arrived' : 'departed' }}">
        <input type="hidden" name="guided" value="1">
        <input type="hidden" name="return_to_dashboard" value="1">
        <input type="hidden" name="submission_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">

        @if ($isCheckIn)
            <nav class="concierge-step-nav" aria-label="{{ __('messages.concierge.step_navigation') }}">
                @foreach ([__('messages.concierge.verify_guest'), __('messages.concierge.contract_payment'), __('messages.concierge.arrival_meter'), __('messages.concierge.apartment_tour'), __('messages.admin.wifi_configuration')] as $stepLabel)
                    <button type="button" data-concierge-step-jump="{{ $loop->index }}" aria-label="{{ $stepLabel }}"><span>{{ $loop->iteration }}</span><small>{{ $stepLabel }}</small></button>
                @endforeach
            </nav>
            <section class="concierge-step-card">
                <span class="concierge-step-number">1</span>
                <div><span class="concierge-requirement is-required">{{ __('messages.concierge.required') }}</span><h2>{{ __('messages.concierge.verify_guest') }}</h2><p>{{ __('messages.welcome_guide.card_2_body') }}</p></div>
                <label>{{ __('messages.handover.customer_ids') }}<input name="customer_id_photos[]" type="file" accept="image/*" capture="environment" multiple required data-photo-preview-input data-evidence-input></label>
            </section>
            <section class="concierge-step-card">
                <span class="concierge-step-number">2</span>
                <div><span class="concierge-requirement is-required">{{ __('messages.concierge.required') }}</span><h2>{{ __('messages.concierge.contract_payment') }}</h2><p>{{ __('messages.welcome_guide.card_3_body') }}</p></div>
                <label>{{ __('messages.handover.signed_contract') }}<input name="signed_contract_photo" type="file" accept="image/*" capture="environment" required data-photo-preview-input data-evidence-input></label>
                <label>{{ __('messages.handover.payment_type') }}<select name="arrival_payment_type" data-draft-field><option value="deposit">{{ __('messages.handover.deposit') }}</option><option value="payment">{{ __('messages.handover.payment') }}</option></select></label>
                <label>{{ __('messages.handover.payment_amount') }} ({{ $reservation->currency }})<input name="arrival_payment_amount" type="number" min="0" step="0.01" inputmode="decimal" data-draft-field data-evidence-input></label>
                <label>{{ __('messages.handover.payment_photo') }}<input name="arrival_payment_photo" type="file" accept="image/*" capture="environment" data-photo-preview-input></label>
                <label class="concierge-deferred-payment">
                    <span><input type="checkbox" name="defer_payment" value="1" data-deferred-payment-toggle> {{ __('messages.concierge.defer_payment') }}</span>
                    <small>{{ __('messages.concierge.defer_payment_help') }}</small>
                </label>
                <div class="concierge-deferred-payment-fields" data-deferred-payment-fields hidden>
                    <label>{{ __('messages.concierge.payment_due_at') }}<input type="date" name="payment_due_at" min="{{ today()->toDateString() }}" value="{{ today()->addDay()->toDateString() }}" data-draft-field></label>
                    <label>{{ __('messages.concierge.defer_reason') }}<textarea name="payment_deferred_reason" rows="2" maxlength="1000" data-draft-field></textarea></label>
                </div>
            </section>
            <section class="concierge-step-card">
                <span class="concierge-step-number">3</span>
                <div><span class="concierge-requirement is-required">{{ __('messages.concierge.required') }}</span><h2>{{ __('messages.concierge.arrival_meter') }}</h2><p>{{ __('messages.welcome_guide.card_4_body') }}</p></div>
                <label>{{ __('messages.handover.meter_reading') }}<input name="arrival_meter_reading" type="text" inputmode="decimal" maxlength="50" required data-draft-field data-evidence-input></label>
                <label>{{ __('messages.handover.meter_photo') }}<input name="arrival_meter_photo" type="file" accept="image/*" capture="environment" required data-photo-preview-input data-evidence-input></label>
            </section>
            <section class="concierge-step-card concierge-review-card">
                <span class="concierge-step-number">4</span>
                <div><h2>{{ __('messages.concierge.apartment_tour') }}</h2><p>{{ __('messages.welcome_guide.card_5_body') }}</p></div>
                <label class="concierge-confirm-check"><input type="checkbox" name="tour_confirmed" value="1" required data-evidence-input> <span>{{ __('messages.concierge.tour_confirmed') }}</span></label>
            </section>
            <section class="concierge-step-card">
                <span class="concierge-step-number">5</span>
                <div><h2>{{ __('messages.admin.wifi_configuration') }}</h2><p>{{ $reservation->property?->wifi_ssid ?: __('messages.concierge.no_wifi') }}</p></div>
                @if ($reservation->property?->wifi_ssid)<code>{{ $reservation->property->wifi_password }}</code>@endif
            </section>
        @else
            <nav class="concierge-step-nav" aria-label="{{ __('messages.concierge.step_navigation') }}">
                @foreach ([__('messages.concierge.departure_meter'), __('messages.handover.electricity_amount'), __('messages.handover.closing_balance_amount'), __('messages.concierge.departure_review')] as $stepLabel)
                    <button type="button" data-concierge-step-jump="{{ $loop->index }}" aria-label="{{ $stepLabel }}"><span>{{ $loop->iteration }}</span><small>{{ $stepLabel }}</small></button>
                @endforeach
            </nav>
            <section class="concierge-step-card">
                <span class="concierge-step-number">1</span>
                <div><span class="concierge-requirement is-required">{{ __('messages.concierge.required') }}</span><h2>{{ __('messages.concierge.departure_meter') }}</h2></div>
                <label>{{ __('messages.handover.meter_reading') }}<input name="departure_meter_reading" type="text" inputmode="decimal" maxlength="50" required data-draft-field data-evidence-input></label>
                <label>{{ __('messages.handover.meter_photo') }}<input name="departure_meter_photo" type="file" accept="image/*" capture="environment" required data-photo-preview-input data-evidence-input></label>
            </section>
            <section class="concierge-step-card">
                <span class="concierge-step-number">2</span>
                <div><span class="concierge-requirement">{{ __('messages.concierge.optional') }}</span><h2>{{ __('messages.handover.electricity_amount') }}</h2></div>
                <label>{{ __('messages.handover.electricity_amount') }} ({{ $reservation->currency }})<input name="electricity_amount" type="number" min="0" step="0.01" inputmode="decimal" data-draft-field></label>
                <label>{{ __('messages.handover.electricity_photo') }}<input name="electricity_photo" type="file" accept="image/*" capture="environment" data-photo-preview-input></label>
            </section>
            <section class="concierge-step-card">
                <span class="concierge-step-number">3</span>
                <div><span class="concierge-requirement">{{ __('messages.concierge.optional') }}</span><h2>{{ __('messages.handover.closing_balance_amount') }}</h2></div>
                <label>{{ __('messages.handover.closing_balance_amount') }} ({{ $reservation->currency }})<input name="closing_balance_amount" type="number" min="0" step="0.01" inputmode="decimal" data-draft-field></label>
                <label>{{ __('messages.handover.closing_balance_photo') }}<input name="closing_balance_photo" type="file" accept="image/*" capture="environment" data-photo-preview-input></label>
            </section>
            <section class="concierge-step-card concierge-review-card">
                <span class="concierge-step-number">4</span>
                <div><h2>{{ __('messages.concierge.departure_review') }}</h2><p>{{ __('messages.concierge.departure_review_help') }}</p></div>
                <label class="concierge-confirm-check"><input type="checkbox" name="departure_review_confirmed" value="1" required data-evidence-input> <span>{{ __('messages.concierge.departure_confirmed') }}</span></label>
            </section>
        @endif

        <label class="concierge-auto-cleaning">
            <input type="checkbox" name="schedule_cleaning" value="1" checked>
            <span>{{ $isCheckIn ? __('messages.cleaning.schedule_before_checkin') : __('messages.cleaning.schedule_after_checkout') }}</span>
        </label>

        <section class="concierge-evidence-summary" data-evidence-summary>
            <strong>{{ __('messages.concierge.evidence_summary') }}</strong>
            <span data-evidence-summary-text>{{ __('messages.concierge.evidence_pending') }}</span>
            <button type="button" class="btn btn-ghost btn-small" data-handover-summary-toggle aria-expanded="false">{{ __('messages.concierge.review_before_submit') }}</button>
            <ul data-handover-missing-list hidden></ul>
        </section>

        <div class="concierge-sticky-submit">
            <p class="concierge-draft-status" data-handover-draft-status role="status" aria-live="polite"></p>
            <p class="concierge-connection-status" data-handover-connection-status role="status" aria-live="polite"></p>
            <button type="button" class="btn btn-ghost btn-full" data-handover-retry hidden>{{ __('messages.concierge.retry_upload') }}</button>
            <button type="submit" class="btn btn-primary btn-full" data-handover-submit data-online-label="{{ $isCheckIn ? __('messages.concierge.complete_checkin') : __('messages.concierge.complete_checkout') }}" data-offline-label="{{ __('messages.concierge.offline_waiting') }}" data-uploading-label="{{ __('messages.concierge.uploading_evidence') }}">{{ $isCheckIn ? __('messages.concierge.complete_checkin') : __('messages.concierge.complete_checkout') }}</button>
        </div>
    </form>
</div>
@endsection
