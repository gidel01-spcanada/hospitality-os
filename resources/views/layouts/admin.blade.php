{{-- resources/views/layouts/admin.blade.php --}}
@php
    $brand = \App\Support\BrandSettings::all();
    $brand['site_name'] = \App\Support\PlatformBrand::name();
    $siteIconOnly = filter_var($brand['site_icon_only'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $siteLogoImage = $siteIconOnly && filled($brand['site_favicon_url'] ?? null) ? $brand['site_favicon_url'] : null;
    $siteIcon = $brand['site_icon'] ?? 'A';
@endphp
@if (auth()->user()?->isAdmin())
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" @if(auth()->user()?->theme) data-theme="{{ auth()->user()->theme }}" @endif>
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="description" content="@yield('description', 'Afrik Appart Admin Dashboard')" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <meta name="staff-operations-feed-url" content="{{ route('admin.operations-feed') }}" />
    <meta name="staff-operations-feed-cursor" content="{{ now()->subSeconds(2)->toIso8601String() }}" />
    <link rel="icon" href="{{ $brand['site_favicon_url'] ?: asset('favicon.ico') }}">
    
    <title>@yield('title', 'Admin Dashboard') - Afrik Appart</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('styles')
</head>
<body class="admin-layout">
    <!-- Admin Shell -->
    <div class="admin-shell">
        <!-- Topbar -->
        <div class="admin-topbar">
            <div class="admin-topbar-left">
                <button class="admin-sidebar-toggle" id="sidebarToggle" aria-label="{{ __('messages.admin.toggle_navigation') }}">
                    <x-admin-icon name="menu" class="icon icon-md" />
                </button>
                
                <a href="{{ route('admin.dashboard') }}" class="admin-topbar-brand" aria-label="{{ $brand['site_name'] }} — {{ __('messages.admin.dashboard') }}">
                    @if ($siteLogoImage)
                        <img src="{{ $siteLogoImage }}" alt="" width="44" height="44">
                    @else
                        <span class="admin-topbar-brand-mark" aria-hidden="true">{{ $siteIcon }}</span>
                    @endif
                    <span>{{ $brand['site_name'] }}</span>
                </a>
            </div>

            <div class="admin-topbar-right">
                @include('partials.global-reservation-search', ['searchId' => 'admin'])
                <!-- Public site -->
                <a class="btn btn-ghost" href="{{ route('home') }}" target="_blank" rel="noopener" aria-label="{{ __('messages.admin.view_site') }}" title="{{ __('messages.admin.view_site') }}">
                    <x-admin-icon name="globe" class="icon icon-md" />
                </a>

                <!-- Booking queue -->
                <a class="btn btn-ghost" href="{{ route('admin.bookings.index') }}" aria-label="{{ __('messages.admin.open_reservations') }}" title="{{ __('messages.admin.open_reservations') }}">
                    <x-admin-icon name="calendar" class="icon icon-md" />
                </a>

                <a class="btn btn-ghost" href="{{ route('account.profile') }}" aria-label="{{ __('messages.profile.tabs.profile') }}" title="{{ __('messages.profile.tabs.profile') }}">
                    <x-admin-icon name="user" class="icon icon-md" />
                </a>

                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="btn btn-ghost" aria-label="{{ __('messages.nav.logout') }}" title="{{ __('messages.nav.logout') }}">
                        <x-admin-icon name="logout" class="icon icon-md" />
                    </button>
                </form>
            </div>
        </div>

        <!-- Sidebar Navigation -->
        <nav class="admin-sidebar" id="adminSidebar">
            <ul class="admin-nav">
                <!-- Dashboard -->
                <li class="admin-nav-section">
                    <div class="admin-nav-item">
                        <a href="/admin" class="admin-nav-link {{ request()->is('admin') ? 'is-active' : '' }}">
                            <x-admin-icon name="dashboard" />
                            <span>{{ __('messages.admin.dashboard') }}</span>
                        </a>
                    </div>
                </li>

                <li class="admin-nav-section">
                    <div class="admin-nav-item">
                        <a href="{{ route('admin.messages.index') }}" class="admin-nav-link {{ request()->routeIs('admin.messages.*') ? 'is-active' : '' }}">
                            <x-admin-icon name="messages" />
                            <span>{{ __('messages.messages.title') }}</span>
                        </a>
                    </div>
                </li>

                <!-- Operations -->
                <li class="admin-nav-section">
                    <div class="admin-nav-section-title">{{ __('messages.admin.operations') }}</div>

                    @if (auth()->user()->isAdmin())
                    <div class="admin-nav-item">
                        <a href="{{ route('admin.users.index') }}" class="admin-nav-link {{ request()->is('admin/users*') ? 'is-active' : '' }}">
                            <x-admin-icon name="users" />
                            <span>{{ __('messages.admin.users_title') }}</span>
                        </a>
                    </div>
                    @endif

                    <div class="admin-nav-item">
                        <a href="/admin/bookings" class="admin-nav-link {{ request()->is('admin/bookings*') ? 'is-active' : '' }}">
                            <x-admin-icon name="reservations" />
                            <span>{{ __('messages.admin.reservations') }}</span>
                        </a>
                    </div>

                    <div class="admin-nav-item">
                        <a href="{{ route('admin.arrivals.index') }}" class="admin-nav-link {{ request()->routeIs('admin.arrivals.*') ? 'is-active' : '' }}">
                            <x-admin-icon name="reservations" />
                            <span>{{ __('messages.imports.arrivals_title') }}</span>
                        </a>
                    </div>

                    @if (auth()->user()->isEstablishmentManager())
                        <div class="admin-nav-item">
                            <a href="{{ route('admin.imports.index') }}" class="admin-nav-link {{ request()->routeIs('admin.imports.*') ? 'is-active' : '' }}">
                                <x-admin-icon name="reservations" />
                                <span>{{ __('messages.imports.title') }}</span>
                            </a>
                        </div>
                    @endif

                    <div class="admin-nav-item">
                        <a href="{{ route('admin.cleaning.index') }}" class="admin-nav-link {{ request()->routeIs('admin.cleaning.*') ? 'is-active' : '' }}">
                            <x-admin-icon name="cleaning" />
                            <span>{{ __('messages.cleaning.title') }}</span>
                        </a>
                    </div>

                    @if (auth()->user()->isEstablishmentManager())
                    <div class="admin-nav-item">
                        <a href="{{ route('admin.reports.index') }}" class="admin-nav-link {{ request()->routeIs('admin.reports.*') ? 'is-active' : '' }}">
                            <x-admin-icon name="reports" />
                            <span>{{ __('messages.reports.title') }}</span>
                        </a>
                    </div>
                    @endif

                    @if (auth()->user()->isEstablishmentManager())
                    <div class="admin-nav-item">
                        <a href="{{ route('admin.properties.index') }}" class="admin-nav-link {{ request()->is('admin/properties*') ? 'is-active' : '' }}">
                            <x-admin-icon name="properties" />
                            <span>{{ __('messages.admin.properties') }}</span>
                        </a>
                    </div>
                    @endif

                    @if (auth()->user()->isEstablishmentManager())
                        <div class="admin-nav-item">
                            <a href="{{ route('admin.establishments.index') }}" class="admin-nav-link {{ request()->is('admin/establishments*') ? 'is-active' : '' }}">
                                <x-admin-icon name="establishments" />
                                <span>{{ __('messages.admin.establishments') }}</span>
                            </a>
                        </div>
                    @endif
                </li>

                @if (auth()->user()->isAdmin())
                <!-- Platform administration -->
                <li class="admin-nav-section">
                    <div class="admin-nav-section-title">{{ __('messages.admin.administration') }}</div>

                    <div class="admin-nav-item">
                        <a href="{{ route('admin.amenities.index') }}" class="admin-nav-link {{ request()->is('admin/amenities*') ? 'is-active' : '' }}">
                            <x-admin-icon name="amenities" />
                            <span>{{ __('messages.admin.amenities_menu') }}</span>
                        </a>
                    </div>
                    <div class="admin-nav-item">
                        <a href="{{ route('admin.settings') }}" class="admin-nav-link {{ request()->is('admin/settings*') ? 'is-active' : '' }}">
                            <x-admin-icon name="settings" />
                            <span>{{ __('messages.admin.settings') }}</span>
                        </a>
                    </div>
                    <div class="admin-nav-item">
                        <a href="{{ route('admin.logs') }}" class="admin-nav-link {{ request()->routeIs('admin.logs') ? 'is-active' : '' }}">
                            <x-admin-icon name="reports" />
                            <span>Journaux</span>
                        </a>
                    </div>
                    @if (auth()->user()->isPlatformAdmin())
                    <div class="admin-nav-item">
                        <a href="{{ route('platform.tenants.index') }}" class="admin-nav-link {{ request()->is('platform/*') ? 'is-active' : '' }}">
                            <x-admin-icon name="tenants" />
                            <span>{{ __('messages.platform.tenants_title') }}</span>
                        </a>
                    </div>
                    @endif
                </li>
                @endif
            </ul>
        </nav>

        <!-- Main Content -->
        <main class="admin-main">
            <div class="admin-content">
                <!-- Breadcrumbs -->
                @if ($breadcrumbs ?? null)
                    <nav class="breadcrumbs" aria-label="Breadcrumb">
                        <span class="breadcrumb-item">
                            <a href="/admin">{{ __('messages.nav.home') }}</a>
                        </span>
                        @foreach ($breadcrumbs as $crumb)
                            <span class="breadcrumb-separator">›</span>
                            @if ($loop->last)
                                <span class="breadcrumb-item is-current">{{ $crumb['title'] }}</span>
                            @else
                                <span class="breadcrumb-item">
                                    <a href="{{ $crumb['url'] }}">{{ $crumb['title'] }}</a>
                                </span>
                            @endif
                        @endforeach
                    </nav>
                @endif

                <!-- Flash Messages -->
                @if ($errors->any())
                    <div class="alert alert-error admin-flash" id="validation-errors" role="alert" aria-live="assertive">
                        <ul>
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                @if ($message = session('success') ?? session('status'))
                    <div class="alert alert-success admin-flash" role="status" aria-live="polite">
                        <strong>{{ __('messages.common.success') }}</strong> {{ $message }}
                    </div>
                @endif

                @if ($message = session('error'))
                    <div class="alert alert-error admin-flash" role="alert" aria-live="assertive">
                        <strong>{{ __('messages.common.error') }}</strong> {{ $message }}
                    </div>
                @endif

                <!-- Page Content -->
                @yield('content')
            </div>
        </main>
    </div>

    <!-- Sidebar Toggle Script -->
    <script>
        document.getElementById('sidebarToggle').addEventListener('click', function() {
            const sidebar = document.getElementById('adminSidebar');
            if (window.matchMedia('(max-width: 767px)').matches) {
                sidebar.classList.toggle('is-open');
            } else {
                sidebar.classList.toggle('collapsed');
            }
        });

    </script>

    @stack('scripts')
    @if (filled(config('services.help_chat.api_key')))
        @include('partials.help-chat')
    @endif
    @include('partials.confirm-dialog')
</body>
</html>
@else
    @include('layouts.app')
@endif
