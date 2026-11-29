<?php

namespace Tests\Feature;

use App\Models\License;
use App\Models\User;
use App\Services\LicenseService;
use App\Support\CurrentShop;
use App\Support\CurrentTenant;
use App\Support\Modules;
use App\Support\PlanAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * A restaurant that has just signed up, been licensed and signed in, walks its whole day: every sidebar link opens,
 * and the real work - area, table, QR, menu item, a guest ordering, the kitchen, the bill, the receipt, the day's
 * screens and the other modules - goes through from the first click to the last, with nothing broken on the way.
 */
class CustomerJourneyTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_restaurant_can_run_its_whole_day(): void
    {
        URL::forceRootUrl('http://localhost');
        $this->seed();
        config(['license.enforce' => true]);

        $this->post('/register', [
            'business_name' => 'Crawl Cafe', 'name' => 'Cara Owner', 'email' => 'cara@crawl.test',
            'mobile' => '+91 98765 43299', 'password' => 'Secret123', 'password_confirmation' => 'Secret123',
            'plan' => 'restaurant', 'period' => 'monthly', 'terms' => '1',
        ])->assertRedirect();
        User::query()->where('email', 'cara@crawl.test')->update(['email_verified_at' => now()]);
        $reset = function () { CurrentShop::forget(); CurrentTenant::forget(); PlanAccess::forget(); Modules::forget(); Auth::forgetGuards(); Auth::shouldUse('web'); };
        $reset();

        $owner = User::query()->withoutGlobalScopes()->where('email', 'cara@crawl.test')->first();
        $license = License::query()->where('tenant_id', $owner->tenant_id)->first();
        [$l, $key] = app(LicenseService::class)->rotateKey($license, User::query()->withoutGlobalScopes()->where('email', 'admin@erp.test')->first());
        app(LicenseService::class)->activate($owner, $owner->tenant()->withoutGlobalScopes()->first(), $key);
        $reset();

        $this->post('/login', ['email' => 'cara@crawl.test', 'password' => 'Secret123'])->assertRedirect();
        $reset();

        $problems = [];
        $log = function (string $step, string $result) use (&$problems) {
            if (preg_match('/\b(FAIL|NO|MISSING|INCOMPLETE|NOT)\b/', $result)) { $problems[] = $step.': '.$result; }
        };
        $ok = function ($response, string $step) use ($log) {
            $s = $response->status();
            $json = $response->headers->get('content-type') && str_contains($response->headers->get('content-type'), 'json') ? $response->json() : null;
            $msg = $json['message'] ?? ($s >= 300 && $s < 400 ? '-> '.$response->headers->get('Location') : '');
            $errs = isset($json['errors']) && $json['errors'] ? ' '.json_encode($json['errors']) : '';
            // A redirect is fine (the guest is sent on to the next page) unless it throws them out.
            $thrownOut = $s >= 300 && $s < 400 && preg_match('#/(login|session-ended|not-serving|code-replaced|license|subscription)#', (string) $response->headers->get('Location'));
            $bad = $s >= 400 || $thrownOut;
            $log($step, ($bad ? 'FAIL ' : 'OK ').$s.' '.$msg.$errs);
            return $bad ? null : $json;
        };

        // Every link in the sidebar opens.
        $page = $this->get('/dashboard');
        $page->assertOk();
        preg_match('#<aside class="sidebar".*?</aside>#s', $page->getContent(), $aside);
        preg_match_all('~<a[^>]+href="([^"]+)"[^>]*>~', $aside[0] ?? '', $links);
        $seen = [];
        foreach ($links[1] as $url) {
            $path = html_entity_decode(parse_url($url, PHP_URL_PATH) ?: '');
            if ($path === '' || isset($seen[$path]) || str_contains($path, 'logout') || str_starts_with($url, '#')) { continue; }
            $seen[$path] = true;
            $status = $this->get($path)->status();
            $log('sidebar '.$path, $status === 200 ? 'ok' : 'FAIL '.$status);
        }
        $this->assertGreaterThan(40, count($seen), 'the sidebar lists the restaurant\'s screens');

        $shopId = $owner->fresh()->current_shop_id;
        $log('owner shop id', (string) $shopId);

        // 1. Dining area, table, QR
        $floor = $ok($this->postJson('/floors', ['shop_id' => $shopId, 'name' => 'Ground', 'code' => 'gf', 'is_active' => 1]), 'create dining area');
        $table = $ok($this->postJson('/tables', ['shop_id' => $shopId, 'floor_id' => $floor['data']['id'] ?? 0, 'name' => '1', 'code' => 'gf-01', 'capacity' => 4, 'is_active' => 1]), 'create table');
        $tableModel = \App\Models\RestaurantTable::query()->withoutGlobalScopes()->where('code', 'GF-01')->first();
        $log('table QR auto-issued', $tableModel?->fresh('activeQr')?->activeQr ? 'yes' : 'NO');
        if ($tableModel && ! $tableModel->fresh('activeQr')->activeQr) {
            $ok($this->postJson('/qr/issue-missing'), 'issue missing QR codes');
        }
        $qr = $tableModel->fresh('activeQr')->activeQr;

        // 2. Menu: category + item
        $cat = $ok($this->postJson('/categories', ['name' => 'Breads', 'is_active' => 1]), 'create category');
        $unit = \App\Models\Unit::query()->withoutGlobalScopes()->first();
        $prod = $ok($this->postJson('/products', ['name' => 'Butter Naan', 'unit_id' => $unit?->id, 'selling_price' => 60, 'purchase_price' => 20, 'is_active' => 1, 'category_id' => $cat['data']['id'] ?? null, 'is_made_to_order' => 1]), 'create menu item');
        $product = \App\Models\Product::query()->withoutGlobalScopes()->where('name', 'Butter Naan')->first();
        $log('menu item exists', $product ? 'yes id '.$product->id : 'NO');
        $ok($this->get('/products'), 'menu items list shows it');

        // 3. Guest at the table
        $ownerSession = session()->all();
        $this->flushSession(); Auth::guard('web')->logout(); $reset();
        $ok($this->get('/t/'.$qr->token), 'guest scans the QR');
        $menu = $this->get('/t');
        $log('guest menu page', $menu->status().(str_contains($menu->getContent(), 'Butter Naan') ? ' shows Butter Naan' : ' MENU ITEM MISSING'));
        $ok($this->post('/t/cart', ['product_id' => $product->id, 'quantity' => 2]), 'guest adds 2 x Butter Naan');
        $ok($this->post('/t/order', ['guest_name' => 'Guest']), 'guest places the order');
        $orders = $this->get('/t/orders');
        $log('guest sees their order', $orders->status().(str_contains($orders->getContent(), 'Butter Naan') ? ' yes' : ' NO'));
        $guestSession = session()->all();

        // 4. Owner: kitchen and bill
        $this->flushSession(); $reset();
        $this->post('/login', ['email' => 'cara@crawl.test', 'password' => 'Secret123'])->assertRedirect(); $reset();
        $kitchen = $this->get('/kitchen');
        $log('kitchen display', $kitchen->status().(str_contains($kitchen->getContent(), 'Butter Naan') || str_contains($kitchen->getContent(), 'GF-01') ? ' shows the ticket' : ' TICKET NOT ON BOARD'));
        $order = \App\Models\Order::query()->withoutGlobalScopes()->latest('id')->first();
        $log('order created', $order ? $order->order_number.' status '.$order->status : 'NO');
        foreach (range(1, 3) as $i) { $ok($this->putJson('/kitchen/tickets/'.$order->id.'/bump'), 'kitchen bump '.$i); }
        $session = \App\Models\TableSession::query()->withoutGlobalScopes()->latest('id')->first();
        $bills = $this->get('/table-bills');
        $log('table bills list', $bills->status().(str_contains($bills->getContent(), 'GF-01') || str_contains($bills->getContent(), '120') ? ' shows the table' : ' TABLE NOT LISTED'));
        $ok($this->get('/table-bills/'.$session->id), 'open the bill');
        $ok($this->postJson('/table-bills/'.$session->id.'/settle', ['payments' => [['method' => 'cash', 'amount' => '']]]), 'settle with cash');
        $log('invoice raised', (string) \App\Models\Invoice::query()->withoutGlobalScopes()->count());
        $log('table session now', $session->fresh()->status);

        // 5. Guest receipt
        $this->flushSession(); $reset();
        $this->withSession($guestSession);
        $rcpt = $this->get('/t/receipt');
        $log('guest receipt page', $rcpt->status().(str_contains($rcpt->getContent(), 'Paid') && str_contains($rcpt->getContent(), 'Butter Naan') && str_contains($rcpt->getContent(), '120.00') ? ' shows Paid, item and total' : ' RECEIPT INCOMPLETE'));

        // 6. Owner: day close, invoices, reports, POS
        $this->flushSession(); $reset();
        $this->post('/login', ['email' => 'cara@crawl.test', 'password' => 'Secret123'])->assertRedirect(); $reset();
        $ok($this->get('/invoices'), 'invoices list');
        $ok($this->get('/registers'), 'day close page');
        $ok($this->get('/reports/sales'), 'sales report');
        $ok($this->get('/pos'), 'POS billing screen');
        $ok($this->get('/stock'), 'stock on hand');

        // 7. More modules, with only the obvious fields: the errors printed say what a form still needs.
        $ok($this->postJson('/customers', ['shop_id' => $shopId, 'type' => 'retail', 'name' => 'Ravi Kumar', 'mobile' => '9876500001']), 'create customer');
        $ok($this->postJson('/suppliers', ['shop_id' => $shopId, 'name' => 'Fresh Veg Co', 'mobile' => '9876500002']), 'create supplier');
        $ok($this->postJson('/expenses', ['title' => 'Gas cylinder', 'amount' => 1200, 'spent_on' => now()->toDateString(), 'method' => 'cash', 'shop_id' => $shopId]), 'create expense');
        $ok($this->postJson('/reservations', ['restaurant_table_id' => $tableModel->id, 'guest_name' => 'Anil', 'guest_mobile' => '9876500003', 'party_size' => 2, 'duration_minutes' => 90, 'shop_id' => $shopId, 'reserved_for' => now()->addDay()->format('Y-m-d H:i')]), 'create reservation');
        $ok($this->postJson('/kitchen-stations', ['shop_id' => $shopId, 'code' => 'TDR', 'name' => 'Tandoor', 'is_active' => 1]), 'create kitchen station');
        $ok($this->postJson('/warehouses', ['shop_id' => $shopId, 'code' => 'BK', 'name' => 'Back store', 'is_active' => 1]), 'create warehouse');
        $ok($this->postJson('/coupons', ['code' => 'WELCOME10', 'name' => 'Welcome', 'type' => 'percent', 'value' => 10, 'is_active' => 1]), 'create coupon');
        // 8. Housekeeping: a menu item and a category can be removed; a table that has served guests cannot, and says why.
        $del = $this->deleteJson('/tables/'.$tableModel->id);
        $log('delete a table with history', $del->status() === 422 && str_contains((string) $del->json('message'), 'has served guests') ? 'ok, refused with a reason' : 'FAIL '.$del->status().' '.$del->getContent());
        $log('the table is still there', \App\Models\RestaurantTable::query()->withoutGlobalScopes()->whereKey($tableModel->id)->exists() ? 'ok' : 'NO');

        // ...while a table nobody has ever used goes quietly.
        $fresh = $this->postJson('/tables', ['shop_id' => $shopId, 'floor_id' => $floor['data']['id'], 'name' => '9', 'code' => 'gf-09', 'capacity' => 2, 'is_active' => 1])->json('data.id');
        $gone = $this->deleteJson('/tables/'.$fresh);
        $log('delete a never-used table', $gone->status() === 200 ? 'ok' : 'FAIL '.$gone->status().' '.$gone->getContent());

        $this->assertSame([], $problems, 'Broken steps: '.implode(' | ', $problems));
    }
}
