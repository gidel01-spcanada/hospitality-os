@extends('layouts.admin')

@section('title', __('messages.imports.preview_title'))

@section('content')
<div class="admin-page-header">
    <h1 class="admin-page-title">{{ __('messages.imports.preview_title') }}</h1>
    <p class="admin-page-description">{{ __('messages.imports.source_' . $pending['source']) }} · {{ $pending['filename'] }}</p>
</div>

@if (session('status'))
    <div class="form-alert form-alert-success" role="status">{{ session('status') }}</div>
@endif

<x-card>
    <h2>{{ __('messages.imports.mapping_title') }}</h2>
    <form method="POST" action="{{ route('admin.imports.map', $token) }}">
        @csrf
        @foreach ($listings as $index => $listing)
            <div>
                <label for="mapping-{{ $index }}">{{ $listing }}</label>
                <input type="hidden" name="mappings[{{ $index }}][listing]" value="{{ $listing }}">
                <select id="mapping-{{ $index }}" name="mappings[{{ $index }}][property_id]" class="input-md">
                    <option value="">{{ __('messages.admin.select_property') }}</option>
                    @foreach ($properties as $property)
                        <option value="{{ $property->id }}" @selected(($mappings[$listing] ?? null) === $property->id)>{{ $property->name }}</option>
                    @endforeach
                </select>
            </div>
        @endforeach
        <div class="form-actions">
            <x-button type="submit" variant="secondary">{{ __('messages.imports.save_mappings') }}</x-button>
        </div>
    </form>
</x-card>

<x-card>
    <p>
        @foreach ($items->countBy('action') as $action => $count)
            <strong>{{ __('messages.imports.action_row_' . $action) }}: {{ $count }}</strong>@if (! $loop->last) · @endif
        @endforeach
    </p>
    <p class="form-help">{{ __('messages.imports.preview_help') }}</p>

    <form method="POST" action="{{ route('admin.imports.apply', $token) }}">
        @csrf
        <div class="admin-table-wrap" tabindex="0" role="region" aria-label="{{ __('messages.imports.preview_title') }}">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>{{ __('messages.imports.line') }}</th>
                        <th>{{ __('messages.admin.guest') }}</th>
                        <th>{{ __('messages.admin.property') }}</th>
                        <th>{{ __('messages.imports.stay') }}</th>
                        <th>{{ __('messages.imports.price') }}</th>
                        <th>{{ __('messages.imports.result') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($items as $item)
                        @php($row = $item['row'])
                        <tr>
                            <td>{{ $row['line'] }}<div class="rsv-muted">{{ $row['external_ref'] }}</div></td>
                            <td>{{ $row['guest_name'] ?: __('messages.imports.anonymous_guest') }}<div>{{ $row['phone'] }}</div></td>
                            <td>{{ $item['property']?->name ?? $row['listing'] }}</td>
                            <td>{{ $row['check_in'] }} → {{ $row['check_out'] }}<div class="rsv-muted">{{ $row['external_status'] }}</div></td>
                            <td>{{ $row['amount'] !== null ? $row['amount'] . ' ' . $row['currency'] : __('messages.imports.price_not_provided') }}</td>
                            <td>
                                <strong>{{ __('messages.imports.action_row_' . $item['action']) }}</strong>
                                @if ($item['action'] === 'held')<div>{{ __('messages.imports.reason_' . $item['reason']) }}</div>@endif
                                @foreach ($item['changes'] as $field => [$old, $new])
                                    <div>{{ __('messages.imports.field_' . $field) }}:
                                        @if ($field === 'property_id')
                                            {{ $properties[$old]?->name ?? $old }} → {{ $properties[$new]?->name ?? $new }}
                                        @elseif ($field === 'status')
                                            {{ __('messages.admin.status_' . $old) }} → {{ __('messages.admin.status_' . $new) }}
                                        @else
                                            {{ $old ?? '—' }} → {{ $new }}
                                        @endif
                                    </div>
                                @endforeach
                                @if ($item['action'] === 'duplicate')
                                    <label for="choice-{{ $row['line'] }}" class="sr-only">{{ __('messages.imports.action_row_duplicate') }}</label>
                                    <select id="choice-{{ $row['line'] }}" name="choices[{{ $row['external_ref'] }}]" class="input-md">
                                        <option value="">{{ __('messages.imports.choice_skip') }}</option>
                                        @foreach ($item['candidates'] as $candidate)
                                            <option value="{{ $candidate->id }}">{{ __('messages.imports.choice_link', ['reference' => $candidate->reservation_ref, 'guest' => $candidate->guest?->full_name]) }}</option>
                                        @endforeach
                                        <option value="create">{{ __('messages.imports.choice_create') }}</option>
                                    </select>
                                @endif
                                @if ($row['warning'])<div class="rsv-muted">{{ __('messages.imports.warning_' . $row['warning']) }}</div>@endif
                                @if ($item['calendar_warning'])<div class="rsv-muted">{{ __('messages.imports.warning_calendar') }}</div>@endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="form-actions">
            <x-button type="submit" variant="primary">{{ __('messages.imports.apply') }}</x-button>
            <x-button tag="a" href="{{ route('admin.imports.index') }}" variant="secondary">{{ __('messages.admin.cancel') }}</x-button>
        </div>
    </form>
</x-card>
@endsection
