<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#202820">
    <title>@yield('title', $shop->name) &middot; {{ $shop->name }}</title>

    @php $shopCss = public_path('assets/css/shop.css'); @endphp
    <link rel="stylesheet" href="{{ asset('assets/css/app.css') }}?v={{ filemtime(public_path('assets/css/app.css')) }}">
    <link rel="stylesheet" href="{{ asset('assets/css/ui.css') }}?v={{ filemtime(public_path('assets/css/ui.css')) }}">
    <link rel="stylesheet" href="{{ asset('assets/css/shop.css') }}?v={{ file_exists($shopCss) ? filemtime($shopCss) : 1 }}">
    @php $shopPremiumCss = public_path('assets/css/shop-premium.css'); @endphp
    <link rel="stylesheet" href="{{ asset('assets/css/shop-premium.css') }}?v={{ file_exists($shopPremiumCss) ? filemtime($shopPremiumCss) : 1 }}">
    @stack('styles')
</head>
<body class="shop-body">
<a href="#shop-main" class="shop-skip">Skip to content</a>

@php
    $bookingOpen = \App\Support\OnlineBooking::isOpen($shop);
    $cartCount = (int) app(\App\Services\CartService::class)->count($shop, auth('customer')->user(), request());
    $customer = auth('customer')->user();
    $route = request()->route()?->getName() ?? '';
    $logo = $shop->storefrontLogoUrl();
    $telHref = filled($shop->phone) ? 'tel:'.preg_replace('/[^0-9+]/', '', $shop->phone) : null;
@endphp

