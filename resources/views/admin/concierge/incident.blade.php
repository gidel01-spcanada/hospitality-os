@extends('layouts.app')

@section('title', __('messages.incidents.report_title') . ' · ' . $reservation->reservation_ref)

@section('content')
<div class="container concierge-handover-page">
    <a class="concierge-handover-back" href="{{ route('admin.reservations.show', $reservation) }}">← {{ __('messages.admin.back') }}</a>
    <header class="concierge-handover-header">
        <span>{{ $reservation->property?->name }}</span>
        <h1>{{ __('messages.incidents.report_title') }}</h1>
        <p>{{ $reservation->guest?->full_name ?: $reservation->email }} · {{ $reservation->reservation_ref }}</p>
    </header>
    <form method="POST" action="{{ route('admin.reservations.incidents.store', $reservation) }}" enctype="multipart/form-data" class="concierge-handover-form">
        @csrf
        <section class="concierge-step-card">
            <span class="concierge-step-number">!</span>
            <div><h2>{{ __('messages.incidents.details') }}</h2><p>{{ __('messages.incidents.private_notice') }}</p></div>
            <label>{{ __('messages.incidents.category') }}<select name="category" required>@foreach (['damage','missing_item','maintenance','safety','cleanliness','other'] as $category)<option value="{{ $category }}">{{ __('messages.incidents.category_' . $category) }}</option>@endforeach</select></label>
            <label>{{ __('messages.incidents.severity') }}<select name="severity" required>@foreach (['low','medium','high','urgent'] as $severity)<option value="{{ $severity }}">{{ __('messages.incidents.severity_' . $severity) }}</option>@endforeach</select></label>
            <label>{{ __('messages.incidents.description') }}<textarea name="description" rows="5" maxlength="3000" required placeholder="{{ __('messages.incidents.description_placeholder') }}"></textarea></label>
            <label>{{ __('messages.incidents.estimated_amount') }} ({{ $reservation->currency }})<input name="estimated_amount" type="number" min="0" step="0.01" inputmode="decimal"></label>
            <label>{{ __('messages.incidents.photos') }}<input name="photos[]" type="file" accept="image/*" capture="environment" multiple required data-photo-preview-input></label>
        </section>
        <div class="concierge-sticky-submit"><button type="submit" class="btn btn-danger btn-full">{{ __('messages.incidents.submit') }}</button></div>
    </form>
</div>
@endsection
