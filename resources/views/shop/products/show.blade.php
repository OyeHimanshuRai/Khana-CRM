@extends('shop.layouts.app')

@section('title', $product->name)

@section('content')
    @php
        $block = $product->storefrontBlock($shop->id);
        $stock = $product->tracksStock() ? $product->availableStock($shop->id) : 0;
        $mrp = $product->mrpFor($shop->id);
        $price = $product->counterPriceFor($shop->id);
        $images = $product->images;
        $dot = $product->foodTypeDot();
        $off = $mrp > $price && $mrp > 0 ? (int) round(($mrp - $price) / $mrp * 100) : 0;
    @endphp

    <div class="shop-crumbs">
        <a href="{{ route('shop.home', $shop) }}">Home</a>
        <x-shop-icon name="chevron-down" :size="12" class="shop-crumb-sep" />
        <a href="{{ route('shop.catalog', $shop) }}">Menu</a>
        @if ($product->category)
            <x-shop-icon name="chevron-down" :size="12" class="shop-crumb-sep" />
            <a href="{{ route('shop.category', [$shop, $product->category]) }}">{{ $product->category->name }}</a>
        @endif
    </div>

    <div class="shop-pdp">
        <div class="shop-pdp-gallery" data-shop-gallery>
            <div class="shop-pdp-media">
                @if ($images->isNotEmpty())
                    <img src="{{ $images->first()->url() }}" alt="{{ $product->name }}" data-shop-gallery-main fetchpriority="high">
                @else
                    <span class="shop-pdp-noimage"><x-shop-icon name="menu" :size="48" /> No photo yet</span>
                @endif
                @if ($dot)
                    <span class="shop-veg shop-veg-lg" style="--mark: {{ $dot }}" title="{{ $product->foodTypeLabel() }}"></span>
                @endif
            </div>
            @if ($images->count() > 1)
                <div class="shop-pdp-thumbs">
                    @foreach ($images as $image)
                        <button type="button" class="{{ $loop->first ? 'is-active' : '' }}" data-shop-thumb="{{ $image->url() }}" aria-label="Show photo {{ $loop->iteration }}">
                            <img src="{{ $image->url() }}" alt="" loading="lazy">
                        </button>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="shop-pdp-info">
            @if ($product->category)
                <span class="shop-home-kicker">{{ $product->category->name }}</span>
            @endif
            <h1 class="shop-h1">{{ $product->name }}</h1>

            @if ($product->brand)
                <div class="shop-pdp-brand">{{ $product->brand->name }}</div>
            @endif

            <div class="shop-pdp-price">
                <span class="shop-price">₹{{ number_format($price, 2) }}</span>
                @if ($mrp > $price)
                    <span class="shop-price-mrp">₹{{ number_format($mrp, 2) }}</span>
                    <span class="shop-off shop-off-inline">{{ $off }}% off</span>
                @endif
            </div>
            <div class="shop-pdp-tax">Inclusive of all taxes</div>

            @if ($block)
                <div class="shop-badge shop-badge-danger">{{ $block }}</div>
            @elseif ($product->isLowStock($shop->id))
                <div class="shop-badge shop-badge-warning">Only {{ rtrim(rtrim(number_format($stock, 2), '0'), '.') }} {{ $product->unit?->code }} left</div>
            @elseif ($product->tracksStock())
                <div class="shop-badge shop-badge-success">In stock</div>
            @else
                <div class="shop-badge shop-badge-success">Available</div>
            @endif

            @if ($product->short_description)
                <p class="shop-pdp-lead">{{ $product->short_description }}</p>
            @endif

            <form action="{{ route('shop.cart.add', $shop) }}" method="POST" data-ajax data-toast-success="false" class="shop-pdp-buy">
                @csrf
                <input type="hidden" name="product_id" value="{{ $product->id }}">
                <div class="shop-qty">
                    <button type="button" onclick="this.nextElementSibling.stepDown()" aria-label="One less"><x-shop-icon name="minus" :size="16" /></button>
                    <input type="number" name="quantity" value="1" min="1" step="1" aria-label="Quantity">
                    <button type="button" onclick="this.previousElementSibling.stepUp()" aria-label="One more"><x-shop-icon name="plus" :size="16" /></button>
                </div>
                <button type="submit" class="shop-btn shop-btn-grow" @disabled($block !== null)>
                    <x-shop-icon name="cart" :size="18" /> Add to cart
                </button>

                @auth('customer')
                    <button type="button" class="shop-icon-btn shop-heart" aria-label="Add to wishlist"
                        onclick="fetch('{{ route('shop.wishlist.toggle', [$shop, $product]) }}', {method:'POST', headers:{'X-CSRF-TOKEN':'{{ csrf_token() }}','Accept':'application/json'}}).then(r=>r.json()).then(d=>Toast.success(d.message))">
                        <x-shop-icon name="heart" :size="20" />
                    </button>
                @endauth
            </form>

            <dl class="shop-facts">
                @if ($product->manufacturer)
                    <div><dt>Manufacturer</dt><dd>{{ $product->manufacturer }}</dd></div>
                @endif
                @if ($product->foodTypeLabel())
                    <div>
                        <dt>Food type</dt>
                        <dd>
                            {{-- The mark and the words together: colour alone is not a label anybody can rely on. --}}
                            <span class="shop-veg shop-veg-inline" style="--mark: {{ $dot }}" aria-hidden="true"></span>
                            {{ $product->foodTypeLabel() }}
                        </dd>
                    </div>
                @endif
                @if ($product->spiceLabel())
                    <div><dt>Spice</dt><dd>{{ $product->spiceLabel() }}</dd></div>
                @endif
                @if ($product->serves)
                    <div><dt>Serves</dt><dd>{{ $product->serves }}</dd></div>
                @endif
            </dl>

            @if ($product->description)
                <div class="shop-pdp-section">
                    <h2 class="shop-h3">About this dish</h2>
                    <div>{!! nl2br(e($product->description)) !!}</div>
                </div>
            @endif

            @if (filled($product->food_tags))
                <div class="shop-pdp-section">
                    <h2 class="shop-h3">Good to know</h2>
                    <div class="shop-tags">
                        @foreach ($product->food_tags as $tag)
                            <span class="shop-badge">{{ $tag }}</span>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    </div>

    @if ($related->isNotEmpty())
        <section class="shop-home-section shop-related">
            <div class="shop-home-section-heading">
                <div>
                    <span class="shop-home-kicker">Pairs well with</span>
                    <h2 class="shop-h2">You may also like</h2>
                </div>
            </div>
            <div class="shop-grid shop-grid-scroll">
                @foreach ($related as $item)
                    @include('shop.catalog._product-card', ['product' => $item])
                @endforeach
            </div>
        </section>
    @endif
@endsection
