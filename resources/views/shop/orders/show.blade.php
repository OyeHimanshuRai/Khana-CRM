@extends('shop.layouts.app')

@section('title', $order->order_number)

@section('content')
    <div class="shop-crumbs">
        <a href="{{ route('shop.orders.index', $shop) }}">Your orders</a> &rsaquo; {{ $order->order_number }}
    </div>

    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;">
        <h1 class="shop-h1" style="margin:0;">Order {{ $order->order_number }}</h1>
        <span class="shop-badge shop-badge-muted" data-order-status>{{ $order->statusLabel() }}</span>
    </div>

    <div class="shop-layout" style="--shop-side:320px;">
        <div class="shop-panel shop-panel-pad">
            <h2 class="shop-h2">Items</h2>
            @foreach ($order->items as $item)
                <div class="shop-summary-row">
                    <span>{{ $item->product_name }} &times; {{ rtrim(rtrim(number_format($item->quantity, 2), '0'), '.') }}</span>
                    <span>₹{{ number_format($item->line_total, 2) }}</span>
                </div>
            @endforeach

            <h2 class="shop-h2" style="margin-top:24px;">Delivery address</h2>
            <p style="margin:0;">
                {{ $order->ship_recipient_name }}<br>
                {{ $order->shippingAddressLine() }}<br>
                {{ $order->ship_mobile }}
            </p>
        </div>

        <div class="shop-panel shop-panel-pad" style="align-self:start;">
            <h2 class="shop-h2">Payment</h2>
            <div class="shop-summary-row"><span>Method</span><span>{{ strtoupper($order->payment_method) }}</span></div>
            <div class="shop-summary-row"><span>Status</span><span>{{ ucfirst($order->payment_status) }}</span></div>

            <div class="shop-summary-row" style="margin-top:10px;"><span>Subtotal</span><span>₹{{ number_format($order->subtotal, 2) }}</span></div>
            @if ($order->discount_total > 0)
                <div class="shop-summary-row"><span>Discount {{ $order->coupon_code ? "($order->coupon_code)" : '' }}</span><span>&minus;₹{{ number_format($order->discount_total, 2) }}</span></div>
            @endif
            <div class="shop-summary-row total"><span>Total</span><span>₹{{ number_format($order->grand_total, 2) }}</span></div>

            @if ($order->invoice_id)
                <div class="shop-badge shop-badge-success" style="margin-top:14px;">Invoiced</div>
            @endif

            @if ($canPay)
                <p data-order-pay-message role="status" hidden style="margin:14px 0 0;color:var(--shop-muted);"></p>
                <button type="button" class="shop-btn" style="width:100%;margin-top:14px;" data-order-pay
                        data-url="{{ route('shop.orders.pay', [$shop, $order->id]) }}"
                        data-shop-name="{{ $shop->name }}"
                        data-name="{{ $order->ship_recipient_name }}" data-mobile="{{ $order->ship_mobile }}"
                        data-auto="{{ request()->boolean('pay') ? '1' : '0' }}">
                    Pay ₹{{ number_format((float) $order->grand_total, 2) }} now
                </button>
            @endif
        </div>
    </div>
@endsection

@if ($canPay)
    @push('scripts')
        @if (filled($checkoutScript))
            <script src="{{ $checkoutScript }}"></script>
        @endif
        <script src="{{ asset('assets/js/shop-booking.js') }}?v={{ filemtime(public_path('assets/js/shop-booking.js')) }}"></script>
        <script @nonce>
            (function () {
                var button = document.querySelector('[data-order-pay]');
                var box = document.querySelector('[data-order-pay-message]');
                if (!button) return;

                function say(text) { box.hidden = !text; box.textContent = text || ''; }

                function start() {
                    button.disabled = true;
                    say('Opening secure payment…');
                    window.ShopBooking.call('POST', button.dataset.url).then(function (result) {
                        if (!result.success) { say(result.message); button.disabled = false; return; }
                        window.ShopBooking.pay(result.data, {
                            shopName: button.dataset.shopName,
                            prefill: { name: button.dataset.name, contact: button.dataset.mobile },
                            description: 'Order {{ $order->order_number }}',
                            confirming: 'Payment received. Confirming your order…',
                            dismissed: 'Payment not completed. Your order is saved - you can pay from this page.',
                            retry: ' You can try again from this page.',
                            say: say,
                            onDone: function () { button.disabled = false; }
                        });
                    });
                }

                button.addEventListener('click', start);
                if (button.dataset.auto === '1') start();
            })();
        </script>
    @endpush
@endif

@unless (in_array($order->status, [\App\Models\Order::DELIVERED, \App\Models\Order::CANCELLED], true))
    @push('scripts')
        <script @nonce>
            /* Follow the order: when the shop moves it on (or a payment lands) the page refreshes itself. */
            (function () {
                var url = @json(route('shop.orders.status', [$shop, $order->id]));
                var seen = @json($order->status.'|'.$order->payment_status);
                var badge = document.querySelector('[data-order-status]');
                var timer = null;

                function check() {
                    if (document.hidden) return;
                    fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                        .then(function (r) { return r.ok ? r.json() : null; })
                        .then(function (s) {
                            if (!s) return;
                            if (badge) badge.textContent = s.label;
                            if (s.status + '|' + s.payment_status !== seen) { window.location.reload(); return; }
                            if (s.finished) window.clearInterval(timer);
                        })
                        .catch(function () { /* offline: try again on the next tick */ });
                }

                timer = window.setInterval(check, 15000);
                document.addEventListener('visibilitychange', function () { if (!document.hidden) check(); });
            })();
        </script>
    @endpush
@endunless
