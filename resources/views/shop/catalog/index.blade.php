@extends('shop.layouts.app')

@section('title', $category?->name ?? 'Menu')

@section('content')
    <div class="shop-pagehead">
        <div>
            <div class="shop-crumbs">
                <a href="{{ route('shop.home', $shop) }}">Home</a>
                <x-shop-icon name="chevron-down" :size="12" class="shop-crumb-sep" />
                <a href="{{ route('shop.catalog', $shop) }}">Menu</a>
                @if ($category)
                    <x-shop-icon name="chevron-down" :size="12" class="shop-crumb-sep" /> {{ $category->name }}
                @endif
            </div>
            <h1 class="shop-h1">{{ $category?->name ?? 'Our menu' }}</h1>
        </div>
        <span class="shop-count">{{ $products->total() }} {{ \Illuminate\Support\Str::plural('dish', $products->total()) }}</span>
    </div>

    {{-- One toolbar: search, sort and the less-used filters. The same fields the page has always had. --}}
    <form method="GET" class="shop-toolbar" id="shop-search" data-shop-filters-form>
        <label class="shop-toolbar-search">
            <x-shop-icon name="search" :size="18" />
            <span class="sr-only">Search the menu</span>
            <input type="search" name="q" value="{{ request('q') }}" placeholder="Search dishes" autocomplete="off">
        </label>

        <label class="shop-toolbar-sort">
            <span class="sr-only">Sort by</span>
            <select name="sort" id="sort" onchange="this.form.submit()">
                <option value="">Recommended</option>
                <option value="price_asc" @selected(request('sort') === 'price_asc')>Price: low to high</option>
                <option value="price_desc" @selected(request('sort') === 'price_desc')>Price: high to low</option>
            </select>
            <x-shop-icon name="chevron-down" :size="16" />
        </label>

        <details class="shop-filters-fold" data-shop-filters @if (request()->filled('brand_id') || request()->filled('min_price') || request()->filled('max_price')) open @endif>
            <summary class="shop-filters-summary"><x-shop-icon name="sliders" :size="18" /> <span>Filters</span></summary>
            <div class="shop-filters-panel">
                @if ($brands->isNotEmpty())
                    <div class="shop-filter-group">
                        <label for="brand_id">Brand</label>
                        <select name="brand_id" id="brand_id" onchange="this.form.submit()">
                            <option value="">All brands</option>
                            @foreach ($brands as $brand)
                                <option value="{{ $brand->id }}" @selected(request('brand_id') == $brand->id)>{{ $brand->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="shop-filter-group">
                    <label>Price (₹)</label>
                    <div class="shop-filter-price">
                        <input type="number" name="min_price" placeholder="Min" min="0" value="{{ request('min_price') }}" aria-label="Minimum price">
                        <input type="number" name="max_price" placeholder="Max" min="0" value="{{ request('max_price') }}" aria-label="Maximum price">
                    </div>
                </div>
                <div class="shop-filter-actions">
                    <a href="{{ $category ? route('shop.category', [$shop, $category]) : route('shop.catalog', $shop) }}" class="shop-btn shop-btn-outline shop-btn-sm">Clear</a>
                    <button type="submit" class="shop-btn shop-btn-sm">Apply</button>
                </div>
            </div>
        </details>
    </form>

    {{-- Categories as a row of chips: one tap to any section, and the page keeps its width for the dishes. --}}
    <nav class="shop-chips" aria-label="Categories">
        <a href="{{ route('shop.catalog', $shop) }}" class="{{ ! $category ? 'is-active' : '' }}">All</a>
        @foreach ($categories as $cat)
            <a href="{{ route('shop.category', [$shop, $cat]) }}" class="{{ $category?->id === $cat->id ? 'is-active' : '' }}">{{ $cat->name }}</a>
        @endforeach
    </nav>

    @if ($products->isEmpty())
        <div class="shop-empty">
            <x-shop-icon name="search" :size="34" />
            <strong>No dishes match your search</strong>
            <span>Try a different word, or clear the filters.</span>
            <a href="{{ route('shop.catalog', $shop) }}" class="shop-btn shop-btn-sm">See the full menu</a>
        </div>
    @else
        <div class="shop-grid">
            @foreach ($products as $product)
                @include('shop.catalog._product-card', ['product' => $product])
            @endforeach
        </div>

        <div class="shop-pagination">
            {{ $products->links() }}
        </div>
    @endif
@endsection
