@if ($reservation->isImported())
    <x-badge variant="info" size="sm">{{ __('messages.imports.source_' . $reservation->source) }}</x-badge>
    @if ($reservation->locally_modified_at)<x-badge variant="neutral" size="sm">{{ __('messages.imports.badge_modified') }}</x-badge>@endif
    @if ($reservation->import_changed_at)<x-badge variant="warning" size="sm">{{ __('messages.imports.badge_updated') }}</x-badge>@endif
    @if ($reservation->needs_review_reason)<x-badge variant="error" size="sm">{{ __('messages.imports.badge_review') }}: {{ __('messages.imports.review_' . $reservation->needs_review_reason) }}</x-badge>@endif
@endif
