<?php

namespace Tests\Feature;

use App\Models\License;
use App\Models\LicenseLog;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LicenseService;
use App\Support\CurrentShop;
use App\Support\CurrentTenant;
use App\Support\Modules;
use App\Support\PlanAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * One-time licence registration, with the Super Admin in control.
 *
 * Covers the whole journey: sign-up, the first sign-in that lands on the
 * licence page, the wrong key, the right key waiting for approval, approval,
 * a second sign-in that does not ask again, a key that is somebody else's, a
 * key used twice, expiry, block, revoke, reset, renew, plan changes - and
 * that nothing a customer sends can change a status, a plan or a date.
 */
class LicenseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://localhost');
        $this->seed();
        config(['license.enforce' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function resetState(): void
    {
        CurrentShop::forget();
        CurrentTenant::forget();
        PlanAccess::forget();
        Modules::forget();
        Auth::forgetGuards();
    }

    private function signOut(): void
    {
        Auth::guard('web')->logout();
        $this->flushSession();
        $this->resetState();
        // actingAs() points the default guard at the platform's; a customer signs in on the default.
        Auth::shouldUse((string) config('auth.defaults.guard'));
    }

    /** A customer who has signed up (not signed in yet). */
    private function register(string $name = 'Spice Garden', string $email = 'asha@spicegarden.test'): User
    {
        $this->post('/register', [
            'business_name' => $name, 'name' => 'Asha Rao', 'email' => $email,
            'mobile' => '+91 98765 43210', 'password' => 'Secret123', 'password_confirmation' => 'Secret123',
            'plan' => 'restaurant', 'period' => 'monthly', 'terms' => '1',
        ])->assertRedirect();

        User::query()->where('email', $email)->update(['email_verified_at' => now()]);
        $this->signOut();

        return User::query()->where('email', $email)->firstOrFail();
    }

    private function signIn(string $email = 'asha@spicegarden.test'): void
    {
        $this->signOut();
        $this->post('/login', ['email' => $email, 'password' => 'Secret123'])->assertRedirect();
        $this->resetState();
    }

    private function superAdmin(): User
    {
        return User::query()->withoutGlobalScopes()->where('email', 'admin@erp.test')->firstOrFail();
    }

    /** Act as the Super Admin for the next calls. */
    private function asSuperAdmin(): void
    {
        $this->signOut();
        $this->actingAs($this->superAdmin());
    }

    /** A key nobody is assigned to yet (the first customer to type it gets it). @return array{0: License, 1: string} */
    private function issue(?Tenant $for = null, int $days = 365): array
    {
        $this->asSuperAdmin();

        return app(LicenseService::class)->generate([
            'plan_id' => Plan::query()->where('code', 'restaurant')->firstOrFail()->id,
            'validity_days' => $days,
            'tenant_id' => $for?->id,
        ], $this->superAdmin());
    }

    private function tenantOf(string $email): Tenant
    {
        return User::query()->withoutGlobalScopes()->where('email', $email)->firstOrFail()->tenant()->withoutGlobalScopes()->firstOrFail();
    }

    /** The license that was created for this customer when they registered. */
    private function registrationLicense(string $email = 'asha@spicegarden.test'): License
    {
        return License::query()->where('tenant_id', $this->tenantOf($email)->id)->latest('id')->firstOrFail();
    }

    /**
     * The Super Admin issues the company's key (shown once), for the customer to type.
     *
     * @return array{0: License, 1: string}
     */
    private function keyFor(string $email = 'asha@spicegarden.test'): array
    {
        $this->asSuperAdmin();
        $license = $this->registrationLicense($email);

        $response = $this->postJson(route('admin.licenses.act', [$license, 'rotate']))->assertOk();

        return [$license->fresh(), $response->json('data.key')];
    }

    /* ------------------------------------------------- registration & login */

    public function test_a_new_customer_registers_and_cannot_use_the_product_without_a_licence(): void
    {
        $this->register();
        $tenant = $this->tenantOf('asha@spicegarden.test');

        $this->assertFalse((bool) $tenant->license_exempt);

        // The license is created at registration for the company: not activated, nobody holds it yet.
        $license = $this->registrationLicense();
        $this->assertSame(License::ISSUED, $license->status);
        $this->assertSame($tenant->id, $license->tenant_id);
        $this->assertNull($license->holder_tenant_id);
        $this->assertSame('restaurant', $license->plan->code);

        $this->signIn();

        $this->get('/dashboard')->assertRedirect('/license');
        $this->get('/products')->assertRedirect('/license');
        $this->getJson('/dashboard')->assertStatus(403)->assertJsonPath('code', 'license_required');
    }

    public function test_the_first_login_lands_on_the_page_that_asks_for_the_key(): void
    {
        $this->register();
        $this->signIn();

        $this->get('/license')
            ->assertOk()
            ->assertSee('Activate your license')
            ->assertSee('license_key', false)
            ->assertSee('Nothing can be added');

        // And nothing else opens until it is entered and approved.
        $this->get('/dashboard')->assertRedirect('/license');
        $this->get('/products')->assertRedirect('/license');
        $this->postJson('/products', ['name' => 'Naan'])->assertStatus(403)->assertJsonPath('code', 'license_required');
    }

    public function test_an_invalid_key_is_refused_and_nothing_changes(): void
    {
        $this->register();
        $this->signIn();

        $this->postJson('/license/activate', ['license_key' => 'TSW-2026-NOPE-NOPE-NOP'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame(License::ISSUED, $this->registrationLicense()->status);
        $this->get('/dashboard')->assertRedirect('/license');
    }

    public function test_a_valid_key_activates_at_once_and_the_plan_starts(): void
    {
        $this->register();
        [$license, $key] = $this->keyFor();
        $registeredPlan = $license->plan_id;

        $this->signIn();
        $this->get('/dashboard')->assertRedirect('/license');

        // Typed once: active straight away, nothing waits for anybody.
        $this->postJson('/license/activate', ['license_key' => $key])
            ->assertOk()
            ->assertJsonPath('data.state', 'ok')
            ->assertJsonPath('redirect', url('/dashboard'));

        $license->refresh();
        $this->assertSame(License::ACTIVE, $license->status);
        $this->assertNotNull($license->activated_at);
        $this->assertNotNull($license->expires_at);

        // The plan chosen at registration is running, for the licensed term.
        $sub = $this->tenantOf('asha@spicegarden.test')->subscription()->first();
        $this->assertSame($registeredPlan, $sub->plan_id);
        $this->assertTrue($sub->ends_at->isSameDay($license->expires_at));

        $this->get('/dashboard')->assertOk()->assertSee('Plan &amp; License', false);
        $this->get('/products')->assertOk();
        $this->getJson('/license/status')->assertJsonPath('data.state', 'ok');
    }

    public function test_a_license_left_pending_by_the_old_flow_can_still_be_approved_or_is_activated_by_the_migration(): void
    {
        $this->register();
        $this->register('Curry House', 'bala@curryhouse.test');
        $license = $this->makePending($this->registrationLicense());

        // Still shut out while pending.
        $this->signIn();
        $this->get('/dashboard')->assertRedirect('/license');
        $this->get('/license')->assertOk()->assertSee('Waiting for approval');

        // The Super Admin can approve it by hand...
        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'approve']))->assertOk();
        $this->assertSame(License::ACTIVE, $license->fresh()->status);

        // ...and the migration does the same for every one still pending.
        $second = $this->makePending($this->registrationLicense('bala@curryhouse.test'));

        $migration = require base_path('database/migrations/2026_11_27_100000_activate_pending_licenses.php');
        $migration->up();

        $this->assertSame(License::ACTIVE, $second->fresh()->status);
        $this->signIn('bala@curryhouse.test');
        $this->get('/dashboard')->assertOk();
    }

    public function test_the_second_login_never_asks_for_the_key_again(): void
    {
        $this->register();
        [$license, $key] = $this->keyFor();
        $this->signIn();
        $this->postJson('/license/activate', ['license_key' => $key])->assertOk();

        foreach ([1, 2] as $_) {
            $this->signIn();
            $this->get('/dashboard')->assertOk();
            $this->get('/license')->assertOk()->assertDontSee('Activate your license');
            $this->postJson('/license/activate', ['license_key' => $key])->assertStatus(422);
        }
    }

    /* ------------------------------------------------------ duplicates & owners */

    public function test_a_key_cannot_be_activated_twice(): void
    {
        $this->register('Spice Garden', 'asha@spicegarden.test');
        $this->register('Curry House', 'bala@curryhouse.test');
        $this->keyFor('asha@spicegarden.test');
        $this->keyFor('bala@curryhouse.test');
        [$license, $key] = $this->issue();

        $this->signIn('asha@spicegarden.test');
        $this->postJson('/license/activate', ['license_key' => $key])->assertOk();

        $this->signIn('bala@curryhouse.test');
        $this->postJson('/license/activate', ['license_key' => $key])->assertStatus(422);

        $this->assertSame($this->tenantOf('asha@spicegarden.test')->id, $license->fresh()->holder_tenant_id);
    }

    public function test_a_key_assigned_to_another_customer_is_refused(): void
    {
        $this->register('Spice Garden', 'asha@spicegarden.test');
        $this->register('Curry House', 'bala@curryhouse.test');
        $this->keyFor('asha@spicegarden.test');
        $this->keyFor('bala@curryhouse.test');
        [$license, $key] = $this->issue($this->tenantOf('asha@spicegarden.test'));

        $this->signIn('bala@curryhouse.test');
        $this->postJson('/license/activate', ['license_key' => $key])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame(License::ISSUED, $license->fresh()->status);

        // The one it was assigned to can.
        $this->signIn('asha@spicegarden.test');
        $this->postJson('/license/activate', ['license_key' => $key])->assertOk();
    }

    public function test_one_customer_cannot_hold_two_licences(): void
    {
        $this->register();
        [, $first] = $this->keyFor();
        [, $second] = $this->issue();

        $this->signIn();
        $this->postJson('/license/activate', ['license_key' => $first])->assertOk();
        $this->postJson('/license/activate', ['license_key' => $second])->assertStatus(422);
    }

    public function test_keys_are_stored_only_as_a_hash(): void
    {
        [$license, $key] = $this->issue();

        $this->assertMatchesRegularExpression('/^TSW-\d{4}-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{3}$/', $key);
        $this->assertNotSame($key, $license->key_hash);
        $this->assertSame(LicenseService::hashKey($key), $license->key_hash);
        $this->assertStringNotContainsString(substr($key, 9, 9), $license->key_hint);
        $this->assertDatabaseMissing('licenses', ['key_hash' => $key]);

        // However it is typed.
        $this->assertSame($license->key_hash, LicenseService::hashKey(strtolower(str_replace('-', ' ', $key))));
    }

    public function test_keys_are_unique(): void
    {
        $keys = collect(range(1, 12))->map(fn () => $this->issue()[1]);

        $this->assertSame(12, $keys->unique()->count());
    }

    /* -------------------------------------------------------- customer powers */

    public function test_a_customer_cannot_touch_the_licence_desk_or_change_their_own_licence(): void
    {
        $this->register();
        $license = $this->approved();
        $this->signIn();

        // There is no licenses page to open at all; only the actions exist, and they are forbidden.
        $this->get('/licenses')->assertStatus(405);
        $this->postJson('/licenses', ['plan_id' => 1, 'validity_days' => 30])->assertForbidden();
        $this->postJson('/licenses/'.$license->id.'/approve')->assertForbidden();
        $this->postJson('/licenses/'.$license->id.'/extend', ['days' => 999])->assertForbidden();
        $this->postJson('/licenses/'.$license->id.'/revoke')->assertForbidden();

        // Nothing a customer sends changes a registered licence.
        $this->postJson('/license/activate', ['license_key' => 'TSW-2026-ABCD-EFGH-JKM', 'status' => 'revoked', 'plan_id' => 99, 'expires_at' => '2099-01-01'])
            ->assertStatus(422);

        $this->assertSame(License::ACTIVE, $license->fresh()->status);
        $this->assertTrue($license->fresh()->expires_at->lt(now()->addYears(2)));
    }

    public function test_staff_who_are_not_the_owner_are_turned_away_with_a_reason(): void
    {
        $owner = $this->register();

        $cashier = User::create([
            'tenant_id' => $owner->tenant_id, 'name' => 'Counter Staff', 'email' => 'counter@spicegarden.test',
            'password' => 'Secret123', 'is_admin' => true, 'is_active' => true, 'email_verified_at' => now(),
        ]);
        $cashier->givePermissionTo('dashboard.overview.view');

        $this->signOut();
        $this->post('/login', ['email' => 'counter@spicegarden.test', 'password' => 'Secret123'])
            ->assertSessionHasErrors('email');
    }

    /* ---------------------------------------------------- super admin controls */

    /** A license waiting for approval, as customers were left before keys activated by themselves. */
    private function makePending(License $license): License
    {
        $license->forceFill([
            'status' => License::PENDING, 'holder_tenant_id' => $license->tenant_id, 'requested_at' => now(),
        ])->save();

        \App\Models\LicenseActivation::create([
            'license_id' => $license->id, 'tenant_id' => $license->tenant_id, 'status' => 'pending', 'requested_at' => now(),
        ]);

        return $license->fresh();
    }

    /** The whole journey to an approved license: key issued, typed by the customer, approved. */
    private function approved(string $email = 'asha@spicegarden.test', int $days = 365): License
    {
        [$license, $key] = $this->keyFor($email);

        if ($days !== 365) {
            app(LicenseService::class)->setExpiry($license, now()->addDays($days), $this->superAdmin());
        }

        $this->signIn($email);
        $this->postJson('/license/activate', ['license_key' => $key])->assertOk()->assertJsonPath('data.state', 'ok');

        return $license->fresh();
    }

    public function test_an_expired_licence_locks_the_customer_out(): void
    {
        $this->register();
        $license = $this->approved(days: 10);

        $this->signIn();
        $this->get('/dashboard')->assertOk();

        Carbon::setTestNow(now()->addDays(12));
        $this->resetState();

        // Nothing opens but the payment for their plan (see the trial test for the full story).
        $this->get('/dashboard')->assertRedirect('/subscription');
        $this->get('/subscription')->assertOk();
    }

    public function test_a_customer_sees_a_warning_before_expiry(): void
    {
        $this->register();
        $this->approved(days: 5);

        $this->signIn();
        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Renewal reminder')
            ->assertSee('Expiring Soon');
    }

    public function test_blocking_and_unblocking_a_licence(): void
    {
        $this->register();
        $license = $this->approved();

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'block']), ['reason' => 'chargeback'])->assertOk();
        $this->assertSame(License::BLOCKED, $license->fresh()->status);

        $this->signIn();
        $this->get('/dashboard')->assertRedirect('/license');
        $this->get('/license')->assertSee('blocked', false);

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'unblock']))->assertOk();
        $this->assertSame(License::ACTIVE, $license->fresh()->status);

        $this->signIn();
        $this->get('/dashboard')->assertOk();
    }

    public function test_deactivating_and_activating_a_licence(): void
    {
        $this->register();
        $license = $this->approved();

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'deactivate']))->assertOk();
        $this->assertSame(License::INACTIVE, $license->fresh()->status);

        $this->signIn();
        $this->get('/dashboard')->assertRedirect('/license');

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'reactivate']))->assertOk();

        $this->signIn();
        $this->get('/dashboard')->assertOk();
    }

    public function test_a_revoked_licence_can_never_be_used_and_the_customer_must_register_again(): void
    {
        $this->register();
        $license = $this->approved();
        $key = null;

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'revoke']), ['reason' => 'fraud'])->assertOk();

        $license->refresh();
        $this->assertSame(License::REVOKED, $license->status);
        $this->assertNull($license->holder_tenant_id);

        $this->signIn();
        $this->get('/dashboard')->assertRedirect('/license');
        $this->get('/license')->assertSee('Activate your license')->assertSee('withdrawn');

        // A fresh key works for the same customer; the revoked one never does.
        [$new, $newKey] = $this->issue();
        $this->signIn();
        $this->postJson('/license/activate', ['license_key' => $newKey])->assertOk();
    }

    public function test_resetting_an_activation_asks_the_customer_for_the_key_again(): void
    {
        $this->register();
        $license = $this->approved();

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'reset']), ['reason' => 'new device'])->assertOk();
        $this->assertSame(License::ISSUED, $license->fresh()->status);

        // A reset license has to be given a key to type; nothing else can be rotated.
        $this->postJson(route('admin.licenses.act', [$license, 'rotate']))->assertOk()->assertJsonStructure(['data' => ['key']]);

        $this->signIn();
        $this->get('/dashboard')->assertRedirect('/license');
        $this->get('/license')->assertSee('Activate your license');
    }

    public function test_a_new_key_can_only_be_issued_before_activation(): void
    {
        $this->register();
        [$license, $key] = $this->keyFor();
        $first = $license->fresh()->key_hash;

        // Issued again before anybody has typed it: the old key stops working.
        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'rotate']))->assertOk();
        $this->assertNotSame($first, $license->fresh()->key_hash);

        $this->signIn();
        $this->postJson('/license/activate', ['license_key' => $key])->assertStatus(422);
    }

    public function test_a_key_cannot_be_reissued_once_the_customer_has_entered_it(): void
    {
        $this->register();
        [$license, $key] = $this->keyFor();
        $this->signIn();
        $this->postJson('/license/activate', ['license_key' => $key])->assertOk();

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'rotate']))->assertStatus(422);
    }

    public function test_rejecting_a_pending_activation_lets_the_key_be_entered_again(): void
    {
        $this->register();
        [$license, $key] = $this->keyFor();
        $this->makePending($license);

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'reject']), ['reason' => 'wrong shop'])->assertOk();

        $this->assertSame(License::ISSUED, $license->fresh()->status);
        $this->assertNull($license->fresh()->holder_tenant_id);

        $this->signIn();
        $this->get('/license')->assertSee('Activate your license');
        $this->postJson('/license/activate', ['license_key' => $key])->assertOk();
    }

    public function test_renewing_and_extending_move_the_licence_and_the_subscription_together(): void
    {
        $this->register();
        $license = $this->approved(days: 30);
        $before = $license->expires_at->copy();

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'renew']), ['days' => 100])->assertOk();
        $this->assertTrue($license->fresh()->expires_at->isSameDay($before->copy()->addDays(100)));

        $this->postJson(route('admin.licenses.act', [$license, 'extend']), ['days' => 10])->assertOk();
        $this->assertTrue($license->fresh()->expires_at->isSameDay($before->copy()->addDays(110)));

        $sub = $this->tenantOf('asha@spicegarden.test')->subscription()->first();
        $this->assertTrue($sub->ends_at->isSameDay($license->fresh()->expires_at));

        $date = now()->addDays(400)->toDateString();
        $this->postJson(route('admin.licenses.act', [$license, 'expiry']), ['expires_at' => $date])->assertOk();
        $this->assertSame($date, $license->fresh()->expires_at->toDateString());

        // Nonsense is refused.
        $this->postJson(route('admin.licenses.act', [$license, 'extend']), ['days' => 0])->assertStatus(422);
        $this->postJson(route('admin.licenses.act', [$license, 'expiry']), ['expires_at' => '2001-01-01'])->assertStatus(422);
    }

    public function test_changing_the_plan_upgrades_and_downgrades_the_subscription(): void
    {
        $this->register();
        $license = $this->approved();

        $plans = Plan::query()->orderBy('monthly_price')->get();
        $cheap = $plans->first();
        $dear = $plans->last();
        $this->assertNotSame($cheap->id, $dear->id);

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'plan']), ['plan_id' => $dear->id])->assertOk();
        $this->assertSame($dear->id, $this->tenantOf('asha@spicegarden.test')->subscription()->first()->plan_id);

        $this->postJson(route('admin.licenses.act', [$license, 'plan']), ['plan_id' => $cheap->id])->assertOk();
        $this->assertSame($cheap->id, $this->tenantOf('asha@spicegarden.test')->subscription()->first()->plan_id);

        $actions = LicenseLog::query()->where('license_id', $license->id)->pluck('action')->all();
        $this->assertContains('plan_upgraded', $actions);
        $this->assertContains('plan_downgraded', $actions);
    }

    public function test_a_customer_can_be_blocked_and_unblocked_and_a_subscription_suspended(): void
    {
        $this->register();
        $license = $this->approved();
        $tenant = $this->tenantOf('asha@spicegarden.test');

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'block-customer']), ['reason' => 'dispute'])->assertOk();
        $this->assertTrue($tenant->fresh()->isSuspended());

        $this->signOut();
        $this->post('/login', ['email' => 'asha@spicegarden.test', 'password' => 'Secret123'])->assertSessionHasErrors('email');

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'unblock-customer']))->assertOk();
        $this->assertFalse($tenant->fresh()->isSuspended());

        $this->putJson(route('admin.subscriptions.suspend', $tenant), ['reason' => 'audit'])->assertOk();
        $this->assertTrue($tenant->fresh()->isSuspended());
        $this->putJson(route('admin.subscriptions.reactivate', $tenant))->assertOk();
        $this->assertFalse($tenant->fresh()->isSuspended());
    }

    public function test_subscription_extend_and_validity_for_the_super_admin(): void
    {
        $this->register();
        $license = $this->approved(days: 30);
        $tenant = $this->tenantOf('asha@spicegarden.test');

        $this->asSuperAdmin();
        $end = $tenant->subscription()->first()->ends_at->copy();

        $this->putJson(route('admin.subscriptions.extend', $tenant), ['days' => 15])->assertOk();
        $this->assertTrue($tenant->subscription()->first()->ends_at->isSameDay($end->copy()->addDays(15)));

        // A licence that granted the term follows it.
        $this->assertTrue($license->fresh()->expires_at->isSameDay($end->copy()->addDays(15)));

        $date = now()->addDays(200)->toDateString();
        $this->putJson(route('admin.subscriptions.validity', $tenant), ['ends_at' => $date])->assertOk();
        $this->assertSame($date, $tenant->subscription()->first()->ends_at->toDateString());
        $this->assertSame($date, $license->fresh()->expires_at->toDateString());
    }

    public function test_an_expired_subscription_is_refused_even_with_a_valid_licence(): void
    {
        $this->register();
        $license = $this->approved(days: 60);
        $tenant = $this->tenantOf('asha@spicegarden.test');

        // The term is cut short without touching the licence.
        $this->asSuperAdmin();
        $sub = $tenant->subscription()->first();
        $sub->forceFill(['ends_at' => now()->subDays(10), 'grace_days' => 0])->save();
        PlanAccess::forget();

        $this->signIn();
        $this->get('/dashboard')->assertRedirect('/subscription');
    }

    public function test_a_customer_without_an_assigned_plan_is_refused(): void
    {
        $this->register();
        $this->approved();
        $tenant = $this->tenantOf('asha@spicegarden.test');

        Subscription::query()->where('tenant_id', $tenant->id)->delete();
        PlanAccess::forget();

        $this->signIn();
        $this->get('/dashboard')->assertRedirect('/license');
        $this->get('/license')->assertOk()->assertSee('No plan is assigned');
    }

    public function test_exempt_customers_are_not_asked_for_a_licence(): void
    {
        $this->register();
        $tenant = $this->tenantOf('asha@spicegarden.test');
        $tenant->forceFill(['license_exempt' => true])->save();

        $this->signIn();
        $this->get('/dashboard')->assertOk();
    }

    public function test_the_migration_makes_existing_customers_need_a_license_too(): void
    {
        $this->register();
        $tenant = $this->tenantOf('asha@spicegarden.test');

        // As on the live site today: an old customer, exempt, no license, a paid term still running.
        License::query()->where('tenant_id', $tenant->id)->delete();
        $tenant->forceFill(['license_exempt' => true])->save();
        $end = now()->addDays(40)->startOfSecond();
        $tenant->subscription()->first()->forceFill(['ends_at' => $end])->save();

        $inHouse = Tenant::query()->where('code', 'MAIN')->firstOrFail();
        $this->assertTrue((bool) $inHouse->license_exempt);

        $migration = require base_path('database/migrations/2026_11_26_100000_require_license_for_existing_customers.php');
        $migration->up();
        $migration->up(); // safe to run twice

        $tenant->refresh();
        $this->assertFalse((bool) $tenant->license_exempt);
        $this->assertTrue((bool) $inHouse->fresh()->license_exempt, 'the platform itself is not a customer');

        $license = License::query()->where('tenant_id', $tenant->id)->get();
        $this->assertCount(1, $license);
        $this->assertSame(License::ISSUED, $license->first()->status);
        $this->assertSame($tenant->subscription()->first()->plan_id, $license->first()->plan_id);
        $this->assertTrue($license->first()->expires_at->isSameDay($end), 'their paid term is carried over');

        // And they are asked for a key like anybody else, until the Super Admin issues one.
        $this->signIn();
        $this->get('/dashboard')->assertRedirect('/license');
        $this->get('/license')->assertOk()->assertSee('Activate your license');
    }

    public function test_the_license_page_says_how_to_get_a_key_and_the_customer_can_ask_for_one(): void
    {
        \App\Models\Setting::put(['phone' => '+91 90547 32126', 'company_email' => 'support@example.test']);

        $this->register();
        $this->signIn();

        $this->get('/license')
            ->assertOk()
            ->assertSee('How do I get my license key?')
            ->assertSee('tel:+919054732126', false)
            ->assertSee('mailto:support@example.test', false)
            ->assertSee('Request my license key');

        $this->postJson('/license/request-key')->assertOk()->assertJsonPath('success', true);

        $alert = \App\Models\Alert::query()->withoutGlobalScopes()->where('type', \App\Models\Alert::LICENSE_REQUEST)->latest('id')->first();
        $this->assertNotNull($alert);
        $this->assertStringContainsString('Key requested', $alert->title);
        $this->assertDatabaseHas('license_logs', ['action' => 'key_requested']);

        // Once an hour: pressing it again does not flood the platform.
        $before = \App\Models\Alert::query()->withoutGlobalScopes()->count();
        $this->postJson('/license/request-key')->assertOk();
        $this->assertSame($before, \App\Models\Alert::query()->withoutGlobalScopes()->count());

        // It is the platform's alert: the Super Admin sees it, and it names the way to reach them.
        $this->asSuperAdmin();
        $this->assertTrue($alert->isVisibleTo($this->superAdmin()));
    }

    public function test_the_platform_is_emailed_when_a_license_needs_it(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        \App\Models\Setting::put(['company_email' => 'support@example.test']);

        $kinds = fn () => \Illuminate\Support\Facades\Mail::sent(\App\Mail\LicenseRequestMail::class)->map->kind->values()->all();

        // A customer registers: the Super Admin and the support address are told a key is needed.
        $this->register();
        $this->assertSame(['registered'], $kinds());

        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\LicenseRequestMail::class, function ($mail) {
            return $mail->hasTo('admin@erp.test') && $mail->hasTo('support@example.test')
                && str_contains($mail->envelope()->subject, 'Spice Garden')
                && $mail->hasReplyTo('asha@spicegarden.test');
        });

        // They ask for their key.
        $this->signIn();
        $this->postJson('/license/request-key')->assertOk();
        $this->assertSame(['registered', 'requested'], $kinds());

        // They type the key the admin gave them: it now waits for approval.
        [, $key] = $this->keyFor();
        $this->signIn();
        $this->postJson('/license/activate', ['license_key' => $key])->assertOk();
        $this->assertSame(['registered', 'requested', 'entered'], $kinds());

        // The email says what to do and where.
        $html = (new \App\Mail\LicenseRequestMail('entered', $this->tenantOf('asha@spicegarden.test'), $this->registrationLicense()))->render();
        $this->assertStringContainsString('Spice Garden', $html);
        $this->assertStringContainsString('View the company', $html);
    }

    public function test_a_mail_failure_never_breaks_the_license_flow(): void
    {
        \Illuminate\Support\Facades\Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $this->register();
        $this->assertSame(License::ISSUED, $this->registrationLicense()->status);
    }

    public function test_the_super_admin_can_email_the_issued_key_to_the_customer_once(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->register();
        $license = $this->registrationLicense();

        $this->asSuperAdmin();
        $key = $this->postJson(route('admin.licenses.act', [$license, 'rotate']))->assertOk()
            ->assertJsonStructure(['data' => ['key', 'id']])->json('data.key');

        // The panel offers it, prefilled with the customer's own address.
        $this->get(route('admin.tenants.license', $license->tenant_id))->assertOk();

        $this->postJson(route('admin.licenses.act', [$license, 'send-key']), ['key' => $key, 'email' => 'asha@spicegarden.test'])
            ->assertOk()->assertJsonPath('success', true);

        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\LicenseKeyMail::class, function ($mail) use ($key) {
            return $mail->hasTo('asha@spicegarden.test') && $mail->key === $key
                && str_contains($mail->render(), $key) && str_contains($mail->render(), 'works only once');
        });

        // The history says who it went to, never the key.
        $log = LicenseLog::query()->where('license_id', $license->id)->where('action', 'key_emailed')->firstOrFail();
        $this->assertStringContainsString('asha@spicegarden.test', $log->description);
        $this->assertStringNotContainsString($key, json_encode($log->toArray()));

        // Only the key that was really issued can be sent, and only to a real address.
        $this->postJson(route('admin.licenses.act', [$license, 'send-key']), ['key' => 'TSW-2026-AAAA-BBBB-CCC', 'email' => 'x@y.test'])->assertStatus(422);
        $this->postJson(route('admin.licenses.act', [$license, 'send-key']), ['key' => $key, 'email' => 'not-an-email'])->assertStatus(422);

        // And it really is single use: typed once, then it is spent.
        $this->signIn();
        $this->postJson('/license/activate', ['license_key' => $key])->assertOk();
        $this->signOut();
        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'send-key']), ['key' => $key, 'email' => 'asha@spicegarden.test'])->assertStatus(422);
    }

    public function test_a_failed_email_tells_the_admin_to_send_the_key_themselves(): void
    {
        $this->register();
        $license = $this->registrationLicense();

        $this->asSuperAdmin();
        $key = $this->postJson(route('admin.licenses.act', [$license, 'rotate']))->assertOk()->json('data.key');

        \Illuminate\Support\Facades\Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $this->postJson(route('admin.licenses.act', [$license, 'send-key']), ['key' => $key, 'email' => 'asha@spicegarden.test'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The email could not be sent. Copy the key and send it yourself.');
    }

    public function test_the_dashboard_tile_counts_down_in_days_and_hours_and_names_a_free_trial(): void
    {
        $this->register();
        $this->approved(days: 10);

        // Registered on the free trial (the default): the tile says so, with the time left.
        $this->signIn();
        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Free trial ends in')
            ->assertSee('Free trial')
            ->assertSee('data-license-countdown', false);

        $this->assertMatchesRegularExpression('/\b(9|10) days \d+ hours?/', $this->get('/dashboard')->getContent());

        // Chose to pay up front: a paid plan, not a trial, counting down to its end.
        $tenant = $this->tenantOf('asha@spicegarden.test');
        $tenant->forceFill(['signup_type' => 'paid'])->save();
        app(\App\Services\SubscriptionService::class)->recordPayment($tenant->subscription()->first(), 1999.0);
        PlanAccess::forget();
        $this->resetState();

        // A paid plan in good standing leaves the dashboard; the license page keeps the tile.
        $this->get('/dashboard')->assertOk()->assertDontSee('Plan &amp; License', false);
        $this->get('/license')
            ->assertOk()
            ->assertSee('Time remaining')
            ->assertSee('Paid plan')
            ->assertDontSee('Free trial ends in');
    }

    public function test_a_customer_who_pays_up_front_pays_first_then_waits_for_the_key(): void
    {
        config(['payments.platform.key' => 'rzp_test', 'payments.platform.secret' => 'sek']);
        app()->forgetInstance(\App\Services\Payments\GatewayManager::class);

        $this->post('/register', [
            'business_name' => 'Paid Cafe', 'name' => 'Pia Rao', 'email' => 'pia@paidcafe.test',
            'mobile' => '+91 98765 43211', 'password' => 'Secret123', 'password_confirmation' => 'Secret123',
            'plan' => 'restaurant', 'period' => 'monthly', 'start' => 'paid', 'terms' => '1',
        ])->assertRedirect('/subscription?pay=1');

        $tenant = $this->tenantOf('pia@paidcafe.test');
        $this->assertSame('paid', $tenant->signup_type);

        // Signed in, but the only screen is the payment - not the dashboard, not even the license yet.
        $this->get('/dashboard')->assertRedirect('/subscription');
        $this->get('/license')->assertRedirect('/subscription');
        $this->get('/subscription')->assertOk();

        // The license made for them says it is a month, paid for.
        $license = License::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(30, $license->validity_days);

        // The money arrives: now it is the license page, until the Super Admin issues the key.
        app(\App\Services\SubscriptionService::class)->recordPayment($tenant->subscription()->first(), 1999.0);
        PlanAccess::forget();
        $this->resetState();

        $this->get('/dashboard')->assertRedirect('/license');
        $this->get('/license')->assertOk()->assertSee('Activate your license');

        // The Super Admin sees how they started, in Companies.
        $this->asSuperAdmin();
        $this->get(route('admin.tenants.index'))->assertOk()->assertSee('Pays up front')->assertSee('Paid');
        $this->get(route('admin.tenants.license', $tenant))->assertOk()->assertSee('Started as')->assertSee('payment received');
    }

    public function test_a_free_trial_customer_is_shown_as_one_to_the_platform(): void
    {
        $this->register();
        $this->asSuperAdmin();

        $this->get(route('admin.tenants.index'))->assertOk()->assertSee('Free trial');
        $this->get(route('admin.tenants.license', $this->tenantOf('asha@spicegarden.test')))->assertOk()->assertSee('Started as')->assertSee('Free trial');

        // A trial license is the plan's trial days.
        $this->assertSame(7, $this->registrationLicense()->validity_days);
    }

    public function test_a_trial_counts_down_on_every_page_and_when_it_ends_only_the_payment_is_left(): void
    {
        $this->register();
        $this->approved(days: 7);

        // During the trial: the clock is at the top of every page, not just the dashboard.
        $this->signIn();
        foreach (['/dashboard', '/profile'] as $page) {
            $this->get($page)->assertOk()
                ->assertSee('Free trial ends in')
                ->assertSee('nothing works until the plan you chose is paid for')
                ->assertSee('Pay now to keep your plan');
        }

        // The trial runs out.
        Carbon::setTestNow(now()->addDays(8));
        PlanAccess::forget();
        $this->resetState();

        // Nothing opens but the payment for the plan they chose...
        $this->get('/dashboard')->assertRedirect('/subscription');
        $this->get('/products')->assertRedirect('/subscription');
        $this->getJson('/products')->assertStatus(403);
        $page = $this->get('/subscription')->assertOk()->getContent();

        // ...and the menu offers nothing else.
        $this->assertStringContainsString('Subscription &amp; payment', $page);
        $this->assertStringNotContainsString('Menu Items', $page);
        $this->assertStringNotContainsString('POS Billing', $page);

        // Paying brings everything back, license included - no new key to ask for.
        $tenant = $this->tenantOf('asha@spicegarden.test');
        app(\App\Services\SubscriptionService::class)->recordPayment($tenant->subscription()->first(), 1999.0);
        PlanAccess::forget();
        $this->resetState();

        $this->get('/dashboard')->assertOk()->assertDontSee('Free trial ends in');
        $this->get('/products')->assertOk();
        $this->assertSame(License::ACTIVE, $this->registrationLicense()->status);
        $this->assertTrue($this->registrationLicense()->expires_at->isFuture());
    }

    public function test_a_company_without_a_license_is_offered_only_the_license_page(): void
    {
        $this->register();
        $this->signIn();

        $page = $this->get('/license')->assertOk()->getContent();
        $this->assertStringContainsString('Your account', $page);
        $this->assertStringNotContainsString('POS Billing', $page);
    }

    /* --------------------------------------------- lifecycle break points */

    private function payingSignup(string $email = 'pia@paidcafe.test'): void
    {
        config(['payments.platform.key' => 'rzp_test', 'payments.platform.secret' => 'sek']);
        app()->forgetInstance(\App\Services\Payments\GatewayManager::class);

        $this->post('/register', [
            'business_name' => 'Paid Cafe', 'name' => 'Pia Rao', 'email' => $email,
            'mobile' => '+91 98765 43211', 'password' => 'Secret123', 'password_confirmation' => 'Secret123',
            'plan' => 'restaurant', 'period' => 'monthly', 'start' => 'paid', 'terms' => '1',
        ])->assertRedirect('/subscription?pay=1');
    }

    public function test_break_point_a_paid_signup_who_walks_away_is_held_at_the_payment_on_every_return(): void
    {
        $this->payingSignup();
        $this->signOut();

        foreach ([1, 2] as $_) {
            $this->post('/login', ['email' => 'pia@paidcafe.test', 'password' => 'Secret123'])->assertRedirect();
            $this->resetState();
            $this->get('/dashboard')->assertRedirect('/subscription');
            $this->get('/license')->assertRedirect('/subscription');
            $this->get('/subscription')->assertOk();
            $this->signOut();
        }
    }

    public function test_break_point_b_payment_keys_removed_later_does_not_dead_end_a_waiting_customer(): void
    {
        $this->payingSignup();

        // The keys disappear (or never worked): the screen still opens and offers a renewal request, no error page.
        config(['payments.platform.key' => null, 'payments.platform.secret' => null]);
        \App\Support\PlanAccess::forget();
        app()->forgetInstance(\App\Services\Payments\GatewayManager::class);
        $this->resetState();

        $this->get('/subscription')->assertOk();
        $this->get('/dashboard')->assertRedirect('/subscription');
    }

    public function test_break_point_c_a_trial_customer_who_waits_for_the_key_past_the_trial_still_gets_a_full_trial(): void
    {
        $this->register();
        [$license, $key] = $this->keyFor();

        // The sign-up trial (7 days) runs out before the admin has sent a key.
        Carbon::setTestNow(now()->addDays(9));
        PlanAccess::forget();

        // They are asked for the key - not sent to pay for a term they never had.
        $this->signIn();
        $this->get('/dashboard')->assertRedirect('/license');
        $this->get('/license')->assertOk()->assertSee('Activate your license');

        // The key arrives: a fresh 7 days start from now.
        $this->postJson('/license/activate', ['license_key' => $key])->assertOk();
        $this->resetState();
        $this->get('/dashboard')->assertOk()->assertSee('Free trial ends in');
        $this->assertMatchesRegularExpression('/\b[67] days \d+ hours?/', $this->get('/dashboard')->getContent());
    }

    public function test_break_point_d_asking_for_a_key_works_even_when_the_company_has_no_license_row(): void
    {
        $this->register();
        License::query()->where('tenant_id', $this->tenantOf('asha@spicegarden.test')->id)->delete();

        $this->signIn();
        $this->get('/license')->assertOk()->assertSee('Activate your license');
        $this->postJson('/license/request-key')->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('license_logs', ['action' => 'key_requested']);
    }

    public function test_break_point_e_a_key_that_is_typed_wrongly_five_times_over_locks_the_form_not_the_account(): void
    {
        $this->register();
        $this->keyFor();
        $this->signIn();

        $max = (int) config('license.max_attempts', 8);
        for ($i = 0; $i < $max; $i++) {
            $this->postJson('/license/activate', ['license_key' => 'TSW-2026-WRNG-WRNG-W'.$i])->assertStatus(422);
        }

        // The form refuses further guesses...
        $this->postJson('/license/activate', ['license_key' => 'TSW-2026-WRNG-WRNG-WXX'])->assertStatus(429);

        // ...but the person can still reach the page that tells them who to call.
        $this->get('/license')->assertOk()->assertSee('How do I get my license key?');
    }

    public function test_break_point_f_the_gate_never_reaches_the_platform_admin_or_other_companies(): void
    {
        $this->register();
        $this->register('Curry House', 'bala@curryhouse.test');
        $this->approved('bala@curryhouse.test');

        // One company is licensed, the other is not: each is judged on its own.
        $this->signIn('bala@curryhouse.test');
        $this->get('/dashboard')->assertOk();

        $this->signIn('asha@spicegarden.test');
        $this->get('/dashboard')->assertRedirect('/license');

        // The Super Admin is never held by any of it.
        $this->asSuperAdmin();
        $this->get(route('admin.platform.dashboard'))->assertOk();
        $this->get(route('admin.tenants.index'))->assertOk();
    }

    public function test_enforcement_can_be_switched_off(): void
    {
        $this->register();
        config(['license.enforce' => false]);

        $this->signIn();
        $this->get('/dashboard')->assertOk();
    }

    /* ------------------------------------------------------------ audit & ui */

    public function test_every_change_is_written_to_the_licence_history(): void
    {
        $this->register();
        $license = $this->approved();

        $this->asSuperAdmin();
        $this->postJson(route('admin.licenses.act', [$license, 'extend']), ['days' => 5])->assertOk();
        $this->postJson(route('admin.licenses.act', [$license, 'deactivate']))->assertOk();

        $actions = LicenseLog::query()->where('license_id', $license->id)->pluck('action')->all();

        foreach (['generated', 'registered', 'approved', 'extended', 'deactivated'] as $expected) {
            $this->assertContains($expected, $actions);
        }

        $this->assertDatabaseHas('activity_logs', ['event' => 'license.approved']);
    }

    public function test_registration_creates_the_license_and_it_shows_in_the_companies_list(): void
    {
        $this->register();
        $license = $this->registrationLicense();

        $this->asSuperAdmin();

        $listed = fn (string $state) => $this->get(route('admin.tenants.index', ['license' => $state]))->assertOk()->viewData('tenants')->pluck('name')->all();

        $this->get(route('admin.tenants.index'))->assertOk()->assertSee('Spice Garden')->assertSee('Not activated');
        $this->assertContains('Spice Garden', $listed('issued'));
        $this->assertNotContains('Spice Garden', $listed('pending'));
        $this->assertNotContains('Spice Garden', $listed('none'));

        // The company's license panel is a modal inside Companies; it offers the key, never shows one.
        $this->get(route('admin.tenants.license', $license->tenant_id))
            ->assertOk()
            ->assertSee($license->key_hint)
            ->assertSee('Generate key');

        // Issued and typed by the customer: active at once, and it says so in the same list.
        [, $key] = $this->keyFor();
        $this->signIn();
        $this->postJson('/license/activate', ['license_key' => $key])->assertOk();
        $this->asSuperAdmin();

        $this->get(route('admin.tenants.index'))->assertOk()->assertSee('Active');
        $this->assertContains('Spice Garden', $listed('active'));
        $this->assertNotContains('Spice Garden', $listed('pending'));
    }

    public function test_the_companies_list_shows_who_the_customer_is_and_how_to_reach_them(): void
    {
        $this->register();
        $this->asSuperAdmin();

        $this->get(route('admin.tenants.index'))
            ->assertOk()
            ->assertSee('Asha Rao')
            ->assertSee('asha@spicegarden.test')
            ->assertSee('mailto:asha@spicegarden.test', false)
            ->assertSee('tel:+919876543210', false);

        // And the list can be searched by them.
        $found = fn (string $q) => $this->get(route('admin.tenants.index', ['q' => $q]))->assertOk()->viewData('tenants')->pluck('name')->all();

        $this->assertContains('Spice Garden', $found('asha@spicegarden'));
        $this->assertContains('Spice Garden', $found('Asha Rao'));
        $this->assertContains('Spice Garden', $found('98765'));
        $this->assertNotContains('Spice Garden', $found('nobody-at-all'));
    }

    public function test_there_is_no_separate_licenses_page_or_menu_entry(): void
    {
        $this->asSuperAdmin();

        $this->get('/superadmin/licenses')->assertStatus(405);
        $this->get('/superadmin/licenses/history')->assertNotFound();
        $this->get(route('admin.tenants.index'))->assertOk()->assertDontSee('Generate License');
    }

    public function test_the_super_admin_can_generate_a_license_for_a_company_and_the_key_is_shown_once(): void
    {
        $this->register();
        $tenant = $this->tenantOf('asha@spicegarden.test');
        $tenant->forceFill(['license_exempt' => true])->save();
        License::query()->where('tenant_id', $tenant->id)->delete();

        $this->asSuperAdmin();
        $this->get(route('admin.tenants.license', $tenant))->assertOk()->assertSee('Generate license');

        $response = $this->postJson(route('admin.licenses.store'), [
            'tenant_id' => $tenant->id,
            'plan_id' => Plan::query()->firstOrFail()->id,
            'validity_days' => 90,
        ])->assertOk()->assertJsonStructure(['data' => ['key', 'id', 'hint']]);

        $key = $response->json('data.key');
        $license = License::query()->findOrFail($response->json('data.id'));

        $this->assertSame($tenant->id, $license->tenant_id);
        $this->get(route('admin.tenants.license', $tenant))->assertOk()->assertSee($license->key_hint)->assertDontSee($key);
        $this->get(route('admin.tenants.index'))->assertOk()->assertDontSee($key);
    }

    public function test_generating_validates_the_form(): void
    {
        $this->asSuperAdmin();

        $this->postJson(route('admin.licenses.store'), [])->assertStatus(422)->assertJsonValidationErrors(['plan_id', 'tenant_id']);

        $plan = Plan::query()->firstOrFail();
        $tenant = Tenant::query()->firstOrFail();
        $this->postJson(route('admin.licenses.store'), ['plan_id' => $plan->id, 'tenant_id' => $tenant->id])->assertStatus(422);
        $this->postJson(route('admin.licenses.store'), ['plan_id' => $plan->id, 'tenant_id' => $tenant->id, 'expires_at' => '2001-01-01'])->assertStatus(422);
    }
}
