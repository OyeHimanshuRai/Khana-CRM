<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Floor;
use App\Models\Product;
use App\Models\RestaurantTable;
use App\Models\Shop;
use App\Models\TableSession;
use App\Models\User;
use App\Services\TableCartService;
use App\Services\TableOrderService;
use App\Services\TableQrService;
use App\Support\CurrentShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * A guest at a table raising a hand: "Call a waiter" and "Ask for the bill".
 *
 * It must reach the right staff (and only them), only ever for the guest's own table, and not become a way to buzz
 * a restaurant all night.
 */
class TableCallTest extends TestCase
{
    use RefreshDatabase;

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

    private function seat(string $code = 'GF-04', int $order = 0): TableSession
    {
        $floor = Floor::query()->firstOrCreate(
            ['shop_id' => $this->shop()->id, 'code' => 'GF'],
            ['name' => 'Ground Floor', 'is_active' => true],
        );

        $table = new RestaurantTable([
            'shop_id' => $floor->shop_id, 'floor_id' => $floor->id, 'name' => substr($code, 3), 'code' => $code,
            'capacity' => 4, 'status' => RestaurantTable::AVAILABLE, 'is_active' => true,
        ]);
        $table->save();
        app(TableQrService::class)->issue($table);
        $table = $table->fresh(['activeQr']);

        $this->get('/t/'.$table->activeQr->token)->assertRedirect(route('table.show'));
        $session = TableSession::allShops()->live()->where('restaurant_table_id', $table->id)->firstOrFail();

        if ($order > 0) {
            $dish = new Product([
                'name' => 'Butter Naan', 'slug' => Product::uniqueSlug('Butter Naan'), 'sku' => Product::generateSku('Butter Naan'),
                'selling_price' => $order, 'is_active' => true, 'is_made_to_order' => true,
            ]);
            $dish->save();
            app(TableCartService::class)->add($session, $dish, null, 2);
            app(TableOrderService::class)->place($session);
        }

        return $session->fresh();
    }

    private function staff(string $email, array $permissions): User
    {
        $user = User::create([
            'tenant_id' => $this->shop()->tenant_id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email,
            'password' => 'staff-password-1', 'is_admin' => true,
        ]);
        $user->shops()->attach($this->shop()->id, ['is_default' => true]);
        $user->givePermissionTo($permissions);
        $user->forceFill(['current_shop_id' => $this->shop()->id, 'all_shops_view' => false])->save();
        CurrentShop::forget();

        return $user->fresh();
    }

    public function test_a_waiter_call_alerts_the_floor_staff_and_tells_the_guest(): void
    {
        $session = $this->seat();

        $this->post(route('table.call'), ['kind' => 'waiter'])
            ->assertRedirect()
            ->assertSessionHas('table_notice');

        $alert = Alert::allShops()->where('type', Alert::SERVICE_CALL)->sole();
        $this->assertStringContainsString('Waiter wanted', $alert->title);
        $this->assertStringContainsString('Table 04', $alert->title);
        $this->assertSame('dining.tables.adjust', $alert->can);
        $this->assertSame($session->id, (int) $alert->reference_id);

        $captain = $this->staff('captain@call.test', ['dashboard.overview.view', 'dining.tables.adjust']);
        $cook = $this->staff('cook@call.test', ['dashboard.overview.view', 'kitchen.tickets.view']);
        $this->assertTrue($alert->isVisibleTo($captain));
        $this->assertFalse($alert->isVisibleTo($cook));
    }

    public function test_a_bill_request_carries_the_running_total_and_goes_to_whoever_may_see_the_bill(): void
    {
        $session = $this->seat('GF-05', 150);

        $this->post(route('table.call'), ['kind' => 'bill'])->assertRedirect();

        $alert = Alert::allShops()->where('type', Alert::BILL_REQUEST)->sole();
        $this->assertStringContainsString('Bill please', $alert->title);
        $this->assertStringContainsString('₹300.00', (string) $alert->body);
        $this->assertStringContainsString('/table-bills/'.$session->id, (string) $alert->link);

        $cashier = $this->staff('cashier@call.test', ['dashboard.overview.view', 'pos.tables.view']);
        $cook = $this->staff('cook2@call.test', ['dashboard.overview.view', 'kitchen.tickets.view']);
        $this->assertTrue($alert->isVisibleTo($cashier));
        $this->assertFalse($alert->isVisibleTo($cook));
    }

