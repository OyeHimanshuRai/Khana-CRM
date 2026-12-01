<?php

namespace Tests\Feature;

use App\Models\DeviceToken;
use App\Models\Shop;
use App\Models\User;
use App\Services\PushService;
use App\Support\CurrentShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * The staff app: its manifest, its offline page, its door (/app) and the Web Push
 * registration behind "Turn on notifications".
 */
class StaffAppTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://localhost');
        $this->seed();
        CurrentShop::forget();

        $this->shop = Shop::query()->orderBy('id')->firstOrFail();
    }

    private function staff(string $email, array $permissions): User
    {
        $user = User::create([
            'tenant_id' => $this->shop->tenant_id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email,
            'password' => 'staff-password-1', 'is_admin' => true,
        ]);
        $user->shops()->attach($this->shop->id, ['is_default' => true]);
        $user->givePermissionTo($permissions);
        $user->forceFill(['current_shop_id' => $this->shop->id, 'all_shops_view' => false])->save();
        CurrentShop::forget();

        return $user;
    }

    private function cook(): User
    {
        return $this->staff('cook@kumar.test', ['dashboard.overview.view', 'kitchen.tickets.view', 'kitchen.tickets.advance']);
    }

    private function device(User $user, string $endpoint = 'https://push.example.test/send/abc'): DeviceToken
    {
        return DeviceToken::query()->withoutGlobalScopes()->create([
            'shop_id' => $this->shop->id, 'user_id' => $user->id, 'kind' => DeviceToken::WEB_PUSH,
            'endpoint' => $endpoint, 'endpoint_hash' => DeviceToken::hashFor($endpoint), 'p256dh' => 'p', 'auth' => 'a',
        ]);
    }

    public function test_the_manifest_is_public_and_installable(): void
    {
        $response = $this->get('/app.webmanifest')->assertOk();

        $this->assertStringContainsString('manifest+json', (string) $response->headers->get('Content-Type'));
        $response->assertJsonPath('display', 'standalone')
            ->assertJsonPath('scope', '/')
            ->assertJsonPath('start_url', '/app?source=pwa');

        $sizes = collect($response->json('icons'))->pluck('sizes')->all();
        $this->assertContains('192x192', $sizes);
        $this->assertContains('512x512', $sizes);
        $this->assertContains('maskable', collect($response->json('icons'))->pluck('purpose')->all());
        $this->assertFileExists(public_path('assets/img/icon-192.png'));
        $this->assertFileExists(public_path('assets/img/icon-512.png'));
    }

    public function test_the_manifest_offers_only_the_shortcuts_a_person_may_open(): void
    {
        $names = collect($this->actingAs($this->cook())->get('/app.webmanifest')->assertOk()->json('shortcuts'))->pluck('name')->all();

        $this->assertSame(['Kitchen'], $names);
    }

    public function test_the_offline_page_is_a_plain_page(): void
    {
        $this->get('/offline')->assertOk()->assertSee('You are offline');
    }

    public function test_the_apps_door_sends_a_cook_to_the_kitchen(): void
    {
        $this->actingAs($this->cook())->get('/app')->assertRedirect(route('admin.kitchen.index'));
    }

    public function test_the_apps_door_needs_a_sign_in(): void
    {
        $this->get('/app')->assertRedirect();
    }

    public function test_the_layout_links_the_manifest(): void
    {
        $this->actingAs($this->cook())->get(route('admin.kitchen.index'))
            ->assertOk()
            ->assertSee('rel="manifest"', false)
            ->assertSee('app.webmanifest', false)
            ->assertSee('staff-app.js', false);
    }

    public function test_a_phone_registers_for_web_push(): void
    {
        $cook = $this->cook();

        $this->actingAs($cook)->postJson(route('admin.devices.webpush'), [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/xyz',
            'keys' => ['p256dh' => 'BPublicKeyPublicKey', 'auth' => 'authsecret'],
        ])->assertOk()->assertJsonPath('success', true);

        $row = DeviceToken::query()->withoutGlobalScopes()->where('user_id', $cook->id)->firstOrFail();
        $this->assertSame(DeviceToken::WEB_PUSH, $row->kind);
        $this->assertSame($this->shop->id, (int) $row->shop_id);

        // The same phone again is the same row.
        $this->actingAs($cook)->postJson(route('admin.devices.webpush'), [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/xyz',
            'keys' => ['p256dh' => 'BPublicKeyPublicKey', 'auth' => 'authsecret'],
        ])->assertOk();
        $this->assertSame(1, DeviceToken::query()->withoutGlobalScopes()->count());
    }

    public function test_an_insecure_or_incomplete_registration_is_refused(): void
    {
        $cook = $this->cook();

        $this->actingAs($cook)
            ->postJson(route('admin.devices.webpush'), ['endpoint' => 'http://insecure.test/x', 'keys' => ['p256dh' => 'a', 'auth' => 'b']])
            ->assertStatus(422);

        $this->actingAs($cook)
            ->postJson(route('admin.devices.webpush'), ['endpoint' => 'https://ok.test/x'])
            ->assertStatus(422);
    }

    public function test_turning_notifications_off_removes_only_your_own_phone(): void
    {
        $cook = $this->cook();
        $other = $this->staff('other@kumar.test', ['dashboard.overview.view', 'kitchen.tickets.view']);
        $this->device($cook, 'https://push.example.test/mine');
        $this->device($other, 'https://push.example.test/theirs');

        $this->actingAs($cook)->deleteJson(route('admin.devices.webpush.destroy'), ['endpoint' => 'https://push.example.test/theirs'])->assertOk();
        $this->assertSame(2, DeviceToken::query()->withoutGlobalScopes()->count());

        $this->actingAs($cook)->deleteJson(route('admin.devices.webpush.destroy'), ['endpoint' => 'https://push.example.test/mine'])->assertOk();
        $this->assertSame(1, DeviceToken::query()->withoutGlobalScopes()->count());
    }

    public function test_a_new_ticket_reaches_the_cooks_and_not_the_owner_twice(): void
    {
        $cook = $this->cook();
        $owner = $this->staff('owner@kumar.test', ['dashboard.overview.view', 'kitchen.tickets.view', 'sales.orders.view']);
        $muted = $this->staff('muted@kumar.test', ['dashboard.overview.view', 'kitchen.tickets.view']);
        $muted->forceFill(['notification_preferences' => ['types' => ['kitchen_ticket' => ['push' => false]]]])->save();

        $cookDevice = $this->device($cook, 'https://push.example.test/cook');
        $this->device($owner, 'https://push.example.test/owner');
        $this->device($muted, 'https://push.example.test/muted');

        $ids = app(PushService::class)->kitchenDevices($this->shop->id)->pluck('id')->all();

        $this->assertSame([$cookDevice->id], $ids);
    }

    public function test_the_service_worker_handles_push_and_the_offline_page(): void
    {
        $sw = file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString("addEventListener('push'", $sw);
        $this->assertStringContainsString("addEventListener('notificationclick'", $sw);
        $this->assertStringContainsString("'/offline'", $sw);
        // The guest menu's rule is unchanged: pages are never served from a cache.
        $this->assertStringContainsString('guest-assets-v1', $sw);
    }

    public function test_the_app_icon_is_the_logo_the_sidebar_shows(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        // A wide wordmark, as the Site Logo usually is.
        $image = imagecreatetruecolor(300, 100);
        imagefill($image, 0, 0, imagecolorallocate($image, 249, 115, 22));
        ob_start();
        imagepng($image);
        \Illuminate\Support\Facades\Storage::disk('public')->put('logos/site.png', (string) ob_get_clean());
        \App\Models\Setting::put(['site_logo' => 'logos/site.png']);
        \App\Models\Setting::flush();

        $png = $this->get('/app-icon/512.png')->assertOk()->assertHeader('Content-Type', 'image/png')->getContent();
        [$w, $h] = getimagesizefromstring($png);
        $this->assertSame([512, 512], [$w, $h]);

        // The centre carries the logo (orange), the corners are the white tile.
        $icon = imagecreatefromstring($png);
        $this->assertSame(0xFFFFFF, imagecolorat($icon, 2, 2) & 0xFFFFFF);
        $this->assertSame(0xF97316, imagecolorat($icon, 256, 256) & 0xFFFFFF);

        // The manifest points at it, and only sizes that exist are served.
        $this->get('/app.webmanifest')->assertJsonPath('icons.0.src', route('staff.icon', 192));
        $this->get('/app-icon/100.png')->assertNotFound();
    }

    public function test_with_no_logo_the_static_icon_is_sent(): void
    {
        $this->get('/app-icon/192.png')->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_the_site_vouches_for_the_android_apps(): void
    {
        $response = $this->get('/.well-known/assetlinks.json')->assertOk();

        $links = $response->json();
        $this->assertSame(['tech.restroone.staff', 'tech.restroone.owner', 'tech.restroone.jaipur'], collect($links)->pluck('target.package_name')->all());
        $this->assertSame('android_app', $links[0]['target']['namespace']);
        $this->assertSame(['delegate_permission/common.handle_all_urls'], $links[0]['relation']);
        $this->assertNotEmpty($links[0]['target']['sha256_cert_fingerprints']);
        $this->assertMatchesRegularExpression('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/', $links[0]['target']['sha256_cert_fingerprints'][0]);
    }
}
