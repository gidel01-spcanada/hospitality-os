<form method="GET" action="{{ route('admin.reservations.index') }}" class="global-reservation-search" role="search" data-recent-search-form>
    <label class="sr-only" for="global-reservation-search-{{ $searchId }}">{{ __('messages.admin.search_reservations') }}</label>
    <input
        id="global-reservation-search-{{ $searchId }}"
        type="search"
        name="search"
        value="{{ request()->routeIs('admin.reservations.index', 'admin.bookings.index') ? request('search') : '' }}"
        placeholder="{{ __('messages.admin.global_reservation_search_placeholder') }}"
        inputmode="search"
        autocomplete="off"
        maxlength="255"
    >
    <button type="submit" class="btn btn-ghost" aria-label="{{ __('messages.admin.search_reservations') }}" title="{{ __('messages.admin.search_reservations') }}">
        <svg class="icon icon-md" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <circle cx="11" cy="11" r="7"></circle>
            <path d="m20 20-4-4"></path>
        </svg>
    </button>
    <div class="recent-search-chips" data-recent-searches hidden aria-label="{{ __('messages.concierge.recent_searches') }}"></div>
</form>