    public function test_pressing_it_again_soon_is_one_alert_not_a_buzz_each_time(): void
    {
        $this->seat();

        foreach (range(1, 4) as $_) {
            $this->post(route('table.call'), ['kind' => 'waiter'])->assertRedirect();
        }

        $this->assertSame(1, Alert::allShops()->where('type', Alert::SERVICE_CALL)->count());

        // After the window a still-waiting table raises a fresh one: the reminder.
        $this->travel(4)->minutes();
        $this->post(route('table.call'), ['kind' => 'waiter'])->assertRedirect();
        $this->assertSame(2, Alert::allShops()->where('type', Alert::SERVICE_CALL)->count());
    }

    public function test_a_guest_can_only_call_for_their_own_table(): void
    {
        $mine = $this->seat('GF-04');

        // Nothing in the request names a table; a smuggled field changes nothing.
        $this->post(route('table.call'), ['kind' => 'waiter', 'session_id' => $mine->id + 999, 'table' => 'GF-99'])->assertRedirect();

        $this->assertSame($mine->id, (int) Alert::allShops()->where('type', Alert::SERVICE_CALL)->sole()->reference_id);
    }

    public function test_a_stranger_with_no_sitting_raises_nothing(): void
    {
        $this->post(route('table.call'), ['kind' => 'waiter'])->assertRedirect(route('table.expired'));

        $this->assertSame(0, Alert::allShops()->count());
    }

    public function test_only_the_two_known_kinds_are_accepted(): void
    {
        $this->seat();

        $this->post(route('table.call'), ['kind' => 'free-dessert'])->assertSessionHasErrors('kind');
        $this->assertSame(0, Alert::allShops()->count());
    }

    public function test_it_is_throttled_per_sitting(): void
    {
        $this->seat();

        $last = 0;
        for ($i = 1; $i <= 12; $i++) {
            $last = $this->post(route('table.call'), ['kind' => 'waiter'])->status();

            if ($last === 429) {
                break;
            }
        }

        $this->assertSame(429, $last);
        $this->assertLessThanOrEqual(7, $i);
    }

    public function test_the_buttons_are_on_the_menu_and_the_orders_page(): void
    {
        $this->seat('GF-06', 100);

        $this->get(route('table.orders'))->assertOk()->assertSee('Call a waiter')->assertSee('Ask for the bill');
        // Before anything is ordered there is no bill to ask for.
        $this->get(route('table.show'))->assertOk()->assertSee('Call a waiter')->assertDontSee('Ask for the bill');
    }

    public function test_the_alert_is_spoken_in_both_languages(): void
    {
        $this->seat();
        $this->post(route('table.call'), ['kind' => 'waiter']);

        $spoken = Alert::allShops()->where('type', Alert::SERVICE_CALL)->sole()->spoken();

        $this->assertStringContainsString('Waiter wanted', $spoken['en']);
        $this->assertStringContainsString('टेबल', $spoken['hi']);
    }

    public function test_settling_the_table_clears_its_calls_from_the_bell(): void
    {
        $session = $this->seat('GF-07', 100);
        $this->post(route('table.call'), ['kind' => 'bill']);
        $this->post(route('table.call'), ['kind' => 'waiter']);

        $this->assertSame(2, Alert::allShops()->whereIn('type', [Alert::BILL_REQUEST, Alert::SERVICE_CALL])->whereNull('read_at')->count());

        app(\App\Services\TableBillService::class)->settle($session, [
            'payments' => [['method' => \App\Models\Payment::CASH, 'amount' => 200.0]],
        ]);

        $this->assertSame(0, Alert::allShops()->whereIn('type', [Alert::BILL_REQUEST, Alert::SERVICE_CALL])->whereNull('read_at')->count());
    }
}
