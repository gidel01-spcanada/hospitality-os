@extends('layouts.app')

@section('title', __('messages.concierge.collect_payment_title') . ' · ' . $reservation->reservation_ref)

@section('content')
<div class="container concierge-handover-page">
    <a class="concierge-handover-back" href="{{ route('admin.dashboard') }}">← {{ __('messages.concierge.back_today') }}</a>
    <header class="concierge-handover-header">
        <span>{{ $reservation->property?->name }}</span>
        <h1>{{ __('messages.concierge.collect_payment_title') }}</h1>
        <p>{{ $reservation->guest?->full_name ?: $reservation->email }} · {{ $reservation->reservation_ref }}</p>
    </header>
    <section class="concierge-step-card">
        <span class="concierge-step-number">$</span>
        <div>
            <h2>{{ \App\Support\DisplayCurrency::reservation($reservation, 'local') }}</h2>
            <p>{{ __('messages.concierge.payment_due_at') }}: {{ $reservation->payment_due_at?->translatedFormat('d M Y') }}</p>
            <p class="rsv-muted">{{ $reservation->payment_deferred_reason }}</p>
        </div>
        <form method="POST" action="{{ route('admin.reservations.collect-deferred-payment', $reservation) }}" enctype="multipart/form-data" class="concierge-payment-form">
            @csrf
            <label>{{ __('messages.handover.payment_amount') }} ({{ $reservation->currency }})<input name="amount" type="number" min="0.01" step="0.01" inputmode="decimal" required value="{{ max(0, (float) $summary['due']) }}"></label>
            <label>{{ __('messages.receipts.reference_placeholder') }}<input name="provider_reference" type="text" maxlength="120"></label>
            <label>{{ __('messages.receipts.payment_proof') }}<input name="payment_proof" type="file" accept="image/*,application/pdf" capture="environment" required data-photo-preview-input></label>
            <button type="submit" class="btn btn-primary btn-full">{{ __('messages.concierge.collect_payment') }}</button>
        </form>
    </section>
</div>
@endsection
