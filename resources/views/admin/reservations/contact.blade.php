@extends('layouts.admin')

@section('title', __('messages.imports.contact_title'))

@section('content')
<div class="admin-page-header">
    <h1 class="admin-page-title">{{ __('messages.imports.contact_title') }} · {{ $reservation->reservation_ref }}</h1>
    <p class="admin-page-description">{{ __('messages.imports.locked') }}</p>
</div>

<x-card>
    @if ($errors->any())
        <div class="form-alert form-alert-error" role="alert" tabindex="-1">
            <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <form method="POST" action="{{ route('admin.reservations.update', $reservation) }}">
        @csrf
        @method('PUT')
        <x-form-group title="{{ __('messages.admin.guest_details') }}" description="{{ $reservation->guest?->full_name ?? __('messages.imports.anonymous_guest') }}">
            <x-input name="email" label="{{ __('messages.common.email') }}" type="email" value="{{ old('email', $reservation->email) }}" />
            <x-input name="phone" label="{{ __('messages.admin.phone') }}" value="{{ old('phone', $reservation->guest?->phone) }}" />
        </x-form-group>
        <div class="form-actions">
            <x-button type="submit" variant="primary">{{ __('messages.imports.save_contact') }}</x-button>
            <x-button tag="a" href="{{ route('admin.reservations.show', $reservation) }}" variant="secondary">{{ __('messages.admin.cancel') }}</x-button>
        </div>
    </form>
</x-card>
@endsection
