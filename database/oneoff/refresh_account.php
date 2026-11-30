<?php

/*
| One-off: clear the day-to-day data of ONE company and fill it with a full, realistic demo set
| (66 dishes with photos, suppliers, purchase orders and posted goods receipts, customers, sales
| invoices with payments, expenses, registers). Run through `php artisan tinker`.
|
|   REFRESH_COMMIT=1   really do it (after a database backup). Anything else is a dry run: the whole
|                      thing runs inside a transaction that is rolled back, nothing is kept, no photo
|                      is saved - it only reports what would happen.
|   REFRESH_EMAIL      the company owner's e-mail (default: the one this was written for)
|   REFRESH_EXPECT     the company's name, which must match exactly (default: Jaipur Restaurant)
|   REFRESH_IMAGES=0   skip photos
|
| What it never touches: the company record, its branch, its users and roles, its plan, licence,
| settings, floors, tables and QR codes - and nothing at all belonging to any other company. That last
| point is checked: every other company's row counts are compared before and after, and any difference
| aborts and rolls everything back.
*/

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Support\CurrentShop;
use Database\Seeders\Demo\ProductImages;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

$commit = getenv('REFRESH_COMMIT') === '1';
$email = getenv('REFRESH_EMAIL') ?: 'himanshurai.inbox@gmail.com';
$expectName = getenv('REFRESH_EXPECT') ?: 'Jaipur Restaurant';
$withImages = getenv('REFRESH_IMAGES') !== '0';
$driver = DB::getDriverName();

echo 'mode: '.($commit ? 'COMMIT' : 'DRY RUN (rolled back)').' on '.$driver.PHP_EOL;

/* ------------------------------------------------------------------ guards */
$user = DB::table('users')->where('email', $email)->first(['id', 'tenant_id']);
if (! $user) { echo 'ABORT: no user with that e-mail'.PHP_EOL; return; }
$tenant = DB::table('tenants')->where('id', $user->tenant_id)->first(['id', 'name', 'code', 'deleted_at']);
if (! $tenant || $tenant->deleted_at !== null || $tenant->code === 'MAIN' || $tenant->name !== $expectName) {
    echo 'ABORT: the owner belongs to "'.($tenant->name ?? '?').'", not "'.$expectName.'" (or it is the in-house company)'.PHP_EOL;
    return;
}
$shops = DB::table('shops')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->get(['id', 'name', 'slug']);
if ($shops->count() !== 1) { echo 'ABORT: expected exactly one branch, found '.$shops->count().PHP_EOL; return; }
$shopId = (int) $shops[0]->id;
$tenantId = (int) $tenant->id;
echo 'company #'.$tenantId.' "'.$tenant->name.'", branch #'.$shopId.' "'.$shops[0]->name.'" ('.$shops[0]->slug.')'.PHP_EOL;

