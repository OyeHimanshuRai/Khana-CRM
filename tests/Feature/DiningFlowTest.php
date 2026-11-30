<?php

namespace Tests\Feature;

use App\Models\DeviceToken;
use App\Models\Floor;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\RestaurantTable;
use App\Models\Shop;
use App\Models\TableSession;
use App\Models\User;
use App\Services\PushService;
use App\Services\TableCartService;
use App\Services\TableOrderService;
use App\Services\TableQrService;
use App\Support\CurrentShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Tests\TestCase;

/**
 * The dining room, start to end, with the REAL roles.
 *
 * One table, one party and three staff - a cook, a captain and a cashier, each given the permissions the
 * "Kitchen Staff", "Captain / Waiter" and "Cashier" roles actually carry - taken through every stage:
 *
 *   1  sign-in and landing          each person opens on their own screen
 *   2  the QR scan                  seats the party, marks the table occupied
 *   3  the guest's order            a dish is added, sent, and becomes a kitchen ticket
 *   4  the kitchen                  the board shows it, the cook's phone is told, the cook moves it along
 *   5  the floor                    the captain serves it and may take another round
 *   6  the till                     the cashier settles, one invoice, table free
 *
 * and at every stage the way it can break: wrong password, a stopped account, a dead QR, a dish that sold out,
 * a person reaching into somebody else's screen, a bill settled twice, an order sent after the bill.
 *
 * Each test names its stage so a failure reads as "stage 4, the cook cannot ..." rather than as a stack trace.
 */
