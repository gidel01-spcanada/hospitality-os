@if (! $reservation->price_provided)
    <span class="rsv-muted">{{ __('messages.imports.price_not_provided') }}</span>
@else
    <strong>{{ number_format((float) $reservation->total_amount, 2) }} {{ $reservation->currency }}</strong>
    @if ($reservation->source === 'booking')<div class="rsv-muted">{{ __('messages.imports.booking_price') }}</div>@endif
@endif
