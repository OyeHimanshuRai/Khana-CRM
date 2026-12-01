<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentIntent;
use App\Models\Shop;
use App\Services\PaymentIntentService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Paying for a storefront order online.
 *
 * The same three steps as a booking's advance (Shop\BookingController): open a provider order, let the browser
 * confirm with the provider's signature, report a failure. The webhook is the record behind them, and capture
 * happens once however the browser and the webhook race (PaymentIntentService::capture).
 *
 * Every step finds the order through the signed-in shopper first, so nobody can open a payment for, or confirm
 * one against, an order that is not theirs - and the intent is found through the order, so one order's payment
 * can never settle another.
 */
class OrderPaymentController extends Controller
{
    public function __construct(private readonly PaymentIntentService $payments) {}

    public function open(Shop $shop, int $order): JsonResponse
    {
        $order = $this->mine($shop, $order);

        if (! $this->payable($order)) {
            return ApiResponse::error('This order does not need a payment.', [], 409);
        }

        try {
            $intent = $this->payments->open($order, (float) $order->grand_total, $shop->id);
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), [], 409);
        }

        return ApiResponse::success('', [
            'reference' => $intent->reference,
            'amount' => (float) $intent->amount,
            'checkout' => $this->payments->checkoutFor($intent),
            'confirm_url' => route('shop.orders.pay.confirm', [$shop, $order->id]),
            'failed_url' => route('shop.orders.pay.failed', [$shop, $order->id]),
            'show_url' => route('shop.orders.show', [$shop, $order->id]),
        ]);
    }

    public function confirm(Request $request, Shop $shop, int $order): JsonResponse
    {
        $order = $this->mine($shop, $order);
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:64'],
            'razorpay_order_id' => ['nullable', 'string', 'max:120'],
            'razorpay_payment_id' => ['nullable', 'string', 'max:120'],
            'razorpay_signature' => ['nullable', 'string', 'max:255'],
        ]);

        $intent = $this->intent($order, $data['reference']);

        if ($intent === null) {
            return ApiResponse::error('That payment does not belong to this order.', [], 404);
        }

        try {
            $this->payments->confirmFromBrowser($intent, $data);
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage());
        }

        return ApiResponse::success('Payment received. Thank you!', [], route('shop.orders.show', [$shop, $order->id]));
    }

    public function failed(Request $request, Shop $shop, int $order): JsonResponse
    {
        $order = $this->mine($shop, $order);
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:64'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        $intent = $this->intent($order, $data['reference']);

        if ($intent === null) {
            return ApiResponse::error('That payment does not belong to this order.', [], 404);
        }

        $this->payments->fail($intent, $data['reason'] ?: 'The payment did not go through.');

        return ApiResponse::success('');
    }

    /** Only the signed-in shopper's own order at this outlet. */
    private function mine(Shop $shop, int $id): Order
    {
        return Order::forShop($shop->id)
            ->where('customer_id', Auth::guard('customer')->id())
            ->findOrFail($id);
    }

    /** Chosen "pay online", still owing, still alive. */
    private function payable(Order $order): bool
    {
        return $order->payment_method === 'online'
            && $order->payment_status === Order::PAYMENT_PENDING
            && ! $order->isCancelled()
            && ! $order->hasInvoice();
    }

    private function intent(Order $order, string $reference): ?PaymentIntent
    {
        return PaymentIntent::allShops()
            ->where('reference', $reference)
            ->where('payable_type', $order->getMorphClass())
            ->where('payable_id', $order->id)
            ->first();
    }
}
