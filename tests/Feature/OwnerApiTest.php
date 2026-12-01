<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\LoginHistory;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AlertService;
use App\Support\ApiAbilities;
use App\Support\CurrentShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * The owner's phone app: signing in for a token, then reading the day.
 *
 * What matters here is that the app is never a bigger door than the website: the same sign-in checks, a token no
 * wider than the person's own rights, and every figure behind its own permission.
 */
class OwnerApiTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'owner-password-1';

    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://localhost');
        $this->seed();
        CurrentShop::forget();
    }

    protected function tearDown(): void
    {
        CurrentShop::forget();

        parent::tearDown();
    }

    private function shop(): Shop
    {
        return Shop::query()->orderBy('id')->firstOrFail();
    }

    /** @param  array<int, string>  $permissions */
    private function person(array $permissions, string $email = 'owner@app.test', array $attributes = []): User
    {
        $user = User::create(array_merge([
            'tenant_id' => $this->shop()->tenant_id, 'name' => 'App Owner', 'email' => $email,
            'password' => self::PASSWORD, 'is_admin' => true, 'is_active' => true,
        ], $attributes));

        $user->shops()->syncWithoutDetaching([$this->shop()->id => ['is_default' => true]]);
        $user->forceFill(['current_shop_id' => $this->shop()->id, 'all_shops_view' => false])->save();
        $user->givePermissionTo($permissions);
        CurrentShop::forget();

        return $user->fresh();
    }

    private function allRights(): array
    {
        return [...array_values(ApiAbilities::PERMISSIONS), 'kitchen.tickets.view', 'dashboard.overview.view'];
    }

    private function signIn(string $email = 'owner@app.test', string $password = self::PASSWORD)
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password, 'device_name' => 'Pixel test']);
    }

    private function bearer(string $email = 'owner@app.test'): array
    {
        $token = $this->signIn($email)->assertOk()->json('data.token');
        CurrentShop::forget();
        // The next call is a fresh request: nothing carried over from the sign-in.
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }

    /* ----------------------------------------------------------- sign-in */

    public function test_signing_in_gives_a_token_no_wider_than_the_persons_own_rights(): void
    {
        $this->person(['dashboard.overview.view', 'reports.sales_report.view']);

        $response = $this->signIn()->assertOk();

        $abilities = $response->json('data.abilities');
        $this->assertEqualsCanonicalizing(['dashboard:read', 'reports:read', 'alerts:read'], $abilities);
        $this->assertNotEmpty($response->json('data.token'));
        $this->assertNotNull($response->json('data.expires_at'));
        $this->assertDatabaseHas('login_histories', ['email' => 'owner@app.test', 'status' => LoginHistory::SUCCESS]);
    }

    public function test_a_wrong_password_is_refused_recorded_and_eventually_locked_out(): void
    {
        $this->person($this->allRights());

        for ($i = 0; $i < 5; $i++) {
            $this->signIn('owner@app.test', 'wrong-password')->assertStatus(422)->assertJsonValidationErrors('password');
        }

        // Even the right password is refused once the account is locked out from this address.
        $this->signIn()->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertDatabaseHas('login_histories', ['email' => 'owner@app.test', 'reason' => 'throttled']);

        RateLimiter::clear(\Illuminate\Support\Str::transliterate('owner@app.test|127.0.0.1'));
    }

    public function test_the_same_refusals_as_the_website_apply(): void
    {
        $this->person($this->allRights(), 'gone@app.test', ['is_active' => false]);
        $this->signIn('gone@app.test')->assertStatus(422)->assertJsonValidationErrors('email');

        $this->person($this->allRights(), 'notadmin@app.test', ['is_admin' => false]);
        $this->signIn('notadmin@app.test')->assertStatus(422)->assertJsonValidationErrors('email');

        $this->signIn('nobody@app.test')->assertStatus(422)->assertJsonValidationErrors('email');

        // A person with no right the app can show has nothing to sign in for.
        $this->person([], 'empty@app.test');
        $this->signIn('empty@app.test')->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_the_platform_administrator_cannot_use_a_restaurants_app(): void
    {
        $platform = User::query()->get()->first(fn (User $u) => $u->isSuperAdmin());
        $this->assertNotNull($platform, 'The seed has no platform administrator.');
        $platform->forceFill(['password' => self::PASSWORD])->save();

        $this->signIn($platform->email)->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_a_suspended_company_cannot_sign_in(): void
    {
        $this->person($this->allRights());
        Tenant::query()->whereKey($this->shop()->tenant_id)->update(['is_active' => false, 'suspended_at' => now(), 'suspend_reason' => 'dispute']);

        $this->signIn()->assertStatus(422);
    }

    public function test_signing_out_deletes_only_this_phones_token(): void
    {
        $this->person($this->allRights());
        $first = $this->bearer();
        $second = $this->bearer();

        $this->postJson('/api/v1/auth/logout', [], $first)->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/owner/dashboard', $first)->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/owner/dashboard', $second)->assertOk();
    }

    /* --------------------------------------------------------- dashboard */

    public function test_the_dashboard_shows_only_the_blocks_the_person_may_see(): void
    {
        $this->person(['dashboard.overview.view']);
        $headers = $this->bearer();

        $data = $this->getJson('/api/v1/owner/dashboard', $headers)->assertOk()->json('data');

        $this->assertArrayNotHasKey('sales', $data);
        $this->assertArrayNotHasKey('kitchen', $data);
        $this->assertArrayHasKey('unread_alerts', $data);
    }

    public function test_the_dashboard_sales_match_the_bills(): void
    {
        $this->person($this->allRights());
        $headers = $this->bearer();

        $customer = Customer::create([
            'shop_id' => $this->shop()->id, 'code' => Customer::nextCode($this->shop()->id), 'name' => 'Walk-in',
            'mobile' => '9000000001', 'type' => 'retail', 'is_active' => true,
        ]);
        $this->makeBill($customer, 500, today());
        $this->makeBill($customer, 250, today());
        $this->makeBill($customer, 999, today(), Invoice::CANCELLED);
        $this->makeBill($customer, 100, today()->subDay());

        $sales = $this->getJson('/api/v1/owner/dashboard', $headers)->assertOk()->json('data.sales');

        $this->assertEqualsWithDelta(750.0, $sales['today'], 0.01);
        $this->assertSame(2, $sales['today_count']);
        $this->assertEqualsWithDelta(100.0, $sales['yesterday'], 0.01);
        $this->assertEqualsWithDelta(650.0, $sales['change_percent'], 0.1);
    }

    private function makeBill(Customer $customer, float $total, $day, string $status = Invoice::PAID): Invoice
    {
        static $n = 0;
        $n++;

        $invoice = new Invoice();
        $invoice->forceFill([
            'shop_id' => $this->shop()->id, 'customer_id' => $customer->id, 'number' => 'T/'.$n,
            'status' => $status, 'invoiced_at' => $day->copy()->setTime(13, 0), 'subtotal' => $total, 'grand_total' => $total,
        ])->saveQuietly();

        return $invoice;
    }

    public function test_sales_by_day_has_a_row_for_every_day_and_a_limit(): void
    {
        $this->person($this->allRights());
        $headers = $this->bearer();
        $customer = Customer::create([
            'shop_id' => $this->shop()->id, 'code' => Customer::nextCode($this->shop()->id), 'name' => 'Walk-in',
            'mobile' => '9000000002', 'type' => 'retail', 'is_active' => true,
        ]);
        $this->makeBill($customer, 400, today()->subDays(2));

        $data = $this->getJson('/api/v1/owner/sales?from='.today()->subDays(3)->toDateString().'&to='.today()->toDateString(), $headers)->assertOk()->json('data');

        $this->assertCount(4, $data['days']);
        $this->assertEqualsWithDelta(400.0, $data['total'], 0.01);
        $this->assertSame(1, $data['bills']);

        $this->getJson('/api/v1/owner/sales?from='.today()->subDays(200)->toDateString(), $headers)->assertStatus(422);
    }

    public function test_a_token_without_the_sales_ability_cannot_read_sales(): void
    {
        $this->person(['dashboard.overview.view']);
        $this->getJson('/api/v1/owner/sales', $this->bearer())->assertForbidden();
    }

    /* ------------------------------------------------------------ alerts */

    public function test_alerts_are_listed_and_dismissed_but_not_somebody_elses(): void
    {
        $owner = $this->person($this->allRights());
        $headers = $this->bearer();

        $mine = app(AlertService::class)->raise($this->shop(), Alert::LOW_STOCK, 'Paneer is low', 'k:1');
        $theirs = app(AlertService::class)->raise($this->shop(), Alert::LOW_STOCK, 'Private', 'k:2', user: $this->person([], 'else@app.test'));

        $list = $this->getJson('/api/v1/owner/alerts', $headers)->assertOk()->json('data');
        $ids = collect($list['items'])->pluck('id')->all();

        $this->assertContains($mine->id, $ids);
        $this->assertNotContains($theirs->id, $ids);

        $this->postJson('/api/v1/owner/alerts/'.$theirs->id.'/read', [], $headers)->assertNotFound();
        $this->assertNull($theirs->fresh()->read_at);

        $this->postJson('/api/v1/owner/alerts/'.$mine->id.'/read', [], $headers)->assertOk();
        $this->assertNotNull($mine->fresh()->read_at);
    }

    /* ------------------------------------------------------------- staff */

    public function test_the_staff_list_is_this_branchs_own_people(): void
    {
        $this->person($this->allRights());
        $this->person(['dashboard.overview.view'], 'cook@app.test', ['name' => 'Cook']);

        $headers = $this->bearer();
        $names = collect($this->getJson('/api/v1/owner/staff', $headers)->assertOk()->json('data'))->pluck('name')->all();

        $this->assertContains('Cook', $names);
        $this->assertContains('App Owner', $names);
    }

    /* ----------------------------------------------------------- devices */

    public function test_a_phone_registers_once_and_can_unregister_only_its_own(): void
    {
        $owner = $this->person($this->allRights());
        $headers = $this->bearer();
        $token = str_repeat('f', 40);

        $this->postJson('/api/v1/owner/devices', ['token' => $token, 'label' => 'Pixel'], $headers)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/owner/devices', ['token' => $token, 'label' => 'Pixel'], $headers)->assertOk();
        $this->assertSame(1, \App\Models\DeviceToken::query()->withoutGlobalScopes()->where('user_id', $owner->id)->count());

        // Somebody else's token cannot be removed by this person.
        $other = $this->person($this->allRights(), 'other@app.test');
        \App\Models\DeviceToken::query()->withoutGlobalScopes()->create([
            'shop_id' => $this->shop()->id, 'user_id' => $other->id, 'kind' => \App\Models\DeviceToken::FCM,
            'endpoint' => str_repeat('e', 40), 'endpoint_hash' => \App\Models\DeviceToken::hashFor(str_repeat('e', 40)),
        ]);
        $this->app['auth']->forgetGuards();
        $this->deleteJson('/api/v1/owner/devices', ['token' => str_repeat('e', 40)], $headers)->assertOk();
        $this->assertSame(1, \App\Models\DeviceToken::query()->withoutGlobalScopes()->where('user_id', $other->id)->count());
    }

    public function test_every_owner_route_needs_a_token(): void
    {
        foreach (['dashboard', 'sales', 'alerts', 'staff'] as $route) {
            $this->getJson('/api/v1/owner/'.$route)->assertUnauthorized();
        }
    }

    /* ---------------------------------------------------------- web push */

    public function test_a_phone_registers_for_web_push_under_the_owner_app_label(): void
    {
        $owner = $this->person($this->allRights());
        $headers = $this->bearer();
        $body = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/owner1', 'keys' => ['p256dh' => 'BPublicKeyPublicKey', 'auth' => 'authsecret']];

        $this->postJson('/api/v1/owner/devices/webpush', $body, $headers)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/owner/devices/webpush', $body, $headers)->assertOk();

        $row = \App\Models\DeviceToken::query()->withoutGlobalScopes()->where('user_id', $owner->id)->sole();
        $this->assertSame(\App\Models\DeviceToken::WEB_PUSH, $row->kind);
        $this->assertSame(\App\Models\DeviceToken::OWNER_APP_LABEL, $row->label);

        // An insecure endpoint is refused, and only the person's own row can be removed.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/owner/devices/webpush', ['endpoint' => 'http://insecure.test/x', 'keys' => ['p256dh' => 'a', 'auth' => 'b']], $headers)->assertStatus(422);

        $other = $this->person($this->allRights(), 'other2@app.test');
        \App\Models\DeviceToken::query()->withoutGlobalScopes()->create([
            'shop_id' => $this->shop()->id, 'user_id' => $other->id, 'kind' => \App\Models\DeviceToken::WEB_PUSH,
            'endpoint' => 'https://push.example.test/theirs', 'endpoint_hash' => \App\Models\DeviceToken::hashFor('https://push.example.test/theirs'), 'p256dh' => 'p', 'auth' => 'a',
        ]);
        $this->app['auth']->forgetGuards();
        $this->deleteJson('/api/v1/owner/devices/webpush', ['endpoint' => 'https://push.example.test/theirs'], $headers)->assertOk();
        $this->assertSame(1, \App\Models\DeviceToken::query()->withoutGlobalScopes()->where('user_id', $other->id)->count());

        $this->app['auth']->forgetGuards();
        $this->deleteJson('/api/v1/owner/devices/webpush', ['endpoint' => $body['endpoint']], $headers)->assertOk();
        $this->assertSame(0, \App\Models\DeviceToken::query()->withoutGlobalScopes()->where('user_id', $owner->id)->count());
    }

    public function test_an_alert_opens_the_app_on_a_phone_running_it_and_the_website_everywhere_else(): void
    {
        $owner = $this->person($this->allRights());
        $make = fn (string $endpoint, ?string $label) => \App\Models\DeviceToken::query()->withoutGlobalScopes()->create([
            'shop_id' => $this->shop()->id, 'user_id' => $owner->id, 'kind' => \App\Models\DeviceToken::WEB_PUSH,
            'endpoint' => $endpoint, 'endpoint_hash' => \App\Models\DeviceToken::hashFor($endpoint), 'p256dh' => 'p', 'auth' => 'a', 'label' => $label,
        ]);
        $make('https://push.example.test/app', \App\Models\DeviceToken::OWNER_APP_LABEL);
        $make('https://push.example.test/browser', 'Dashboard');

        $sent = [];
        $fake = new class($sent) extends \App\Services\PushService {
            public function __construct(public array &$sent) {}

            public function isEnabled(): bool { return true; }

            public function send(\Illuminate\Support\Collection $devices, string $title, string $body, ?string $url = null): int
            {
                foreach ($devices as $device) { $this->sent[$device->endpoint] = $url; }

                return $devices->count();
            }
        };

        $alert = app(AlertService::class)->raise($this->shop(), Alert::LOW_STOCK, 'Paneer is low', 'push:1');
        (new \App\Services\AlertPushService($fake, app(\App\Services\FcmService::class)))->push($alert->load('shop'));

        $this->assertStringEndsWith('/owner-app#alerts', $sent['https://push.example.test/app']);
        $this->assertStringNotContainsString('/owner-app', $sent['https://push.example.test/browser']);
    }

    public function test_the_app_page_offers_push_only_when_the_server_has_a_key(): void
    {
        config(['push.enabled' => false]);
        $this->get('/owner-app')->assertOk()->assertDontSee('data-push-key', false);

        config(['push.enabled' => true, 'push.vapid.public_key' => 'BPublicKeyForTest', 'push.vapid.private_key' => 'private']);
        $this->get('/owner-app')->assertOk()->assertSee('data-push-key="BPublicKeyForTest"', false);
    }
}