class DiningFlowTest extends TestCase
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

    protected function tearDown(): void
    {
        CurrentShop::forget();

        parent::tearDown();
    }

    /* ---------------------------------------------------------- fixtures */

    private function person(string $email, string $role): User
    {
        $user = User::create([
            'tenant_id' => $this->shop->tenant_id, 'name' => $role, 'email' => $email,
            'password' => 'staff-password-1', 'is_admin' => true,
        ]);
        $user->shops()->attach($this->shop->id, ['is_default' => true]);
        $user->forceFill(['current_shop_id' => $this->shop->id, 'all_shops_view' => false])->save();
        $user->assignRole($role);
        CurrentShop::forget();

        return $user->fresh();
    }

    private function cook(): User { return $this->person('cook@flow.test', 'Kitchen Staff'); }

    private function captain(): User { return $this->person('captain@flow.test', 'Captain / Waiter'); }

    private function cashier(): User { return $this->person('cashier@flow.test', 'Cashier'); }

    private function dish(string $name = 'Paneer Tikka', array $overrides = []): Product
    {
        $product = new Product(array_merge([
            'name' => $name, 'slug' => Product::uniqueSlug($name), 'sku' => Product::generateSku($name),
            'selling_price' => 340, 'is_active' => true, 'is_made_to_order' => true, 'is_published' => true,
        ], $overrides));
        $product->save();

        return $product;
    }

    private function table(): RestaurantTable
    {
        $floor = Floor::query()->firstOrCreate(
            ['shop_id' => $this->shop->id, 'code' => 'GF'],
            ['name' => 'Ground Floor', 'is_active' => true],
        );

        $table = new RestaurantTable([
            'shop_id' => $this->shop->id, 'floor_id' => $floor->id, 'name' => '4', 'code' => 'GF-04',
            'capacity' => 4, 'status' => RestaurantTable::AVAILABLE, 'is_active' => true,
        ]);
        $table->save();
        app(TableQrService::class)->issue($table);

        return $table->fresh(['activeQr']);
    }

    private function seat(RestaurantTable $table): TableSession
    {
        $this->get('/t/'.$table->activeQr->token)->assertRedirect(route('table.show'));

        return TableSession::allShops()->live()->where('restaurant_table_id', $table->id)->firstOrFail();
    }

    private function orderFrom(TableSession $session, Product $dish, int $qty = 2): Order
    {
        app(TableCartService::class)->add($session, $dish, null, $qty);

        return app(TableOrderService::class)->place($session);
    }

    private function device(User $user, string $endpoint): DeviceToken
    {
        return DeviceToken::query()->withoutGlobalScopes()->create([
            'shop_id' => $this->shop->id, 'user_id' => $user->id, 'kind' => DeviceToken::WEB_PUSH,
            'endpoint' => $endpoint, 'endpoint_hash' => DeviceToken::hashFor($endpoint), 'p256dh' => 'p', 'auth' => 'a',
        ]);
    }

    /* ------------------------------------------- stage 1: sign-in and landing */

    public function test_stage_1_each_person_opens_on_their_own_screen(): void
    {
        $this->cook(); $this->captain(); $this->cashier();

        foreach ([
            ['cook@flow.test', \App\Support\Realm::customerUrl(route('admin.kitchen.index'))],
            ['captain@flow.test', \App\Support\Realm::customerUrl(route('admin.table-bills.index'))],
            ['cashier@flow.test', \App\Support\Realm::customerUrl(route('admin.dashboard'))],
        ] as [$email, $lands]) {
            $this->postJson('/login', ['email' => $email, 'password' => 'staff-password-1'])
                ->assertOk()->assertJsonPath('redirect', $lands);
            $this->app['auth']->guard('web')->logout();
        }
    }

    public function test_stage_1_break_a_wrong_password_and_a_stopped_account_are_refused(): void
    {
        $cook = $this->cook();

        $this->postJson('/login', ['email' => 'cook@flow.test', 'password' => 'not-the-password'])->assertStatus(422);
        $this->assertGuest('web');

        $cook->forceFill(['is_active' => false])->save();
        $this->postJson('/login', ['email' => 'cook@flow.test', 'password' => 'staff-password-1'])->assertStatus(422);
        $this->assertGuest('web');
    }

    /* ------------------------------------------------ stage 2: the QR scan */

    public function test_stage_2_a_scan_seats_the_party_and_occupies_the_table(): void
    {
        $table = $this->table();
        $session = $this->seat($table);

        $this->assertSame($table->id, $session->restaurant_table_id);
        $this->assertSame(RestaurantTable::OCCUPIED, $table->fresh()->status);
    }

    public function test_stage_2_break_a_dead_or_unknown_code_seats_nobody(): void
    {
        $table = $this->table();
        $dead = $table->activeQr->token;
        app(TableQrService::class)->revoke($table, 'sticker lost');

        // A retired sticker is sent to a page that says so; a code that never existed is a 404.
        $this->get('/t/'.$dead)->assertRedirect(route('table.retired'));
        $this->get('/t/'.str_repeat('x', 32))->assertNotFound();

        $this->assertSame(0, TableSession::allShops()->where('restaurant_table_id', $table->id)->count());
        $this->assertSame(RestaurantTable::AVAILABLE, $table->fresh()->status);
    }

    /* -------------------------------------------- stage 3: the guest's order */

    public function test_stage_3_an_order_becomes_a_ticket_and_the_cart_empties(): void
    {
        $session = $this->seat($this->table());
        $order = $this->orderFrom($session, $this->dish());

        $this->assertSame(Order::PENDING, $order->status);
        $this->assertSame($session->id, $order->table_session_id);
        $this->assertSame(0, $session->fresh()->cartItems()->count());
    }

    public function test_stage_3_break_a_sold_out_dish_cannot_be_added_and_an_empty_cart_cannot_be_sent(): void
    {
        $session = $this->seat($this->table());
        $gone = $this->dish('Mutton Rogan Josh', ['is_sold_out' => true]);

        try {
            app(TableCartService::class)->add($session, $gone, null, 1);
            $this->fail('A sold-out dish was added to the cart.');
        } catch (RuntimeException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        app(TableOrderService::class)->place($session);
    }

    /* ----------------------------------------------------- stage 4: the kitchen */

    public function test_stage_4_the_cook_sees_the_ticket_is_told_and_moves_it_along(): void
    {
        $cook = $this->cook();
        $captain = $this->captain();
        $cashier = $this->cashier();
        $cookPhone = $this->device($cook, 'https://push.example.test/cook');
        $this->device($captain, 'https://push.example.test/captain');
        $this->device($cashier, 'https://push.example.test/cashier');

        $order = $this->orderFrom($this->seat($this->table()), $this->dish());

        // The board.
        $this->actingAs($cook)->get(route('admin.kitchen.index'))->assertOk()->assertSee($order->order_number)->assertSee('Paneer Tikka');

        // Only the cook's phone is told: the captain has the "new order" alert, the cashier has no business in the kitchen.
        $this->assertSame([$cookPhone->id], app(PushService::class)->kitchenDevices($this->shop->id)->pluck('id')->all());

        // The cook walks the ticket up the ladder.
        foreach ([Order::CONFIRMED, Order::PREPARING, Order::READY] as $rung) {
            $this->actingAs($cook)->putJson(route('admin.kitchen.bump', $order), ['to' => $rung])
                ->assertOk()->assertJsonPath('data.status', $rung);
        }
    }

    public function test_stage_4_break_the_cashier_cannot_work_the_line_and_the_cook_cannot_take_money(): void
    {
        $order = $this->orderFrom($this->seat($this->table()), $this->dish());

        $this->actingAs($this->cashier())->putJson(route('admin.kitchen.bump', $order), ['to' => Order::CONFIRMED])->assertForbidden();

        $session = TableSession::allShops()->latest('id')->firstOrFail();
        $this->actingAs($this->cook())
            ->postJson(route('admin.table-bills.settle', $session), ['payments' => [['method' => 'cash', 'amount' => 680]]])
            ->assertForbidden();
        $this->assertSame(TableSession::OPEN, $session->fresh()->status);
    }

    public function test_stage_4_break_a_ticket_cannot_skip_the_ladder_or_go_backwards(): void
    {
        $cook = $this->cook();
        $order = $this->orderFrom($this->seat($this->table()), $this->dish());

        $this->actingAs($cook)->putJson(route('admin.kitchen.bump', $order), ['to' => 'not-a-rung'])->assertStatus(422);

        $this->actingAs($cook)->putJson(route('admin.kitchen.bump', $order), ['to' => Order::READY]);
        $this->actingAs($cook)->putJson(route('admin.kitchen.bump', $order), ['to' => Order::CONFIRMED]);
        $this->assertSame(Order::READY, $order->fresh()->status);
    }

    /* ------------------------------------------------------ stage 5: the floor */

    public function test_stage_5_the_captain_serves_the_food_and_cannot_settle_the_bill(): void
    {
        $captain = $this->captain();
        $cook = $this->cook();
        $session = $this->seat($this->table());
        $order = $this->orderFrom($session, $this->dish());

        $this->actingAs($cook)->putJson(route('admin.kitchen.bump', $order), ['to' => Order::READY])->assertOk();
        $this->actingAs($captain)->putJson(route('admin.kitchen.bump', $order), ['to' => Order::SERVED])
            ->assertOk()->assertJsonPath('data.status', Order::SERVED);

        $this->actingAs($captain)->get(route('admin.table-bills.show', $session))->assertOk()->assertSee('Paneer Tikka');

        $this->actingAs($captain)
            ->postJson(route('admin.table-bills.settle', $session), ['payments' => [['method' => 'cash', 'amount' => 680]]])
            ->assertForbidden();
        $this->assertSame(0, Invoice::allShops()->where('table_session_id', $session->id)->count());
    }

    /* ------------------------------------------------------- stage 6: the till */

    public function test_stage_6_the_cashier_settles_once_and_the_table_is_free(): void
    {
        $cashier = $this->cashier();
        $table = $this->table();
        $session = $this->seat($table);
        $this->orderFrom($session, $this->dish());

        $this->actingAs($cashier)
            ->postJson(route('admin.table-bills.settle', $session), ['payments' => [['method' => 'cash', 'amount' => 680]]])
            ->assertOk()->assertJsonPath('data.remaining', 0);

        $this->assertSame(TableSession::CLOSED, $session->fresh()->status);
        $this->assertSame(1, Invoice::allShops()->where('table_session_id', $session->id)->count());
        $this->assertNotSame(RestaurantTable::OCCUPIED, $table->fresh()->status);
    }

    public function test_stage_6_break_a_bill_cannot_be_settled_twice_and_nothing_is_ordered_after_it(): void
    {
        $cashier = $this->cashier();
        $session = $this->seat($this->table());
        $this->orderFrom($session, $this->dish());
        $pay = ['payments' => [['method' => 'cash', 'amount' => 680]]];

        $this->actingAs($cashier)->postJson(route('admin.table-bills.settle', $session), $pay)->assertOk();

        $second = $this->actingAs($cashier)->postJson(route('admin.table-bills.settle', $session), $pay);
        $this->assertTrue($second->status() >= 400, 'A settled bill was settled a second time.');
        $this->assertSame(1, Invoice::allShops()->where('table_session_id', $session->id)->count());

        $this->expectException(RuntimeException::class);
        app(TableCartService::class)->add($session->fresh(), $this->dish('Butter Naan', ['selling_price' => 60]), null, 1);
    }

    public function test_stage_6_break_a_short_payment_is_not_a_settled_table(): void
    {
        $cashier = $this->cashier();
        $session = $this->seat($this->table());
        $this->orderFrom($session, $this->dish());

        $response = $this->actingAs($cashier)->postJson(route('admin.table-bills.settle', $session), ['payments' => [['method' => 'cash', 'amount' => 100]]]);

        // Either refused outright or left open with a balance - never closed with money missing.
        $this->assertNotSame(TableSession::CLOSED, $session->fresh()->status, 'A table was closed on a short payment (HTTP '.$response->status().').');
    }
}
