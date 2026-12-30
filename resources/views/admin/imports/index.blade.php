@extends('layouts.admin')

@section('title', __('messages.imports.title'))

@section('content')
<div class="admin-page-header">
    <h1 class="admin-page-title">{{ __('messages.imports.title') }}</h1>
    <p class="admin-page-description">{{ __('messages.imports.description') }}</p>
</div>

@if (session('status'))
    <div class="form-alert form-alert-success" role="status">{{ session('status') }}</div>
@endif
@if ($errors->any())
    <div class="form-alert form-alert-error" role="alert">
        <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
@endif

<x-card>
    <form method="POST" action="{{ route('admin.imports.upload') }}" enctype="multipart/form-data">
        @csrf
        <div>
            <label for="source">{{ __('messages.imports.platform') }}</label>
            <select id="source" name="source" class="input-md" required>
                <option value="booking" @selected(old('source') === 'booking')>{{ __('messages.imports.source_booking') }}</option>
                <option value="airbnb" @selected(old('source') === 'airbnb')>{{ __('messages.imports.source_airbnb') }}</option>
            </select>
        </div>
        <div>
            <label for="file">{{ __('messages.imports.file') }}</label>
            <input id="file" name="file" type="file" accept=".csv,.txt,.xls,.xlsx" required>
            <p class="form-help">{{ __('messages.imports.file_help') }}</p>
        </div>
        <div class="form-actions">
            <x-button type="submit" variant="primary">{{ __('messages.imports.preview') }}</x-button>
        </div>
    </form>
</x-card>

<x-card>
    <h2>{{ __('messages.imports.history') }}</h2>
    @forelse ($imports as $import)
        <div>
            <p><strong>{{ $import->created_at->translatedFormat('d M Y · H:i') }}</strong> · {{ __('messages.imports.source_' . $import->source) }} · {{ $import->filename }} · {{ $import->user?->name }}</p>
            <p>{{ __('messages.imports.applied', ['created' => $import->summary['created'], 'updated' => $import->summary['updated'], 'linked' => $import->summary['linked'], 'unchanged' => $import->summary['unchanged'], 'held' => count($import->summary['held'])]) }}</p>
            @if ($import->summary['held'])
                <details>
                    <summary>{{ __('messages.imports.held_rows') }}</summary>
                    <ul>
                        @foreach ($import->summary['held'] as $held)
                            <li>{{ __('messages.imports.line') }} {{ $held['line'] }} · {{ $held['reference'] }} · {{ __('messages.imports.reason_' . $held['reason']) }}</li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </div>
    @empty
        <p>{{ __('messages.imports.no_history') }}</p>
    @endforelse
</x-card>
@endsection
