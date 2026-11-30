@php
    $block = $product->storefrontBlock($shop->id);
    $mrp = $product->mrpFor($shop->id);
    $price = $product->counterPriceFor($shop->id);
    $image = $product->images->first()?->url();
    $dot = $product->foodTypeDot();
    $off = $mrp > $price && $mrp > 0 ? (int) round(($mrp - $price) / $mrp * 100) : 0;
    $href = route('shop.product', [$shop, $product]);
@endphp

<article class="shop-card {{ $block ? 'is-off' : '' }}">
    <a href="{{ $href }}" class="shop-card-media" tabindex="-1" aria-hidden="true">
        @if ($image)
            <img src="{{ $image }}" alt="" loading="lazy" decoding="async">
        @else
            <span class="shop-card-placeholder">
                <x-shop-icon name="menu" :size="34" />
            </span>
        @endif

        @if ($dot)
            {{-- The veg / non-veg mark, with its words for anybody who cannot tell the colours apart. --}}
            <span class="shop-veg" style="--mark: {{ $dot }}" title="{{ $product->foodTypeLabel() }}"></span>
        @endif

        @if ($product->is_featured && ! $block)
            <span class="shop-ribbon"><x-shop-icon name="star" :size="12" /> Featured</span>
        @endif

        @if ($off > 0 && ! $block)
            <span class="shop-off">{{ $off }}% off</span>
        @endif

        @if ($block)
            <span class="shop-card-block">{{ $block }}</span>
        @endif
    </a>

    <div class="shop-card-body">
        @if ($product->category)
            <span class="shop-card-meta">{{ $product->category->name }}</span>
        @elseif ($product->brand)
            <span class="shop-card-meta">{{ $product->brand->name }}</span>
        @endif

        <a href="{{ $href }}" class="shop-card-name">{{ $product->name }}</a>

        @if ($product->isLowStock($shop->id) && ! $block)
            <span class="shop-stock-low">Only a few left</span>
        @endif

        <div class="shop-card-foot">
            <div class="shop-card-price">
                <span class="shop-price">₹{{ number_format($price, 2) }}</span>
                @if ($mrp > $price)
                    <span class="shop-price-mrp">₹{{ number_format($mrp, 2) }}</span>
                @endif
            </div>

            <form action="{{ route('shop.cart.add', $shop) }}" method="POST" data-ajax data-toast-success="false">
                @csrf
                <input type="hidden" name="product_id" value="{{ $product->id }}">
                <input type="hidden" name="quantity" value="1">
                <button type="submit" class="shop-add" @disabled($block !== null) aria-label="Add {{ $product->name }} to cart">
                    <x-shop-icon name="plus" :size="16" />
                    <span>Add</span>
                </button>
            </form>
        </div>
    </div>
</article>