/* ----------------------------------------------------------------- schema */
if ($driver === 'sqlite') {
    $tables = collect(DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"))->pluck('name');
    $cols = collect();
    $fks = collect();
    foreach ($tables as $t) {
        foreach (DB::select('pragma table_info("'.$t.'")') as $c) {
            $cols->push((object) ['t' => $t, 'c' => $c->name, 'n' => $c->notnull ? 'NO' : 'YES']);
        }
        foreach (DB::select('pragma foreign_key_list("'.$t.'")') as $f) {
            $fks->push((object) ['t' => $t, 'c' => $f->from, 'rt' => $f->table, 'rc' => $f->to ?: 'id']);
        }
    }
} else {
    $db = DB::getDatabaseName();
    $cols = collect(DB::select('select table_name t, column_name c, is_nullable n from information_schema.columns where table_schema = ?', [$db]));
    $fks = collect(DB::select('select table_name t, column_name c, referenced_table_name rt, referenced_column_name rc from information_schema.key_column_usage where table_schema = ? and referenced_table_name is not null', [$db]));
}
$hasCol = fn ($t, $c) => $cols->contains(fn ($x) => $x->t === $t && $x->c === $c);
$nullable = fn ($t, $c) => optional($cols->first(fn ($x) => $x->t === $t && $x->c === $c))->n === 'YES';
$byParent = $fks->groupBy('rt');

// SQL that is true for rows that belong to this company (NULL-safe).
$ownSql = function (string $t) use ($hasCol, $tenantId, $shopId) {
    $parts = [];
    if ($hasCol($t, 'tenant_id')) { $parts[] = 'COALESCE(`tenant_id` = '.$tenantId.', 0)'; }
    if ($hasCol($t, 'shop_id')) { $parts[] = 'COALESCE(`shop_id` = '.$shopId.', 0)'; }
    return $parts ? '('.implode(' OR ', $parts).')' : null;
};

/* Tables a run of the application writes to on its own; they may change without that being a leak. */
$noise = ['activity_logs', 'audit_logs', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'notifications', 'personal_access_tokens', 'password_reset_tokens', 'migrations'];

/** Row counts of everything that is NOT this company's, per table. */
$snapshot = function () use ($cols, $ownSql, $noise, $fks) {
    $out = [];
    foreach ($cols->pluck('t')->unique() as $t) {
        if (in_array($t, $noise, true)) { continue; }
        $own = $ownSql($t);
        // A table with no company column that hangs off other tables (invoice lines, order lines) has no
        // owner of its own to compare; its parents are watched instead. Pure lookup tables are watched whole.
        if ($own === null && $fks->contains(fn ($f) => $f->t === $t)) { continue; }
        try {
            $q = DB::table($t);
            if ($own !== null) { $q->whereRaw('NOT '.$own); }
            $out[$t] = $q->count();
        } catch (\Throwable $e) { /* a table we cannot count is not one we can compare */ }
    }
    return $out;
};

$countOwn = function (string $t) use ($ownSql) {
    $own = $ownSql($t);
    return $own === null ? DB::table($t)->count() : DB::table($t)->whereRaw($own)->count();
};

/* ------------------------------------------------------------------ purge */
$deleted = [];
$visited = [];
$purge = null;
/* Rows of these tables are never deleted: a link to a cleared row is cut instead, and if it cannot be cut the run stops. */
$keep = ['tenants', 'shops', 'users', 'shop_user', 'subscriptions', 'licenses', 'license_activations', 'license_logs', 'floors', 'restaurant_tables', 'table_qrs', 'warehouses', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'plans'];

$purge = function (string $table, string $col, array $values) use (&$purge, &$deleted, &$visited, $byParent, $nullable, $keep) {
    if (! $values) { return; }
    $key = $table.'|'.$col.'|'.md5(json_encode($values));
    if (isset($visited[$key])) { return; }
    $visited[$key] = true;

    foreach ($byParent[$table] ?? [] as $fk) {
        $parentVals = DB::table($table)->whereIn($col, $values)->pluck($fk->rc)->unique()->filter(fn ($v) => $v !== null)->values()->all();
        foreach (array_chunk($parentVals, 400) as $chunk) {
            if (in_array($fk->t, $keep, true)) {
                if (! $nullable($fk->t, $fk->c)) {
                    $hit = DB::table($fk->t)->whereIn($fk->c, $chunk)->count();
                    if ($hit) { throw new \RuntimeException('a kept table ('.$fk->t.'.'.$fk->c.') depends on rows being cleared'); }
                    continue;
                }
                DB::table($fk->t)->whereIn($fk->c, $chunk)->update([$fk->c => null]);
                continue;
            }
            $purge($fk->t, $fk->c, $chunk);
        }
    }

    $n = DB::table($table)->whereIn($col, $values)->delete();
    if ($n) { $deleted[$table] = ($deleted[$table] ?? 0) + $n; }
};

/* The day-to-day tables this company actually holds (from the inventory), and nothing else. */
$wipe = ['invoices', 'orders', 'payments', 'table_sessions', 'alerts', 'sales_returns', 'purchase_returns', 'goods_receipts', 'purchase_orders',
    'stock_adjustments', 'stock_transfers', 'expenses', 'cash_registers', 'payment_reminders', 'reservations', 'coupons', 'customers', 'suppliers',
    'kitchen_stations', 'modifiers', 'products', 'categories', 'brands'];

$before = $snapshot();
echo 'other companies: '.array_sum($before).' rows watched across '.count($before).' tables'.PHP_EOL;

$stored = [];
$report = [];

if ($commit && $driver === 'mysql') {
    $cfg = config('database.connections.'.config('database.default'));
    $dir = dirname(base_path()).'/db-backups';
    @mkdir($dir, 0700, true);
    $file = $dir.'/before-refresh-'.date('Ymd-His').'.sql.gz';
    putenv('MYSQL_PWD='.($cfg['password'] ?? ''));
    exec('mysqldump -h '.escapeshellarg($cfg['host']).' -P '.escapeshellarg((string) ($cfg['port'] ?? 3306)).' -u '.escapeshellarg($cfg['username']).' --single-transaction --no-tablespaces '.escapeshellarg($cfg['database']).' 2>/dev/null | gzip > '.escapeshellarg($file), $o, $code);
    putenv('MYSQL_PWD');
    if (! is_file($file) || filesize($file) < 2000) { echo 'ABORT: the backup failed, nothing was changed'.PHP_EOL; return; }
    echo 'backup written: '.$file.' ('.filesize($file).' bytes)'.PHP_EOL;
}

DB::beginTransaction();

try {
    /* ------------------------------------------------------------ 1. clear */
    foreach ($wipe as $t) {
        $own = $ownSql($t);
        if ($own === null || ! DB::getSchemaBuilder()->hasTable($t)) { continue; }
        $ids = DB::table($t)->whereRaw($own)->pluck('id')->all();
        foreach (array_chunk($ids, 400) as $chunk) { $purge($t, 'id', $chunk); }
    }
    ksort($deleted);
    foreach ($deleted as $t => $n) { echo ($commit ? 'cleared ' : 'would clear ').$n.' from '.$t.PHP_EOL; }

    /* ------------------------------------------------------------- 2. fill */
    $owner = User::query()->withoutGlobalScopes()->find($user->id);
    $owner->forceFill(['current_shop_id' => $shopId, 'all_shops_view' => false])->save();
    Auth::login($owner);
    CurrentShop::forget();

    // Nothing that happens while filling may reach a real person: no mail, no push, no queued job.
    Mail::fake();
    Notification::fake();
    Queue::fake();
    Http::fake(['*' => Http::response('{}', 200)]);

    $seeders = [
        \Database\Seeders\DemoMenuSeeder::class,
        \Database\Seeders\DemoMenuPlusSeeder::class,
        \Database\Seeders\DemoKitchenSeeder::class,
        \Database\Seeders\DemoRecipeSeeder::class,
        \Database\Seeders\DemoPartySeeder::class,
        \Database\Seeders\DemoPurchasingSeeder::class,
        \Database\Seeders\DemoSalesSeeder::class,
        \Database\Seeders\DemoInventorySeeder::class,
        \Database\Seeders\DemoFinanceSeeder::class,
    ];
    foreach ($seeders as $class) {
        $s = app($class);
        $s->setContainer(app());
        $s();
        CurrentShop::forget();
        echo 'seeded '.class_basename($class).PHP_EOL;
    }

    /* ------------------------------------------- 2b. make the people unreachable */
    // The invented customers carry invented contact details. A real person must never be texted or e-mailed
    // because a demo invoice is overdue: reminders are cleared, e-mails removed, and mobiles written in a
    // form no operator dials (a leading zero - Indian mobile numbers never begin with one).
    DB::table('payment_reminders')->where('shop_id', $shopId)->delete();
    $demoCustomers = DB::table('customers')->where('shop_id', $shopId)->pluck('id');
    foreach ($demoCustomers as $cid) {
        DB::table('customers')->where('id', $cid)->update(['email' => null, 'mobile' => '0'.str_pad((string) $cid, 9, '0', STR_PAD_LEFT)]);
    }
    echo 'demo customers made unreachable: '.$demoCustomers->count().PHP_EOL;

    /* ------------------------------------------------------------ 3. photos */
    if ($withImages) {
        $finder = new ProductImages();
        $dishes = Product::query()->where('is_ingredient', false)->orderBy('id')->get();
        $ok = 0;
        foreach ($dishes as $p) {
            if (isset(ProductImages::TITLES[$p->name]) === false && $p->category_id === null) { continue; }
            $found = $finder->find($p->name);
            if ($found === null) { $report[] = 'NO PHOTO  '.$p->name; continue; }
            $ok++;
            $report[] = 'photo     '.str_pad($p->name, 26).' <- '.parse_url($found['source'], PHP_URL_HOST);
            if (! $commit) { continue; }
            $path = 'products/'.Str::slug($p->name).'-'.Str::lower(Str::random(6)).'.'.$found['ext'];
            Storage::disk('public')->put($path, $found['bytes']);
            $stored[] = $path;
            $p->forceFill(['image_path' => $path])->save();
            ProductImage::query()->create(['product_id' => $p->id, 'path' => $path, 'alt' => $p->name, 'sort_order' => 0]);
        }
        echo 'photos: '.$ok.' of '.$dishes->count().' products'.PHP_EOL;
        foreach ($report as $line) { echo '  '.$line.PHP_EOL; }
    }

    /* -------------------------------------------------------- 4. summary */
    foreach (['categories', 'products', 'product_images', 'suppliers', 'customers', 'purchase_orders', 'goods_receipts', 'invoices', 'payments', 'expenses', 'stock_movements', 'coupons'] as $t) {
        if (DB::getSchemaBuilder()->hasTable($t)) { echo sprintf('now holds %-18s %d', $t, $countOwn($t)).PHP_EOL; }
    }

    /* ----------------------------------- 5. nobody else's data may have moved */
    $after = $snapshot();
    $moved = [];
    foreach ($before as $t => $n) { if (($after[$t] ?? $n) !== $n) { $moved[] = $t.' '.$n.' -> '.($after[$t] ?? '?'); } }
    if ($moved) {
        echo 'ABORT: another company\'s rows changed, rolling everything back:'.PHP_EOL.'  '.implode(PHP_EOL.'  ', $moved).PHP_EOL;
        throw new \RuntimeException('cross-company change');
    }
    echo 'check passed: no other company\'s row count changed'.PHP_EOL;

    if ($commit) { DB::commit(); echo 'COMMITTED'.PHP_EOL; } else { DB::rollBack(); echo 'ROLLED BACK (dry run)'.PHP_EOL; }
} catch (\Throwable $e) {
    DB::rollBack();
    foreach ($stored as $p) { Storage::disk('public')->delete($p); }
    echo 'FAILED, rolled back: '.substr($e->getMessage(), 0, 400).' @ '.basename($e->getFile()).':'.$e->getLine().PHP_EOL;
} finally {
    Auth::logout();
}
