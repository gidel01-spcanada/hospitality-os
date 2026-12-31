{{-- Presence markers and private arrival/departure evidence. --}}
@php
    $when = fn ($value) => $value->translatedFormat('d M Y · H:i');
    $actions = [];
    if ($reservation->status !== 'cancelled') {
        if (! $reservation->arrived_at) {
            $actions = ['arrived' => 'btn-primary'];
        } elseif (! $reservation->departed_at) {
            $actions = ['departed' => 'btn-primary', 'undo_arrived' => 'btn-ghost'];
        } else {
            $actions = ['undo_departed' => 'btn-ghost'];
        }
    }
@endphp
@if ($reservation->arrived_at)
    <p class="rsv-muted">{{ __('messages.imports.arrived_by', ['date' => $when($reservation->arrived_at), 'name' => $reservation->arrivedBy?->name ?? '—']) }}</p>
@endif
@if ($reservation->departed_at)
    <p class="rsv-muted">{{ __('messages.imports.departed_by', ['date' => $when($reservation->departed_at), 'name' => $reservation->departedBy?->name ?? '—']) }}</p>
@endif
<div class="admin-row-actions">
    @foreach ($actions as $action => $class)
        <form method="POST" action="{{ route('admin.reservations.arrival.update', $reservation) }}" enctype="multipart/form-data" class="handover-action-form">
            @csrf
            @method('PATCH')
            <input type="hidden" name="action" value="{{ $action }}">
            @if (in_array($action, ['arrived', 'departed'], true))
                <details class="handover-capture">
                    <summary>{{ $action === 'arrived' ? __('messages.handover.arrival_capture') : __('messages.handover.departure_capture') }}</summary>
                    @if ($action === 'arrived')
                        <label for="arrival-meter-reading-{{ $reservation->id }}">{{ __('messages.handover.meter_reading') }}</label>
                        <input id="arrival-meter-reading-{{ $reservation->id }}" name="arrival_meter_reading" type="text" maxlength="50" value="{{ old('arrival_meter_reading') }}">
                        <label for="arrival-meter-photo-{{ $reservation->id }}">{{ __('messages.handover.meter_photo') }}</label>
                        <input id="arrival-meter-photo-{{ $reservation->id }}" name="arrival_meter_photo" type="file" accept="image/jpeg,image/png,image/webp" capture="environment">
                        <label for="customer-id-photos-{{ $reservation->id }}">{{ __('messages.handover.customer_ids') }}</label>
                        <input id="customer-id-photos-{{ $reservation->id }}" name="customer_id_photos[]" type="file" accept="image/jpeg,image/png,image/webp" capture="environment" multiple>
                        <label for="signed-contract-photo-{{ $reservation->id }}">{{ __('messages.handover.signed_contract') }}</label>
                        <input id="signed-contract-photo-{{ $reservation->id }}" name="signed_contract_photo" type="file" accept="image/jpeg,image/png,image/webp" capture="environment">
                        <label for="arrival-payment-type-{{ $reservation->id }}">{{ __('messages.handover.payment_type') }}</label>
                        <select id="arrival-payment-type-{{ $reservation->id }}" name="arrival_payment_type">
                            <option value="deposit">{{ __('messages.handover.deposit') }}</option>
                            <option value="payment">{{ __('messages.handover.payment') }}</option>
                        </select>
                        <label for="arrival-payment-amount-{{ $reservation->id }}">{{ __('messages.handover.payment_amount') }} ({{ $reservation->currency }})</label>
                        <input id="arrival-payment-amount-{{ $reservation->id }}" name="arrival_payment_amount" type="number" min="0" step="0.01" value="{{ old('arrival_payment_amount') }}">
                        <label for="arrival-payment-photo-{{ $reservation->id }}">{{ __('messages.handover.payment_photo') }}</label>
                        <input id="arrival-payment-photo-{{ $reservation->id }}" name="arrival_payment_photo" type="file" accept="image/jpeg,image/png,image/webp" capture="environment">
                    @else
                        <label for="departure-meter-reading-{{ $reservation->id }}">{{ __('messages.handover.meter_reading') }}</label>
                        <input id="departure-meter-reading-{{ $reservation->id }}" name="departure_meter_reading" type="text" maxlength="50" value="{{ old('departure_meter_reading') }}">
                        <label for="departure-meter-photo-{{ $reservation->id }}">{{ __('messages.handover.meter_photo') }}</label>
                        <input id="departure-meter-photo-{{ $reservation->id }}" name="departure_meter_photo" type="file" accept="image/jpeg,image/png,image/webp" capture="environment">
                        <label for="electricity-amount-{{ $reservation->id }}">{{ __('messages.handover.electricity_amount') }} ({{ $reservation->currency }})</label>
                        <input id="electricity-amount-{{ $reservation->id }}" name="electricity_amount" type="number" min="0" step="0.01" value="{{ old('electricity_amount') }}">
                        <label for="electricity-photo-{{ $reservation->id }}">{{ __('messages.handover.electricity_photo') }}</label>
                        <input id="electricity-photo-{{ $reservation->id }}" name="electricity_photo" type="file" accept="image/jpeg,image/png,image/webp" capture="environment">
                        <label for="closing-balance-amount-{{ $reservation->id }}">{{ __('messages.handover.closing_balance_amount') }} ({{ $reservation->currency }})</label>
                        <input id="closing-balance-amount-{{ $reservation->id }}" name="closing_balance_amount" type="number" min="0" step="0.01" value="{{ old('closing_balance_amount') }}">
                        <label for="closing-balance-photo-{{ $reservation->id }}">{{ __('messages.handover.closing_balance_photo') }}</label>
                        <input id="closing-balance-photo-{{ $reservation->id }}" name="closing_balance_photo" type="file" accept="image/jpeg,image/png,image/webp" capture="environment">
                    @endif
                </details>
            @endif
            <button type="submit" class="btn btn-small {{ $class }}">{{ __('messages.imports.action_' . $action) }}</button>
        </form>
    @endforeach
</div>
