<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\User;
use App\Support\CurrentShop;
use App\Support\StaffHome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Where people land after signing in, and the kitchen's wall screen.
 *
 * A cook should not have to find the kitchen among the owner's menu, and a
 * captain should open on the tables. Anyone who also bills or reports keeps
 * the dashboard.
 */
class StaffLandingTest extends TestCase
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

        return $user;
    }

    public function test_a_cook_lands_on_the_kitchen_display(): void
    {
        $cook = $this->staff('cook@kumar.test', ['dashboard.overview.view', 'kitchen.tickets.view', 'kitchen.tickets.advance']);

        $this->assertSame('admin.kitchen.index', StaffHome::routeFor($cook));

        $this->postJson('/login', ['email' => 'cook@kumar.test', 'password' => 'staff-password-1'])
            ->assertOk()
            ->assertJsonPath('redirect', route('admin.kitchen.index'));
    }

    public function test_a_captain_lands_on_the_table_bills(): void
    {
        $captain = $this->staff('captain@kumar.test', [
            'dashboard.overview.view', 'kitchen.tickets.view', 'kitchen.tickets.advance', 'pos.tables.view', 'pos.tables.order',
        ]);

        $this->assertSame('admin.table-bills.index', StaffHome::routeFor($captain));
    }

    public function test_a_cashier_a_manager_and_an_owner_keep_the_dashboard(): void
    {
        $cashier = $this->staff('cashier@kumar.test', ['dashboard.overview.view', 'pos.terminal.view', 'pos.tables.view']);
        $reports = $this->staff('manager@kumar.test', ['dashboard.overview.view', 'kitchen.tickets.view', 'reports.sales_report.view']);
        $plain = $this->staff('plain@kumar.test', ['dashboard.overview.view']);

        $this->assertSame('admin.dashboard', StaffHome::routeFor($cashier));
        $this->assertSame('admin.dashboard', StaffHome::routeFor($reports));
        $this->assertSame('admin.dashboard', StaffHome::routeFor($plain));
    }

    public function test_the_wall_screen_hides_the_menu_and_keeps_the_station_in_its_links(): void
    {
        $cook = $this->staff('cook@kumar.test', ['dashboard.overview.view', 'kitchen.tickets.view', 'kitchen.tickets.advance']);
        $cook->forceFill(['current_shop_id' => $this->shop->id, 'all_shops_view' => false])->save();
        CurrentShop::forget();

        $this->actingAs($cook)->get(route('admin.kitchen.index', ['kiosk' => 1]))
            ->assertOk()
            ->assertSee('kds-kiosk', false)
            ->assertSee('Exit wall screen')
            ->assertSee('kiosk=1', false);

        $this->actingAs($cook)->get(route('admin.kitchen.index'))
            ->assertOk()
            ->assertDontSee('kds-kiosk', false)
            ->assertSee('Wall screen');
    }
}
