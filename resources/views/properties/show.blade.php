@extends('layouts.app')

@section('title', __('messages.seo.property_title', ['name' => $property->localized('name'), 'bedrooms' => $property->bedrooms, 'city' => $property->city, 'brand' => \App\Support\PlatformBrand::name()]))
@section('seo_description', $property->displayDescription())

@push('head')
    @php
        $shareTitle = $property->localized('name');
        $shareDescription = $property->displayDescription();
        $shareImage = $property->images->firstWhere('is_cover', true) ?? $property->images->first();
        $shareImageUrl = $shareImage ? asset($shareImage->file_path) : ($property->cover_image ? asset($property->cover_image) : asset('https://images.unsplash.com/photo-1494526585095-c41746248156?auto=format&fit=crop&w=1200&q=80'));
    @endphp
    <meta name="description" content="{{ $shareDescription }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $shareTitle }}">
    <meta property="og:description" content="{{ $shareDescription }}">
    <meta property="og:image" content="{{ $shareImageUrl }}">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $shareTitle }}">
    <meta name="twitter:description" content="{{ $shareDescription }}">
    <meta name="twitter:image" content="{{ $shareImageUrl }}">
    <script type="application/ld+json">
        {!! json_encode([
            '@@context' => 'https://schema.org',
            '@type' => 'LodgingBusiness',
            'name' => $shareTitle,
            'description' => $shareDescription,
            'url' => url()->current(),
            'image' => [$shareImageUrl],
            'address' => array_filter([
                '@type' => 'PostalAddress',
                'streetAddress' => $property->establishment?->address ?: $property->address,
                'addressLocality' => $property->establishment?->city ?: $property->city,
                'addressCountry' => $property->establishment?->country_code ?: $property->country,
            ]),
            'geo' => $property->establishment?->latitude && $property->establishment?->longitude ? [
                '@type' => 'GeoCoordinates',
                'latitude' => (float) $property->establishment->latitude,
                'longitude' => (float) $property->establishment->longitude,
            ] : null,
            'offers' => [
                '@type' => 'Offer',
                'url' => url()->current(),
                'price' => (float) $property->nightly_rate_xof,
                'priceCurrency' => $property->currency,
                'availability' => 'https://schema.org/InStock',
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
    </script>
@endpush

@section('content')
    @php
        $locationAddress = $property->establishment?->address ?: $property->address;
        $locationCity = $property->establishment?->city ?: $property->city;
        $locationCountryCode = $property->establishment?->country_code ?: $property->country;
        $locationCountry = $locationCountryCode;
        $countryNames = [
            'fr' => ['BJ' => 'Bénin', 'FR' => 'France', 'CI' => 'Côte d’Ivoire', 'SN' => 'Sénégal', 'TG' => 'Togo', 'GH' => 'Ghana', 'NG' => 'Nigeria'],
            'en' => ['BJ' => 'Benin', 'FR' => 'France', 'CI' => 'Ivory Coast', 'SN' => 'Senegal', 'TG' => 'Togo', 'GH' => 'Ghana', 'NG' => 'Nigeria'],
        ];
        if ($locationCountryCode && class_exists(\Locale::class)) {
            $displayCountry = \Locale::getDisplayRegion('und-' . strtoupper($locationCountryCode), app()->getLocale());
            $locationCountry = $displayCountry ?: $locationCountryCode;
        }
        $locationCountry = $countryNames[app()->getLocale()][strtoupper((string) $locationCountryCode)] ?? $locationCountry;
    @endphp
    <section class="property-show-header">
        <div class="container">
            <div class="property-show-topline">
                <a href="{{ $listingUrl ?? route('properties.index') }}" class="inline-link" data-listing-back-link>← {{ __('messages.properties.back_to_list') }}</a>
                @if ($property->establishment)
                    <a class="badge badge-emerald" href="{{ route('establishments.show', $property->establishment) }}">{{ $property->establishment->localized('name') }}</a>
                @endif
            </div>
            <div class="property-title-block">
                <h1>{{ $property->localized('name') }}</h1>
                <p>{{ $property->displaySummary() }}</p>
            </div>
            <div class="mobile-booking-summary">
                <div>
                    <span>{{ __('messages.properties.from') }}</span>
                    <strong><x-display-price :amount="$property->nightly_rate_xof" :property="$property" /> / {{ __('messages.properties.night_short') }}</strong>
                </div>
                <a class="btn btn-primary" href="#booking-panel">{{ __('messages.properties.request_reservation') }}</a>
            </div>
            <x-share-panel :title="$shareTitle" state="[data-share-booking-form]" params="check_in,check_out,adults:guests" />
            <div class="property-show-layout">
                <div class="gallery-panel">
                    @php
                        $images = $property->images;
                        $galleryImages = $images->values()->map(fn ($image, $index) => [
                            'url' => asset($image->file_path),
                            'tag' => $image->room_tag,
                            'alt' => __('messages.seo.property_image_alt', ['name' => $property->localized('name'), 'city' => $property->city, 'number' => $index + 1]),
                        ]);
                        $coverImage = $images->firstWhere('is_cover', true) ?? $images->first();
                        $cover = $coverImage ? asset($coverImage->file_path) : ($property->cover_image ? asset($property->cover_image) : asset('https://images.unsplash.com/photo-1494526585095-c41746248156?auto=format&fit=crop&w=1200&q=80'));
                        $coverIndex = $coverImage ? $images->search(fn ($image) => $image->id === $coverImage->id) : 0;
                    @endphp
                    <div class="gallery-viewer" data-gallery='@json($galleryImages)' data-gallery-start="{{ $coverIndex === false ? 0 : $coverIndex }}">
                        @if ($galleryImages->count() > 1)
                            <button type="button" class="gallery-control gallery-prev" data-gallery-prev aria-label="{{ __('messages.properties.previous_photo') }}">&#8592;</button>
                        @endif
                        <img src="{{ $cover }}" alt="{{ __('messages.seo.property_image_alt', ['name' => $property->localized('name'), 'city' => $property->city, 'number' => 1]) }}" class="main-image" data-gallery-image>
                        @if ($coverImage?->room_tag)
                            <span class="gallery-tag" data-gallery-tag>{{ $coverImage->room_tag }}</span>
                        @endif
                        @if ($galleryImages->count() > 1)
                            <button type="button" class="gallery-control gallery-next" data-gallery-next aria-label="{{ __('messages.properties.next_photo') }}">&#8594;</button>
                        @endif
                        <span class="gallery-counter" data-gallery-counter>1 / {{ max(1, $galleryImages->count()) }}</span>
                    </div>
                    <div class="gallery-grid">
                        @foreach ($images as $image)
                            @php $src = $image->file_path ? asset($image->file_path) : $cover; @endphp
                            <button type="button" class="gallery-thumb" data-gallery-thumb="{{ $loop->index }}" aria-label="{{ __('messages.properties.view_photo', ['number' => $loop->iteration]) }}">
                                <img src="{{ $src }}" alt="{{ __('messages.seo.property_image_alt', ['name' => $property->localized('name'), 'city' => $property->city, 'number' => $loop->iteration]) }}" class="thumb-image">
                            </button>
                        @endforeach
                    </div>
                    @if (!empty($property->video_urls))
                        <div class="property-video-list">
                            <h2>{{ __('messages.properties.videos') }}</h2>
                            @foreach ($property->video_urls as $videoUrl)
                                @php
                                    $youtubeId = null;
                                    if (preg_match('/(?:youtube\.com\/(?:watch\?v=|embed\/)|youtu\.be\/)([\w-]+)/', $videoUrl, $matches)) {
                                        $youtubeId = $matches[1];
                                    }
                                    $vimeoId = preg_match('/vimeo\.com\/(\d+)/', $videoUrl, $matches) ? $matches[1] : null;
                                @endphp
                                <div class="property-video-frame">
                                    @if ($youtubeId)
                                        <button type="button" class="property-video-load" data-video-embed="https://www.youtube.com/embed/{{ $youtubeId }}?autoplay=1&rel=0" data-video-title="{{ __('messages.properties.video_title') }}" style="background-image: url('https://img.youtube.com/vi/{{ $youtubeId }}/hqdefault.jpg');">
                                            <span>{{ __('messages.properties.play_video') }}</span>
                                        </button>
                                    @elseif ($vimeoId)
                                        <button type="button" class="property-video-load" data-video-embed="https://player.vimeo.com/video/{{ $vimeoId }}?autoplay=1" data-video-title="{{ __('messages.properties.video_title') }}">
                                            <span>{{ __('messages.properties.play_video') }}</span>
                                        </button>
                                    @else
                                        <video controls preload="none" playsinline src="{{ $videoUrl }}"></video>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

                <aside class="booking-panel" id="booking-panel">
                    <div class="booking-card">
                        <div class="price-summary">
                            <div class="price-row nightly-rate-row">
                                <span class="price-label">{{ __('messages.properties.from') }}</span>
                                <strong><x-display-price :amount="$property->nightly_rate_xof" :property="$property" /> / {{ __('messages.properties.night_short') }}</strong>
                            </div>
                            <div class="price-row validated-stay-total" data-validated-stay-total @if (!$bookingPricing) hidden @endif>
                                <span>{{ __('messages.properties.validated_stay_total') }}</span>
                                <strong data-validated-stay-total-value>@if ($bookingPricing){{ number_format($bookingPricing['total_amount'], 0, ',', ' ') }} {{ $bookingPricing['currency'] }}@endif</strong>
                            </div>
                            @if ($property->establishment?->secondary_currency && $property->establishment->secondary_currency !== $property->currency && $property->establishment?->secondaryDisplayAmount((float) $property->nightly_rate_xof) !== null)
                                <div class="price-row muted-row">
                                    <span>≈</span>
                                    <strong>{{ number_format($property->establishment->secondaryDisplayAmount((float) $property->nightly_rate_xof), 2, ',', ' ') }} {{ $property->establishment->secondary_currency }}</strong>
                                </div>
                            @endif
                        </div>
                        <section class="stay-pricing-breakdown" data-pricing-breakdown @if (!$bookingPricing) hidden @endif aria-label="{{ __('messages.properties.pricing_breakdown') }}">
                            <h3>{{ __('messages.properties.pricing_breakdown') }}</h3>
                            <p class="stay-pricing-currency">{{ __('messages.properties.currency_used') }} <span data-pricing-currency>{{ $bookingPricing['currency'] ?? $property->currency }}</span></p>
                            <dl class="stay-pricing-lines" data-pricing-breakdown-content>
                                <div><dt>{{ __('messages.properties.night_count') }}</dt><dd data-pricing-nights>{{ $bookingPricing['nights'] ?? '' }}</dd></div>
                                <div><dt>{{ __('messages.properties.nightly_rate') }}</dt><dd data-pricing-nightly-rate>@if ($bookingPricing){{ number_format($bookingPricing['nightly_rate'], 0, ',', ' ') }} {{ $bookingPricing['currency'] }}@endif</dd></div>
                                <div><dt>{{ __('messages.properties.accommodation_subtotal') }}</dt><dd data-pricing-room-subtotal>@if ($bookingPricing){{ number_format($bookingPricing['room_subtotal'], 0, ',', ' ') }} {{ $bookingPricing['currency'] }}@endif</dd></div>
                                <div data-pricing-extras @if (empty($bookingPricing['extra_lines'] ?? [])) hidden @endif>
                                    @foreach ($bookingPricing['extra_lines'] ?? [] as $line)
                                        <div><dt>{{ $line['label'] }}</dt><dd>{{ number_format($line['amount'], 0, ',', ' ') }} {{ $line['currency'] }}</dd></div>
                                    @endforeach
                                </div>
                                <div data-pricing-fees @if (!$bookingPricing || (float) $bookingPricing['fees'] <= 0) hidden @endif><dt>{{ __('messages.properties.fees') }}</dt><dd data-pricing-fees-value>@if ($bookingPricing && (float) $bookingPricing['fees'] > 0){{ number_format($bookingPricing['fees'], 0, ',', ' ') }} {{ $bookingPricing['currency'] }}@endif</dd></div>
                                <div data-pricing-taxes @if (empty($bookingPricing['tax_lines'] ?? [])) hidden @endif>
                                    @foreach ($bookingPricing['tax_lines'] ?? [] as $line)
                                        <div><dt>{{ $line['label'] }}</dt><dd>{{ number_format($line['amount'], 0, ',', ' ') }} {{ $line['currency'] }}</dd></div>
                                    @endforeach
                                </div>
                                <div data-pricing-discounts @if (empty($bookingPricing['discount_lines'] ?? [])) hidden @endif>
                                    @foreach ($bookingPricing['discount_lines'] ?? [] as $line)
                                        <div><dt>{{ $line['label'] }}</dt><dd>−{{ number_format($line['amount'], 0, ',', ' ') }} {{ $line['currency'] }}</dd></div>
                                    @endforeach
                                </div>
                                <div class="stay-pricing-final-total"><dt>{{ __('messages.properties.final_total') }}</dt><dd data-pricing-final-total>@if ($bookingPricing){{ number_format($bookingPricing['total_amount'], 0, ',', ' ') }} {{ $bookingPricing['currency'] }}@endif</dd></div>
                            </dl>
                        </section>

                        @if (auth()->user()?->role === 'customer' && $property->establishment)
                            <div class="message-new-panel">
                                <h2>{{ __('messages.messages.contact_concierge') }}</h2>
                                <form method="POST" action="{{ route('messages.store') }}" class="message-form">
                                    @csrf
                                    <input type="hidden" name="establishment_id" value="{{ $property->establishment->id }}">
                                    <label for="property-message-body">{{ __('messages.messages.message') }}</label>
                                    <textarea id="property-message-body" name="body" rows="4" maxlength="5000" required></textarea>
                                    <button type="submit" class="btn btn-primary btn-full">{{ __('messages.messages.send') }}</button>
                                </form>
                            </div>
                        @endif

                        @if (session('status'))
                            <div class="reservation-success">
                                {{ session('status') }}
                            </div>
                        @endif

                        <form method="POST" action="{{ route('properties.reserve', $property) }}" class="booking-form" data-share-booking-form data-availability-url="{{ route('properties.availability', $property) }}" data-availability-available="{{ __('messages.properties.availability_available') }}" data-availability-unavailable="{{ __('messages.properties.availability_unavailable_reselect') }}" data-availability-minimum-stay="{{ __('messages.properties.minimum_stay_error', ['nights' => $property->minimum_stay]) }}" data-availability-checking="{{ __('messages.properties.availability_checking') }}" data-availability-failed="{{ __('messages.properties.availability_failed') }}" data-pricing-nights-label="{{ __('messages.properties.night_count') }}" data-pricing-nightly-rate-label="{{ __('messages.properties.nightly_rate') }}" data-pricing-room-subtotal-label="{{ __('messages.properties.accommodation_subtotal') }}" data-pricing-fees-label="{{ __('messages.properties.fees') }}" data-pricing-discount-label="{{ __('messages.properties.discount') }}" data-pricing-final-total-label="{{ __('messages.properties.final_total') }}">
                            @csrf
                            @if (! auth()->check() || auth()->user()->role !== 'customer')
                                <div class="input-group">
                                    <label for="full_name">{{ __('messages.properties.full_name') }}</label>
                                    <input id="full_name" name="full_name" type="text" value="{{ old('full_name') }}" required>
                                </div>
                                <div class="input-group">
                                    <label for="email">{{ __('messages.common.email') }}</label>
                                    <input id="email" name="email" type="email" value="{{ old('email') }}" required>
                                </div>
                            @endif
                            <div class="date-range-picker" data-date-range-picker data-incomplete-message="{{ __('messages.home.select_both_dates') }}" data-past-message="{{ __('messages.home.past_dates') }}" data-start-label="{{ __('messages.home.arrival') }}" data-end-label="{{ __('messages.home.departure') }}" data-placeholder="{{ __('messages.home.select_dates') }}">
                                <span>{{ __('messages.properties.check_in') }} / {{ __('messages.properties.check_out') }}</span>
                                <button type="button" class="date-range-trigger" data-date-range-trigger aria-expanded="false">
                                    <span data-date-range-label>{{ old('check_in', $bookingCheckIn) && old('check_out', $bookingCheckOut) ? old('check_in', $bookingCheckIn) . ' → ' . old('check_out', $bookingCheckOut) : __('messages.home.select_dates') }}</span>
                                </button>
                                <input type="hidden" name="check_in" value="{{ old('check_in', $bookingCheckIn) }}" data-date-range-start required>
                                <input type="hidden" name="check_out" value="{{ old('check_out', $bookingCheckOut) }}" data-date-range-end required>
                                <div class="date-range-popover" data-date-range-popover hidden></div>
                            </div>
                            <div class="grid-two compact-grid">
                                <div class="input-group">
                                    <label for="adults">{{ __('messages.properties.adults') }}</label>
                                    <input id="adults" name="adults" type="number" min="1" max="{{ $property->max_guests }}" step="1" inputmode="numeric" value="{{ old('adults', $bookingGuests ?: 1) }}">
                                </div>
                                <div class="input-group">
                                    <label for="country">{{ __('messages.properties.country') }}</label>
                                    <input id="country" name="country" type="text" value="{{ old('country', 'Bénin') }}">
                                </div>
                            </div>
                            <div class="grid-two compact-grid">
                                <div class="input-group">
                                    <label for="children">{{ __('messages.properties.children') }}</label>
                                    <input id="children" name="children" type="number" min="0" max="4" value="{{ old('children', 0) }}">
                                </div>
                                <div class="input-group">
                                    <label for="infants">{{ __('messages.properties.infants') }}</label>
                                    <input id="infants" name="infants" type="number" min="0" max="2" value="{{ old('infants', 0) }}">
                                </div>
                            </div>
                            <div class="input-group">
                                <label for="phone">{{ __('messages.properties.phone_optional') }}</label>
                                <input id="phone" name="phone" type="tel" value="{{ old('phone') }}">
                            </div>

                            <div class="input-group">
                                <label for="customer_note">{{ __('messages.properties.customer_note') }}</label>
                                <textarea id="customer_note" name="customer_note" rows="3" maxlength="2000" placeholder="{{ __('messages.properties.customer_note_help') }}">{{ old('customer_note') }}</textarea>
                            </div>

                            @if ($property->features->isNotEmpty())
                                <div class="feature-choice-box">
                                    <h3>{{ __('messages.properties.extra_options') }}</h3>
                                    @foreach ($property->features as $feature)
                                        <label class="feature-choice-item">
                                            <input type="checkbox" name="selected_features[]" value="{{ $feature->id }}" {{ in_array((string) $feature->id, (array) old('selected_features', []), true) ? 'checked' : '' }}>
                                            <div class="feature-choice-copy">
                                                <strong>{{ $feature->name }}</strong>
                                                @if ($feature->description)
                                                    <span>{{ $feature->description }}</span>
                                                @endif
                                            </div>
                                            <em>{{ number_format((float) $feature->cost_xof, 0, ',', ' ') }} {{ $property->currency }}</em>
                                        </label>
                                    @endforeach
                                </div>
                            @endif

                            @if($errors->any())
                                <div class="form-error-box">
                                    <ul>
                                        @foreach ($errors->all() as $error)
                                            <li>{{ $error }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif

                            @php $cancellationPolicy = $property->establishment; @endphp
                            @if ((float) ($cancellationPolicy?->cancellation_fee_percent ?? 0) > 0)
                                <p class="cancellation-policy-note">
                                    {{ __('messages.properties.cancellation_fee_note', [
                                        'percent' => rtrim(rtrim(number_format((float) $cancellationPolicy->cancellation_fee_percent, 2, ',', ' '), '0'), ','),
                                        'days' => (int) $cancellationPolicy->cancellation_fee_days,
                                    ]) }}
                                </p>
                            @endif

                            @if ($property->establishment?->electricity_billed_separately)
                                <p class="cancellation-policy-note electricity-policy-note">
                                    ⚡ {{ $property->establishment->electricity_policy_note ?: __('messages.properties.electricity_note') }}
                                </p>
                            @endif

                            <div class="form-actions">
                                @include('partials.recaptcha')
                                <button type="button" class="btn btn-ghost btn-full" data-check-availability>{{ __('messages.properties.check_availability') }}</button>
                                <p class="form-help availability-result" data-availability-result @if ($bookingAvailability) data-availability-state="{{ $bookingAvailability['state'] }}" @endif role="status" aria-live="polite">{{ $bookingAvailability['message'] ?? '' }}</p>
                                <button type="submit" class="btn btn-primary btn-full">{{ __('messages.properties.request_reservation') }}</button>
                                @guest
                                    <label class="account-choice">
                                        <input type="checkbox" name="create_account" value="1" @checked(old('create_account', true))>
                                        <span>{{ __('messages.properties.create_account_during_reservation') }}</span>
                                    </label>
                                @endguest
                            </div>
                        </form>
                    </div>
                </aside>
            </div>
        </div>
    </section>

    <section class="section detail-section">
        <div class="container property-details-grid">
            <div class="content-column">
                <div class="detail-card">
                                <h2>{{ __('messages.properties.about') }}</h2>
                            <p>{{ $property->displayDescription() }}</p>
                </div>

                <div class="detail-card">
                    <h2>{{ __('messages.properties.characteristics') }}</h2>
                    <div class="stat-list">
                        <div class="stat-item stat-item-text"><span>{{ __('messages.admin.establishment') }}</span><strong>{{ $property->establishment?->localized('name') ?? '—' }}</strong></div>
                        <div class="stat-item stat-item-text"><span>{{ __('messages.admin.property_type') }}</span><strong>{{ __('messages.admin.type_' . ($property->property_type ?: 'apartment')) }}</strong></div>
                        <div class="stat-item"><span>{{ __('messages.home.travelers') }}</span><strong>{{ $property->max_guests }}</strong></div>
                        <div class="stat-item"><span>{{ __('messages.properties.bedrooms_count') }}</span><strong>{{ $property->bedrooms }}</strong></div>
                        <div class="stat-item"><span>{{ __('messages.properties.bathrooms') }}</span><strong>{{ $property->bathrooms }}</strong></div>
                        <div class="stat-item"><span>{{ __('messages.properties.beds') }}</span><strong>{{ $property->beds }}</strong></div>
                        @if ($property->area !== null)
                            <div class="stat-item"><span>{{ __('messages.properties.area') }}</span><strong>{{ number_format((float) $property->area, 2, ',', ' ') }} {{ $property->area_unit === 'ft2' ? 'ft²' : 'm²' }}</strong></div>
                        @endif
                        @if ($property->property_type === 'apartment' && $property->floor !== null)
                            <div class="stat-item"><span>{{ __('messages.properties.floor') }}</span><strong>{{ $property->floor }}</strong></div>
                        @endif
                    </div>

                    @if ($property->amenities->isNotEmpty())
                        <details class="included-services-details">
                            <summary>{{ __('messages.properties.included_services') }}</summary>
                            <ul class="amenity-list">
                                @foreach ($property->amenities->groupBy(fn ($amenity) => $amenity->category?->id) as $groupedAmenities)
                                    @php $category = $groupedAmenities->first()->category; @endphp
                                    <li>
                                        @if ($category)
                                            <strong>{{ app()->getLocale() === 'fr' ? $category->name_fr : $category->name_en }}</strong>
                                        @endif
                                        <ul>
                                            @foreach ($groupedAmenities as $amenity)
                                                <li>{{ $amenity->name }}</li>
                                            @endforeach
                                        </ul>
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif

                    @php $visibleFeatures = $property->features->where('is_active', true); @endphp
                    @if ($visibleFeatures->isNotEmpty())
                        <h3 class="characteristics-subtitle">{{ __('messages.properties.extra_options') }}</h3>
                        <ul class="feature-list">
                            @foreach ($visibleFeatures as $feature)
                                <li>
                                    <div>
                                        <strong>{{ $feature->name }}</strong>
                                        @if ($feature->description)
                                            <span>{{ $feature->description }}</span>
                                        @endif
                                    </div>
                                    <em>{{ number_format((float) $feature->cost_xof, 0, ',', ' ') }} {{ $property->currency }}</em>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>

                @php
                    $availabilityBlockedRanges = $property->availabilityBlocks->map(fn ($block) => [$block->start_date->toDateString(), $block->end_date->toDateString()])->values();
                    $availabilityReservedRanges = collect($property->reservations->whereNotIn('status', ['cancelled', 'no_show'])->map(fn ($reservation) => [$reservation->check_in->toDateString(), $reservation->check_out->toDateString()])->all());
                    $availabilityReservedRanges = $availabilityReservedRanges->merge($property->calendarFeeds->where('is_enabled', true)->flatMap(fn ($feed) => $feed->events->map(fn ($event) => [$event->start_date->toDateString(), $event->end_date->toDateString()])))->values();
                @endphp
                <div class="detail-card property-availability-card">
                    <div class="detail-card-heading">
                        <h2>{{ __('messages.properties.availability') }}</h2>
                        <button type="button" class="btn btn-ghost btn-small" data-toggle-availability data-show-label="{{ __('messages.properties.show_availability') }}" data-hide-label="{{ __('messages.properties.hide_availability') }}" aria-expanded="false" aria-controls="property-availability-calendar">{{ __('messages.properties.show_availability') }}</button>
                    </div>
                    <div id="property-availability-calendar" class="property-availability-content" data-availability-content hidden>
                        <div class="availability-legend"><span class="availability-key availability-available">{{ __('messages.admin.available') }}</span><span class="availability-key availability-blocked">{{ __('messages.admin.blocked_reserved') }}</span><span class="availability-key availability-past">{{ __('messages.admin.past') }}</span></div>
                        <div class="availability-calendar" data-availability-calendar data-blocked="{{ $availabilityBlockedRanges->toJson() }}" data-reserved="{{ $availabilityReservedRanges->toJson() }}" data-external="[]"></div>
                    </div>
                </div>

                <div class="detail-card property-reviews-card">
                    <div class="detail-card-heading">
                        <h2>{{ __('messages.properties.reviews') }}</h2>
                        @if ($reviewStats['count'] > 0)
                            <div class="property-review-heading-actions">
                                <a class="inline-link" href="{{ route('reviews', ['property' => $property->slug]) }}">{{ __('messages.reviews.view_all') }}</a>
                                <button type="button" class="btn btn-ghost btn-small" data-toggle-content data-show-label="{{ __('messages.reviews.show', ['count' => $reviewStats['count']]) }}" data-hide-label="{{ __('messages.reviews.hide') }}" aria-expanded="false" aria-controls="property-reviews-content">{{ __('messages.reviews.show', ['count' => $reviewStats['count']]) }}</button>
                            </div>
                        @endif
                    </div>
                    @if ($reviews->isNotEmpty())
                        <div id="property-reviews-content" class="property-reviews-content" hidden>
                            <div class="review-summary property-review-summary">
                                <div class="review-summary-score">
                                    <strong>{{ $reviewStats['average'] }}</strong>
                                    <span>/ 5</span>
                                    <div class="review-summary-stars">★★★★★</div>
                                </div>
                                <div class="review-summary-copy">
                                    <h3>{{ __('messages.home.verified_reviews') }}</h3>
                                    <p>{{ __('messages.home.review_count', ['count' => $reviewStats['count']]) }}</p>
                                </div>
                            </div>
                            <div class="review-grid property-review-grid">
                                @foreach ($reviews as $review)
                                    <article class="review-card property-review-bubble">
                                        <div class="property-review-meta">
                                            <strong>{{ $review->reviewer_name }}</strong>
                                            <span class="review-source">{{ $review->source_label }}</span>
                                        </div>
                                        <x-review-property :review="$review" />
                                        @if ($review->review_text)
                                            <x-review-text :text="$review->review_text" />
                                        @else
                                            <p class="review-quote review-no-comment">{{ __('messages.reviews.no_comment') }}</p>
                                        @endif
                                        <div class="property-review-footer">
                                            <span class="review-stars">{{ str_repeat('★', $review->rating) }}{{ str_repeat('☆', 5 - $review->rating) }}</span>
                                            @if ($review->reviewed_at)<time class="review-date" datetime="{{ $review->reviewed_at->toDateString() }}">{{ $review->reviewed_at->format('d/m/Y') }}</time>@endif
                                        </div>
                                    </article>
                                @endforeach
                            </div>
                        </div>
                    @else
                        <p>{{ __('messages.properties.no_reviews') }}</p>
                    @endif
                </div>
            </div>

            <div class="content-column">
                <div class="detail-card sticky-card">
                    <h2>{{ __('messages.properties.stay_sheet') }}</h2>
                    <div class="info-row"><span>{{ __('messages.properties.address') }}</span><strong>{{ $locationAddress }}</strong></div>
                    <div class="info-row"><span>{{ __('messages.properties.city') }}</span><strong>{{ $locationCity }}</strong></div>
                    <div class="info-row"><span>{{ __('messages.properties.country') }}</span><strong>{{ $locationCountry }}</strong></div>
                    <div class="info-row"><span>{{ __('messages.properties.minimum_stay') }}</span><strong>{{ __('messages.properties.nights', ['count' => $property->minimum_stay]) }}</strong></div>
                    <div class="info-row"><span>{{ __('messages.properties.currency') }}</span><strong>{{ $property->currency }}</strong></div>

                    @if ($property->establishment && ($property->establishment->latitude || $property->establishment->longitude || $property->establishment->google_maps_url))
                        <div class="property-location-section">
                            <h3>{{ __('messages.properties.location') }}</h3>
                            @if ($property->establishment->address || $property->establishment->city)
                                <p>{{ $property->establishment->address ?: $property->establishment->city }}</p>
                            @endif
                            @if ($property->establishment->latitude && $property->establishment->longitude)
                                <iframe class="location-map" title="{{ __('messages.properties.location') }}" src="https://www.google.com/maps?q={{ $property->establishment->latitude }},{{ $property->establishment->longitude }}&output=embed" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
                            @endif
                            @if ($property->establishment->google_maps_url)
                                <a class="inline-link" href="{{ $property->establishment->google_maps_url }}" target="_blank" rel="noopener noreferrer">{{ __('messages.properties.view_map') }} →</a>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </section>
@endsection
