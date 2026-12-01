<?php

namespace Tests\Feature;

use App\Models\PaymentIntent;
use App\Models\RestaurantTable;
use App\Models\Shop;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\PaymentIntentService;
use App\Services\Payments\GatewayManager;
use App\Services\Payments\OfflineGateway;
use App\Services\Payments\RazorpayGateway;
use App\Support\CurrentShop;
use App\Support\CurrentTenant;
use App\Support\Modules;
use App\Support\PlanAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * A restaurant's own Razorpay account (Settings > Online payments).
 *
 * The properties that matter: a company's guests' money goes through THAT company's keys and nobody else's; a
 * webhook is checked against the secret of the company the payment belongs to; secrets are encrypted at rest and
 * never come back out; and a company with nothing saved behaves exactly as before.
 */
class TenantPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shopA;

    private Shop $shopB;

    private User $ownerA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://localhost');
        $this->seed();
        $this->resetState();
        Http::preventStrayRequests();

        $this->shopA = Shop::query()->withoutGlobalScopes()->orderBy('id')->firstOrFail();

        $this->ownerA = User::create([
            'tenant_id' => $this->shopA->tenant_id, 'name' => 'Owner A', 'email' => 'owner-a@pay.test',
            'password' => 'Owner-a-1234', 'is_admin' => true, 'current_shop_id' => $this->shopA->id,
        ]);
        $this->ownerA->shops()->attach($this->shopA->id, ['is_default' => true]);
        $this->ownerA->assignRole('Tenant Owner');

        $this->post('/register', [
            'business_name' => 'Rival Cafe', 'name' => 'Owner Of B', 'email' => 'owner-b@pay.test', 'mobile' => '9999999999',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123', 'plan' => 'restaurant', 'period' => 'monthly', 'terms' => '1',
        ])->assertRedirect(route('landing'));

        $this->ownerB = User::query()->withoutGlobalScopes()->where('email', 'owner-b@pay.test')->firstOrFail();
        $this->ownerB->forceFill(['email_verified_at' => now()])->saveQuietly();
        $this->shopB = Shop::query()->withoutGlobalScopes()->where('tenant_id', $this->ownerB->tenant_id)->firstOrFail();

        Auth::guard('web')->logout();
        $this->flushSession();
        $this->resetState();
    }

    protected function tearDown(): void
    {
        $this->resetState();

        parent::tearDown();
    }

    private function resetState(): void
    {
        CurrentShop::forget();
        CurrentTenant::forget();
        PlanAccess::forget();
        Modules::forget();
        app()->forgetInstance(GatewayManager::class);
    }

    private function as(User $user): static
    {
        $this->resetState();

        return $this->actingAs($user);
    }

    private function platformKeys(): void
    {
        config(['payments.gateway' => 'razorpay', 'payments.gateways.razorpay.key' => 'rzp_test_PLATFORM1',
            'payments.gateways.razorpay.secret' => 'platform-secret-1', 'payments.gateways.razorpay.webhook_secret' => 'platform-hook-1',
            'payments.gateways.razorpay.api' => 'https://api.example.test/v1']);
    }

    private function ownKeys(int $tenantId, string $suffix): void
    {
        TenantSetting::put($tenantId, [
            'payment_gateway' => 'razorpay', 'razorpay_key' => 'rzp_test_OWN'.$suffix,
            'razorpay_secret' => 'own-secret-'.$suffix, 'razorpay_webhook_secret' => 'own-hook-'.$suffix,
        ]);
        app()->forgetInstance(GatewayManager::class);
    }

    private function table(Shop $shop, string $code): RestaurantTable
    {
        $floor = \App\Models\Floor::query()->withoutGlobalScopes()->firstOrCreate(
            ['shop_id' => $shop->id, 'code' => 'F'.$shop->id],
            ['name' => 'Floor', 'is_active' => true, 'tenant_id' => $shop->tenant_id],
        );

        $table = new RestaurantTable(['shop_id' => $shop->id, 'floor_id' => $floor->id, 'name' => $code, 'code' => $code, 'capacity' => 2, 'status' => RestaurantTable::AVAILABLE, 'is_active' => true]);
        $table->saveQuietly();

        return $table;
    }

    private function fakeOrder(string $id): void
    {
        Http::fake(['api.example.test/*' => Http::response(['id' => $id, 'amount' => 10000, 'currency' => 'INR', 'status' => 'created'], 200)]);
    }

    /* ------------------------------------------------------- which account */

    public function test_a_company_with_nothing_saved_rides_on_the_platform_gateway(): void
    {
        $this->platformKeys();

        $this->assertInstanceOf(RazorpayGateway::class, app(GatewayManager::class)->forShop($this->shopA->id));
        $this->assertFalse(app(GatewayManager::class)->hasOwnSettings($this->shopA->tenant_id));
    }

    public function test_with_the_fallback_off_a_company_without_its_own_keys_takes_no_online_payment(): void
    {
        $this->platformKeys();
        config(['payments.platform_fallback' => false]);

        $this->assertInstanceOf(OfflineGateway::class, app(GatewayManager::class)->forShop($this->shopA->id));

        $this->ownKeys($this->shopA->tenant_id, 'A');
        $this->assertInstanceOf(RazorpayGateway::class, app(GatewayManager::class)->forShop($this->shopA->id));
    }

    public function test_each_companys_money_goes_through_its_own_keys_and_nobody_elses(): void
    {
        $this->platformKeys();
        $this->ownKeys($this->shopA->tenant_id, 'A');
        $this->ownKeys($this->shopB->tenant_id, 'B');

        $payments = app(PaymentIntentService::class);

        $auth = fn (string $key, string $secret) => fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode($key.':'.$secret));

        $this->fakeOrder('order_A');
        $payments->open($this->table($this->shopA, 'A1'), 100, $this->shopA->id);
        Http::assertSent($auth('rzp_test_OWNA', 'own-secret-A'));
        Http::assertNotSent($auth('rzp_test_OWNB', 'own-secret-B'));
        Http::assertNotSent($auth('rzp_test_PLATFORM1', 'platform-secret-1'));

        $this->fakeOrder('order_B');
        $payments->open($this->table($this->shopB, 'B1'), 100, $this->shopB->id);
        Http::assertSent($auth('rzp_test_OWNB', 'own-secret-B'));
        Http::assertNotSent($auth('rzp_test_PLATFORM1', 'platform-secret-1'));
    }

    public function test_switching_online_payment_off_beats_the_platform_fallback(): void
    {
        $this->platformKeys();
        TenantSetting::put($this->shopA->tenant_id, ['payment_gateway' => 'offline']);

        $this->assertInstanceOf(OfflineGateway::class, app(GatewayManager::class)->forShop($this->shopA->id));
        // Company B saved nothing and is untouched.
        $this->assertInstanceOf(RazorpayGateway::class, app(GatewayManager::class)->forShop($this->shopB->id));
    }

    public function test_secrets_are_encrypted_at_rest_and_read_back_whole(): void
    {
        $this->ownKeys($this->shopA->tenant_id, 'A');

        $raw = DB::table('tenant_settings')->where('tenant_id', $this->shopA->tenant_id)->pluck('value', 'key');

        $this->assertSame('rzp_test_OWNA', $raw['razorpay_key']);
        $this->assertStringNotContainsString('own-secret-A', (string) $raw['razorpay_secret']);
        $this->assertStringNotContainsString('own-hook-A', (string) $raw['razorpay_webhook_secret']);
        $this->assertSame('own-secret-A', TenantSetting::get($this->shopA->tenant_id, 'razorpay_secret'));
    }

    /* ----------------------------------------------------------- webhooks */

    private function webhook(string $orderId, int $paise, string $secret)
    {
        $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => 'pay_1', 'order_id' => $orderId, 'amount' => $paise, 'status' => 'captured',
        ]]]]);

        return $this->call('POST', '/payments/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, $secret),
        ], $body);
    }

    public function test_a_webhook_is_checked_against_the_secret_of_the_company_it_belongs_to(): void
    {
        $this->platformKeys();
        $this->ownKeys($this->shopA->tenant_id, 'A');
        $this->ownKeys($this->shopB->tenant_id, 'B');

        $this->fakeOrder('order_A');
        $intent = app(PaymentIntentService::class)->open($this->table($this->shopA, 'A2'), 100, $this->shopA->id);

        // Company B's secret, the platform's secret: neither can pay company A's order.
        $this->webhook('order_A', 10000, 'own-hook-B')->assertOk();
        $this->webhook('order_A', 10000, 'platform-hook-1')->assertOk();
        $this->assertSame(PaymentIntent::PENDING, $intent->fresh()->status);

        // Its own secret does.
        $this->webhook('order_A', 10000, 'own-hook-A')->assertOk();
        $this->assertSame(PaymentIntent::PAID, $intent->fresh()->status);
    }

    /* ------------------------------------------------------------- the screen */

    public function test_an_owner_saves_their_own_keys_and_the_secret_never_comes_back(): void
    {
        $this->platformKeys();
        Http::fake(['api.example.test/*' => Http::response(['entity' => 'collection', 'items' => []], 200)]);

        $this->as($this->ownerA)->putJson(route('admin.online-payments.settings.update'), [
            'mode' => 'own', 'razorpay_key' => 'rzp_live_ABCDEF123456', 'razorpay_secret' => 'super-secret-value', 'razorpay_webhook_secret' => 'hook-secret-1',
        ])->assertOk()->assertJsonPath('success', true)->assertJsonMissingPath('data.secret');

        $this->assertSame('rzp_live_ABCDEF123456', TenantSetting::get($this->shopA->tenant_id, 'razorpay_key'));
        $this->assertFalse(TenantSetting::has($this->shopB->tenant_id, 'razorpay_key'));

        $page = $this->as($this->ownerA)->get(route('admin.online-payments.settings'))->assertOk();
        $page->assertSee('rzp_live_ABCDEF123456')->assertDontSee('super-secret-value')->assertDontSee('hook-secret-1');
        $page->assertSee('saved — type to replace');
    }

    public function test_leaving_the_secret_box_empty_keeps_the_saved_secret(): void
    {
        Http::fake(['*' => Http::response(['items' => []], 200)]);
        $this->ownKeys($this->shopA->tenant_id, 'A');

        $this->as($this->ownerA)->putJson(route('admin.online-payments.settings.update'), [
            'mode' => 'own', 'razorpay_key' => 'rzp_test_NEWKEY123456', 'razorpay_secret' => '',
        ])->assertOk();

        $this->assertSame('own-secret-A', TenantSetting::get($this->shopA->tenant_id, 'razorpay_secret'));
        $this->assertSame('rzp_test_NEWKEY123456', TenantSetting::get($this->shopA->tenant_id, 'razorpay_key'));
    }

    public function test_a_wrong_looking_key_and_a_missing_secret_are_refused(): void
    {
        $this->as($this->ownerA)->putJson(route('admin.online-payments.settings.update'), [
            'mode' => 'own', 'razorpay_key' => 'not-a-key', 'razorpay_secret' => 'super-secret-value',
        ])->assertStatus(422)->assertJsonValidationErrors('razorpay_key');

        $this->as($this->ownerA)->putJson(route('admin.online-payments.settings.update'), [
            'mode' => 'own', 'razorpay_key' => 'rzp_test_ABCDEF123456',
        ])->assertStatus(422)->assertJsonPath('success', false);

        $this->assertFalse(TenantSetting::has($this->shopA->tenant_id, 'razorpay_key'));
    }

    public function test_keys_razorpay_rejects_are_said_straight_away(): void
    {
        $this->platformKeys();
        Http::fake(['api.example.test/*' => Http::response(['error' => 'Authentication failed'], 401)]);

        $this->as($this->ownerA)->putJson(route('admin.online-payments.settings.update'), [
            'mode' => 'own', 'razorpay_key' => 'rzp_test_ABCDEF123456', 'razorpay_secret' => 'super-secret-value',
        ])->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_going_back_to_the_platform_forgets_the_companys_keys_and_off_keeps_them(): void
    {
        $this->ownKeys($this->shopA->tenant_id, 'A');

        $this->as($this->ownerA)->putJson(route('admin.online-payments.settings.update'), ['mode' => 'off'])->assertOk();
        $this->assertSame('offline', TenantSetting::get($this->shopA->tenant_id, 'payment_gateway'));
        $this->assertTrue(TenantSetting::has($this->shopA->tenant_id, 'razorpay_key'));

        $this->as($this->ownerA)->putJson(route('admin.online-payments.settings.update'), ['mode' => 'platform'])->assertOk();
        $this->assertSame([], TenantSetting::for($this->shopA->tenant_id));

        config(['payments.platform_fallback' => false]);
        $this->as($this->ownerA)->putJson(route('admin.online-payments.settings.update'), ['mode' => 'platform'])->assertStatus(422);
    }

    public function test_one_owner_cannot_touch_another_companys_settings(): void
    {
        $this->ownKeys($this->shopB->tenant_id, 'B');

        // Whatever the request says, it is the signed-in owner's own company that changes.
        $this->as($this->ownerA)->putJson(route('admin.online-payments.settings.update'), [
            'mode' => 'off', 'tenant_id' => $this->shopB->tenant_id,
        ])->assertOk();

        $this->assertSame('razorpay', TenantSetting::get($this->shopB->tenant_id, 'payment_gateway'));
        $this->assertSame('offline', TenantSetting::get($this->shopA->tenant_id, 'payment_gateway'));
    }

    public function test_only_the_owner_level_right_opens_the_screen(): void
    {
        $cashier = User::create([
            'tenant_id' => $this->shopA->tenant_id, 'name' => 'Cashier', 'email' => 'cashier@pay.test', 'password' => 'Cashier-1234',
            'is_admin' => true, 'current_shop_id' => $this->shopA->id,
        ]);
        $cashier->shops()->attach($this->shopA->id, ['is_default' => true]);
        $cashier->givePermissionTo(['dashboard.overview.view', 'finance.online_payments.view', 'finance.online_payments.refund']);

        $this->as($cashier)->get(route('admin.online-payments.settings'))->assertForbidden();
        $this->as($cashier)->putJson(route('admin.online-payments.settings.update'), ['mode' => 'off'])->assertForbidden();
    }

    public function test_the_platform_administrator_has_no_company_to_change(): void
    {
        $admin = User::query()->where('email', 'admin@erp.test')->firstOrFail();

        $this->as($admin)->getJson(route('admin.online-payments.settings'))->assertForbidden();
    }

    public function test_the_test_button_reports_what_razorpay_says(): void
    {
        $this->platformKeys();
        $this->ownKeys($this->shopA->tenant_id, 'A');

        // Two answers in turn: Http::fake keeps the first stub it was given, so a second fake() would change nothing.
        Http::fake(['api.example.test/*' => Http::sequence()->push(['items' => []], 200)->push([], 401)]);
        $this->as($this->ownerA)->postJson(route('admin.online-payments.settings.verify'))->assertOk()->assertJsonPath('success', true);

        $this->as($this->ownerA)->postJson(route('admin.online-payments.settings.verify'))->assertStatus(422)->assertJsonPath('success', false);
    }
}
