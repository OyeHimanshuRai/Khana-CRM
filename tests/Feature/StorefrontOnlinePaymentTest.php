<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentIntent;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\CartService;
use App\Services\OrderService;
use App\Services\Payments\GatewayManager;
use App\Services\Payments\OfflineGateway;
use App\Services\Payments\RazorpayGateway;
use App\Services\StockService;
use App\Support\CurrentShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Paying for a storefront order online: the order page opens the provider's window, the browser confirms with a
 * signature, the webhook backs it up, and either way the order is invoiced exactly once.
 */
class StorefrontOnlinePaymentTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'rzp_test_secret';

    private const WEBHOOK_SECRET = 'rzp_webhook_secret';

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://localhost');
        $this->seed();
        CurrentShop::forget();
        Http::preventStrayRequests();

        $this->shop = Shop::query()->orderBy('id')->firstOrFail();
    }

    protected function tearDown(): void
    {
        CurrentShop::forget();

        parent::tearDown();
    }

    private function live(): void
    {
        app(GatewayManager::class)->swap(new RazorpayGateway([
            'label' => 'Pay now', 'key' => 'rzp_test_key', 'secret' => self::SECRET, 'webhook_secret' => self::WEBHOOK_SECRET,
            'currency' => 'INR', 'checkout_js' => 'https://example.test/checkout.js', 'api' => 'https://api.example.test/v1',
        ]));

        Http::fake(['api.example.test/*' => Http::response(['id' => 'order_SF1', 'amount' => 18000, 'currency' => 'INR', 'status' => 'created'], 200)]);
    }

    private function customer(?Shop $shop = null): Customer
    {
        static $n = 0;
        $n++;
        $shop ??= $this->shop;

        return Customer::create([
            'shop_id' => $shop->id, 'code' => Customer::nextCode($shop->id), 'name' => "Payer {$n}",
            'mobile' => '9600000'.str_pad((string) $n, 3, '0', STR_PAD_LEFT), 'password' => Hash::make('password123'),
            'type' => 'retail', 'is_active' => true,
        ]);
    }

    private function orderFor(Customer $customer, string $method = 'online'): Order
    {
        $warehouse = Warehouse::defaultFor($this->shop->id);

        $product = Product::create([
            'name' => 'Paid Dish', 'slug' => Product::uniqueSlug('Paid Dish'), 'sku' => Product::generateSku('PAIDDISH'),
            'unit_id' => Unit::where('code', 'PCS')->firstOrFail()->id, 'tax_rate_id' => TaxRate::where('name', 'GST 18%')->firstOrFail()->id,
            'purchase_price' => 100, 'mrp' => 200, 'selling_price' => 180, 'tax_inclusive' => true, 'is_active' => true, 'is_published' => true,
        ]);
        (new StockService())->receive($product, 20, $warehouse, null, 100, StockMovement::PURCHASE, null, null, $this->shop->id);

        app(CartService::class)->add($this->shop, $customer, request(), $product, 1);

        return app(OrderService::class)->place($this->shop, $customer, request(), [
            'address' => ['recipient_name' => $customer->name, 'mobile' => '9876543210', 'address_line1' => 'Road 1'],
            'payment_method' => $method,
        ]);
    }

    private function sign(string $orderId, string $paymentId): string
    {
        return hash_hmac('sha256', $orderId.'|'.$paymentId, self::SECRET);
    }

    public function test_the_order_page_offers_pay_now_only_where_money_can_be_taken(): void
    {
        $customer = $this->customer();
        $order = $this->orderFor($customer);

        app(GatewayManager::class)->swap(new OfflineGateway());
        $this->actingAs($customer, 'customer')->get(route('shop.orders.show', [$this->shop, $order->id]))->assertOk()->assertDontSee('data-order-pay', false);

        $this->live();
        $this->actingAs($customer, 'customer')->get(route('shop.orders.show', [$this->shop, $order->id]))->assertOk()->assertSee('data-order-pay', false);

        // Cash on delivery never asks for a payment.
        $cod = $this->orderFor($customer, 'cod');
        $this->actingAs($customer, 'customer')->get(route('shop.orders.show', [$this->shop, $cod->id]))->assertOk()->assertDontSee('data-order-pay', false);
    }

    public function test_paying_opens_a_provider_order_confirms_with_the_signature_and_invoices_once(): void
    {
        $this->live();
        $customer = $this->customer();
        $order = $this->orderFor($customer);

        $open = $this->actingAs($customer, 'customer')->postJson(route('shop.orders.pay', [$this->shop, $order->id]))->assertOk();
        $reference = $open->json('data.reference');
        $this->assertSame((float) $order->grand_total, (float) $open->json('data.amount'));
        $this->assertNotEmpty($open->json('data.checkout'));

        $payload = [
            'reference' => $reference,
            'razorpay_order_id' => 'order_SF1',
            'razorpay_payment_id' => 'pay_SF1',
            'razorpay_signature' => $this->sign('order_SF1', 'pay_SF1'),
        ];

        $this->actingAs($customer, 'customer')->postJson(route('shop.orders.pay.confirm', [$this->shop, $order->id]), $payload)->assertOk()->assertJsonPath('success', true);

        $order->refresh();
        $this->assertSame(Order::PAYMENT_PAID, $order->payment_status);
        $this->assertNotNull($order->invoice_id);
        $this->assertNull($order->paid_by);
        $invoiceId = $order->invoice_id;

        // The browser pressing again, or the webhook arriving after it, changes nothing.
        $this->actingAs($customer, 'customer')->postJson(route('shop.orders.pay.confirm', [$this->shop, $order->id]), $payload)->assertOk();
        $this->assertSame($invoiceId, $order->fresh()->invoice_id);
        $this->assertSame(1, \App\Models\Invoice::allShops()->count());
    }

    public function test_a_forged_signature_pays_nothing(): void
    {
        $this->live();
        $customer = $this->customer();
        $order = $this->orderFor($customer);

        $reference = $this->actingAs($customer, 'customer')->postJson(route('shop.orders.pay', [$this->shop, $order->id]))->json('data.reference');

        $this->actingAs($customer, 'customer')->postJson(route('shop.orders.pay.confirm', [$this->shop, $order->id]), [
            'reference' => $reference, 'razorpay_order_id' => 'order_SF1', 'razorpay_payment_id' => 'pay_X', 'razorpay_signature' => 'forged',
        ])->assertJsonPath('success', false);

        $this->assertSame(Order::PAYMENT_PENDING, $order->fresh()->payment_status);
        $this->assertNull($order->fresh()->invoice_id);
    }

    public function test_the_webhook_alone_settles_the_order_when_the_browser_never_reports(): void
    {
        $this->live();
        $customer = $this->customer();
        $order = $this->orderFor($customer);

        $this->actingAs($customer, 'customer')->postJson(route('shop.orders.pay', [$this->shop, $order->id]))->assertOk();
        $intent = PaymentIntent::allShops()->firstOrFail();

        $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => 'pay_WH1', 'order_id' => $intent->provider_order_id, 'amount' => (int) round($intent->amount * 100), 'status' => 'captured',
        ]]]]);

        $this->call('POST', '/payments/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET),
        ], $body)->assertOk();

        $this->assertSame(Order::PAYMENT_PAID, $order->fresh()->payment_status);
        $this->assertNotNull($order->fresh()->invoice_id);
    }

    public function test_nobody_can_pay_for_or_confirm_against_another_shoppers_order(): void
    {
        $this->live();
        $owner = $this->customer();
        $other = $this->customer();
        $order = $this->orderFor($owner);

        $this->actingAs($other, 'customer')->postJson(route('shop.orders.pay', [$this->shop, $order->id]))->assertNotFound();

        $reference = $this->actingAs($owner, 'customer')->postJson(route('shop.orders.pay', [$this->shop, $order->id]))->json('data.reference');

        $this->actingAs($other, 'customer')->postJson(route('shop.orders.pay.confirm', [$this->shop, $order->id]), [
            'reference' => $reference, 'razorpay_order_id' => 'order_SF1', 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => $this->sign('order_SF1', 'pay_1'),
        ])->assertNotFound();

        $this->assertSame(Order::PAYMENT_PENDING, $order->fresh()->payment_status);
    }

    public function test_a_reference_from_another_order_is_refused(): void
    {
        $this->live();
        $customer = $this->customer();
        $first = $this->orderFor($customer);
        $second = $this->orderFor($customer);

        $reference = $this->actingAs($customer, 'customer')->postJson(route('shop.orders.pay', [$this->shop, $first->id]))->json('data.reference');

        $this->actingAs($customer, 'customer')->postJson(route('shop.orders.pay.confirm', [$this->shop, $second->id]), [
            'reference' => $reference, 'razorpay_order_id' => 'order_SF1', 'razorpay_payment_id' => 'pay_2', 'razorpay_signature' => $this->sign('order_SF1', 'pay_2'),
        ])->assertNotFound();

        $this->assertSame(Order::PAYMENT_PENDING, $second->fresh()->payment_status);
    }

    public function test_cash_on_delivery_and_cancelled_orders_cannot_open_a_payment(): void
    {
        $this->live();
        $customer = $this->customer();

        $cod = $this->orderFor($customer, 'cod');
        $this->actingAs($customer, 'customer')->postJson(route('shop.orders.pay', [$this->shop, $cod->id]))->assertStatus(409);

        $cancelled = $this->orderFor($customer);
        $cancelled->forceFill(['status' => Order::CANCELLED])->save();
        $this->actingAs($customer, 'customer')->postJson(route('shop.orders.pay', [$this->shop, $cancelled->id]))->assertStatus(409);
    }

    public function test_checkout_sends_an_online_order_straight_to_its_payment_when_the_shop_takes_money(): void
    {
        $this->live();
        $customer = $this->customer();

        $product = Product::create([
            'name' => 'Checkout Dish', 'slug' => Product::uniqueSlug('Checkout Dish'), 'sku' => Product::generateSku('CHKDISH'),
            'unit_id' => Unit::where('code', 'PCS')->firstOrFail()->id, 'tax_rate_id' => TaxRate::where('name', 'GST 18%')->firstOrFail()->id,
            'purchase_price' => 100, 'mrp' => 200, 'selling_price' => 180, 'tax_inclusive' => true, 'is_active' => true, 'is_published' => true,
        ]);
        (new StockService())->receive($product, 20, Warehouse::defaultFor($this->shop->id), null, 100, StockMovement::PURCHASE, null, null, $this->shop->id);
        $this->actingAs($customer, 'customer');
        app(CartService::class)->add($this->shop, $customer, request(), $product, 1);

        $response = $this->post(route('shop.checkout.store', $this->shop), [
            'recipient_name' => 'Payer', 'mobile' => '9876543210', 'address_line1' => 'Road 1', 'payment_method' => 'online',
        ]);

        $order = Order::forShop($this->shop->id)->where('customer_id', $customer->id)->latest('id')->firstOrFail();
        $response->assertRedirect(route('shop.orders.show', [$this->shop, $order->id, 'pay' => 1]));
    }

    public function test_the_order_page_can_follow_its_status_and_only_for_its_own_shopper(): void
    {
        $customer = $this->customer();
        $other = $this->customer();
        $order = $this->orderFor($customer, 'cod');

        $this->actingAs($customer, 'customer')->getJson(route('shop.orders.status', [$this->shop, $order->id]))
            ->assertOk()
            ->assertJsonPath('status', $order->status)
            ->assertJsonPath('finished', false)
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->actingAs($other, 'customer')->getJson(route('shop.orders.status', [$this->shop, $order->id]))->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson(route('shop.orders.status', [$this->shop, $order->id]))->assertUnauthorized();
    }
}
