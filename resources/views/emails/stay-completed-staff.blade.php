@extends('emails.layouts.reservation')

@section('email-preheader', __('messages.imports.completed_email_subject', ['reference' => $reservation_ref]))
@section('email-eyebrow', __('messages.imports.completed_email_eyebrow'))
@section('email-title', __('messages.imports.completed_email_heading'))

@section('email-content')
    <p style="margin:0 0 20px;">{{ __('messages.imports.completed_email_intro') }}</p>

    <x-email.card tone="info">
        <table width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;">
            <x-email.row :label="__('messages.checkout.reference')">{{ $reservation_ref }}</x-email.row>
            <x-email.row :label="__('messages.checkout.property')">{{ $property_name }}</x-email.row>
            <x-email.row :label="__('messages.admin.guest')">{{ $guest_name ?: __('messages.imports.anonymous_guest') }}</x-email.row>
            <x-email.row :label="__('messages.admin.phone')">{{ $guest_phone ?: '—' }}</x-email.row>
            <x-email.row :label="__('messages.admin.check_in')">{{ $check_in }}</x-email.row>
            <x-email.row :label="__('messages.admin.check_out')">{{ $check_out }}</x-email.row>
        </table>
    </x-email.card>

    <x-email.button :href="$reservation_url">{{ __('messages.imports.completed_email_action') }}</x-email.button>
@endsection