<header class="shop-header" data-shop-header>
    @if ($telHref || filled($shop->addressLine()))
        {{-- The shop's own details, only the ones it has filled in. --}}
        <div class="shop-topbar">
            <div class="shop-container shop-topbar-inner">
                @if (filled($shop->addressLine()))
                    <span class="shop-topbar-item"><x-shop-icon name="pin" :size="14" /> {{ $shop->addressLine() }}</span>
                @endif
                <span class="shop-topbar-spacer"></span>
                @if ($telHref)
                    <a href="{{ $telHref }}" class="shop-topbar-item"><x-shop-icon name="phone" :size="14" /> {{ $shop->phone }}</a>
                @endif
                @if (filled($shop->email))
                    <a href="mailto:{{ $shop->email }}" class="shop-topbar-item shop-topbar-mail"><x-shop-icon name="mail" :size="14" /> {{ $shop->email }}</a>
                @endif
            </div>
        </div>
    @endif

    <div class="shop-container shop-header-inner">
        <div class="shop-header-main">
            <button type="button" class="shop-menu-toggle" data-shop-menu-toggle
                    aria-controls="shop-menu" aria-expanded="false" aria-label="Open menu">
                <span class="shop-menu-bars" aria-hidden="true"></span>
            </button>

            <a href="{{ route('shop.home', $shop) }}" class="shop-logo" aria-label="{{ $shop->name }} home">
                @if ($logo)
                    <img src="{{ $logo }}" alt="{{ $shop->name }}" class="shop-header-logo">
                @else
                    {{ $shop->name }}
                @endif
            </a>

            <nav class="shop-primary" aria-label="Main">
                <a href="{{ route('shop.home', $shop) }}" class="{{ $route === 'shop.home' ? 'is-active' : '' }}">Home</a>
                <a href="{{ route('shop.catalog', $shop) }}" class="{{ in_array($route, ['shop.catalog', 'shop.category', 'shop.product'], true) ? 'is-active' : '' }}">Menu</a>
                @if ($bookingOpen)
                    <a href="{{ route('shop.book', $shop) }}" class="{{ str_starts_with($route, 'shop.book') ? 'is-active' : '' }}">Book a table</a>
                @endif
            </nav>

            <form class="shop-search" action="{{ route('shop.catalog', $shop) }}" method="GET" role="search">
                <x-shop-icon name="search" :size="18" />
                <label for="shop-q" class="sr-only">Search the menu</label>
                <input id="shop-q" type="search" name="q" value="{{ request('q') }}" placeholder="Search dishes" autocomplete="off">
            </form>

            <div class="shop-header-actions">
                <a href="{{ route('shop.catalog', $shop) }}#shop-search" class="shop-icon-btn shop-search-toggle" aria-label="Search the menu" data-shop-search-toggle>
                    <x-shop-icon name="search" />
                </a>

                @if ($customer)
                    <details class="shop-account" data-shop-account>
                        <summary class="shop-account-btn" aria-label="Your account">
                            <x-shop-icon name="user" :size="18" />
                            <span>{{ \Illuminate\Support\Str::before($customer->name, ' ') }}</span>
                            <x-shop-icon name="chevron-down" :size="14" />
                        </summary>
                        <div class="shop-account-panel">
                            <a href="{{ route('shop.orders.index', $shop) }}"><x-shop-icon name="receipt" :size="17" /> Orders</a>
                            <a href="{{ route('shop.wishlist.index', $shop) }}"><x-shop-icon name="heart" :size="17" /> Wishlist</a>
                            @if ($bookingOpen)
                                <a href="{{ route('shop.bookings.index', $shop) }}"><x-shop-icon name="calendar" :size="17" /> Bookings</a>
                            @endif
                            <a href="{{ route('shop.account.edit', $shop) }}"><x-shop-icon name="user" :size="17" /> Account</a>
                            <form method="POST" action="{{ route('shop.logout', $shop) }}">
                                @csrf
                                <button type="submit"><x-shop-icon name="logout" :size="17" /> Sign out</button>
                            </form>
                        </div>
                    </details>
                @else
                    <a href="{{ route('shop.login', $shop) }}" class="shop-signin"><x-shop-icon name="user" :size="18" /> <span>Sign in</span></a>
                @endif

                <a href="{{ route('shop.cart', $shop) }}" class="shop-cart-badge" aria-label="Cart, {{ $cartCount }} item(s)" data-shop-cart>
                    <x-shop-icon name="cart" :size="20" />
                    <span class="shop-cart-label">Cart</span>
                    <span class="shop-cart-count" data-shop-cart-count @if ($cartCount < 1) hidden @endif>{{ $cartCount }}</span>
                </a>
            </div>
        </div>

        <nav class="shop-nav" id="shop-menu" aria-label="Menu categories">
            <a href="{{ route('shop.catalog', $shop) }}" class="shop-nav-all {{ $route === 'shop.catalog' ? 'active' : '' }}">Full menu</a>
            @foreach ($shopHeaderCategories as $category)
                <a href="{{ route('shop.category', [$shop, $category]) }}"
                   data-shop-category
                   class="{{ request()->route('category')?->id === $category->id ? 'active' : '' }}">
                    {{ $category->name }}
                </a>
            @endforeach

            {{-- The primary links and the account links, which fold into this panel on a phone. Hidden on wider screens. --}}
            <div class="shop-nav-extra">
                <a href="{{ route('shop.home', $shop) }}">Home</a>
                @if ($bookingOpen)
                    <a href="{{ route('shop.book', $shop) }}" class="shop-nav-cta">Book a table</a>
                @endif
                @if ($customer)
                    <a href="{{ route('shop.orders.index', $shop) }}">Orders</a>
                    <a href="{{ route('shop.wishlist.index', $shop) }}">Wishlist</a>
                    @if ($bookingOpen)
                        <a href="{{ route('shop.bookings.index', $shop) }}">Bookings</a>
                    @endif
                    <a href="{{ route('shop.account.edit', $shop) }}">{{ $customer->name }}</a>
                    <form method="POST" action="{{ route('shop.logout', $shop) }}">
                        @csrf
                        <button type="submit" class="shop-nav-signout">Sign out</button>
                    </form>
                @else
                    <a href="{{ route('shop.login', $shop) }}">Sign in</a>
                    <a href="{{ route('shop.register', $shop) }}">Create account</a>
                @endif
            </div>
        </nav>
    </div>
</header>

<main id="shop-main" class="shop-page @yield('page-class')">
    <div class="shop-container">
        @if (session('status'))
            <div class="shop-flash shop-flash-success" role="status"><x-shop-icon name="check" :size="18" /> {{ session('status') }}</div>
        @endif

        @if (session('error'))
            <div class="shop-flash shop-flash-danger" role="alert"><x-shop-icon name="x" :size="18" /> {{ session('error') }}</div>
        @endif

        @yield('content')
    </div>
</main>

<footer class="shop-footer">
    <div class="shop-container">
        <div class="shop-footer-grid">
            <div class="shop-footer-brand">
                @if ($shop->storefrontFooterLogoUrl() || $logo)
                    <img src="{{ $shop->storefrontFooterLogoUrl() ?? $logo }}" alt="{{ $shop->name }}" class="shop-footer-logo">
                @else
                    <strong>{{ $shop->name }}</strong>
                @endif
                @if (filled($shop->storefront_tagline))
                    <p>{{ $shop->storefront_tagline }}</p>
                @endif
            </div>

            <nav class="shop-footer-links" aria-label="Explore">
                <strong>Explore</strong>
                <a href="{{ route('shop.home', $shop) }}">Home</a>
                <a href="{{ route('shop.catalog', $shop) }}">Full menu</a>
                <a href="{{ route('shop.cart', $shop) }}">Cart</a>
                @if ($bookingOpen)
                    <a href="{{ route('shop.book', $shop) }}">Book a table</a>
                @endif
                @if ($customer)
                    <a href="{{ route('shop.orders.index', $shop) }}">Your orders</a>
                @else
                    <a href="{{ route('shop.login', $shop) }}">Sign in</a>
                @endif
            </nav>

            <div class="shop-footer-contact">
                <strong>Visit & contact</strong>
                @if (filled($shop->addressLine()))
                    <span class="shop-footer-line"><x-shop-icon name="pin" :size="16" /> {{ $shop->addressLine() }}</span>
                @endif
                @if ($telHref)
                    <a href="{{ $telHref }}" class="shop-footer-line"><x-shop-icon name="phone" :size="16" /> {{ $shop->phone }}</a>
                @endif
                @if (filled($shop->email))
                    <a href="mailto:{{ $shop->email }}" class="shop-footer-line"><x-shop-icon name="mail" :size="16" /> {{ $shop->email }}</a>
                @endif
            </div>
        </div>

        <div class="shop-footer-bottom">
            <span>&copy; {{ now()->year }} {{ $shop->name }}. All rights reserved.</span>
            <span>Online ordering by RestroOne</span>
        </div>
    </div>
</footer>

{{-- A phone's thumb reaches the bottom of the screen, not the top: the four places a customer goes. --}}
<nav class="shop-tabbar" aria-label="Quick links">
    <a href="{{ route('shop.home', $shop) }}" class="{{ $route === 'shop.home' ? 'is-active' : '' }}"><x-shop-icon name="home" :size="22" /><span>Home</span></a>
    <a href="{{ route('shop.catalog', $shop) }}" class="{{ in_array($route, ['shop.catalog', 'shop.category', 'shop.product'], true) ? 'is-active' : '' }}"><x-shop-icon name="menu" :size="22" /><span>Menu</span></a>
    <a href="{{ route('shop.cart', $shop) }}" class="{{ $route === 'shop.cart' ? 'is-active' : '' }}">
        <span class="shop-tab-icon"><x-shop-icon name="cart" :size="22" /><span class="shop-cart-count" data-shop-cart-count @if ($cartCount < 1) hidden @endif>{{ $cartCount }}</span></span>
        <span>Cart</span>
    </a>
    @if ($customer)
        <a href="{{ route('shop.orders.index', $shop) }}" class="{{ str_starts_with($route, 'shop.orders') || str_starts_with($route, 'shop.account') ? 'is-active' : '' }}"><x-shop-icon name="receipt" :size="22" /><span>Orders</span></a>
    @else
        <a href="{{ route('shop.login', $shop) }}" class="{{ str_starts_with($route, 'shop.login') || str_starts_with($route, 'shop.register') ? 'is-active' : '' }}"><x-shop-icon name="user" :size="22" /><span>Sign in</span></a>
    @endif
</nav>

<script src="{{ asset('assets/js/app.js') }}?v={{ filemtime(public_path('assets/js/app.js')) }}"></script>
<script src="{{ asset('assets/js/page-actions.js') }}?v={{ filemtime(public_path('assets/js/page-actions.js')) }}"></script>
<script src="{{ asset('assets/js/shop-ui.js') }}?v={{ filemtime(public_path('assets/js/shop-ui.js')) }}"></script>
@stack('scripts')
</body>
</html>
