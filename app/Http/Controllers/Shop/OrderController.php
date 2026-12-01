<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class OrderController extends Controller
{
    public function index(Shop $shop): View
    {
        $orders = Order::forShop($shop->id)
            ->where('customer_id', Auth::guard('customer')->id())
            ->with('items')
            ->latest('placed_at')
            ->paginate(15);

        return view('shop.orders.index', compact('orders'));
    }

    public function show(Shop $shop, int $order): View
    {
        $order = Order::forShop($shop->id)
            ->where('customer_id', Auth::guard('customer')->id())
            ->with(['items', 'coupon'])
            ->findOrFail($order);

        // "Pay now" appears only for an online order still owing, and only where the outlet can really take money.
        $gateways = app(\App\Services\Payments\GatewayManager::class);
        $canPay = $order->payment_method === 'online'
            && $order->payment_status === Order::PAYMENT_PENDING
            && ! $order->isCancelled()
            && ! $order->hasInvoice()
            && $gateways->isLive();

        return view('shop.orders.show', [
            'order' => $order,
            'canPay' => $canPay,
            'checkoutScript' => $canPay ? (string) config('payments.gateways.'.config('payments.gateway').'.checkout_js') : '',
        ]);
    }

    /**
     * Where an order is right now, for the order page to follow along without being reloaded by hand.
     *
     * Found through the signed-in shopper, like every other read of an order here.
     */
    public function status(Shop $shop, int $order): JsonResponse
    {
        $order = Order::forShop($shop->id)
            ->where('customer_id', Auth::guard('customer')->id())
            ->findOrFail($order);

        return response()->json([
            'status' => $order->status,
            'label' => $order->statusLabel(),
            'payment_status' => $order->payment_status,
            'finished' => in_array($order->status, [Order::DELIVERED, Order::CANCELLED], true),
        ])->header('Cache-Control', 'no-store');
    }
}
