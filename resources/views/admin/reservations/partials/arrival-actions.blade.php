{{-- Presence markers for imported stays; they never change the reservation status. --}}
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
        <form method="POST" action="{{ route('admin.reservations.arrival.update', $reservation) }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="action" value="{{ $action }}">
            <button type="submit" class="btn btn-small {{ $class }}">{{ __('messages.imports.action_' . $action) }}</button>
        </form>
    @endforeach
</div>
