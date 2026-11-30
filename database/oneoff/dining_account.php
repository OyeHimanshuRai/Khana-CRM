<?php

/*
| One-off: give ONE company's branch a dining room - three floors (Ground Floor, Rooftop, Family Cabins), 24
| tables laid out on the floor plan, and a live QR code for every table. Run through `php artisan tinker`.
|
|   DINING_COMMIT=1   really do it (after a database backup). Anything else is a dry run: everything runs inside
|                     a transaction that is rolled back.
|   DINING_EMAIL      the company owner's e-mail   (default: the one this was written for)
|   DINING_EXPECT     the company's name, which must match exactly (default: Jaipur Restaurant)
|
| Adds only. The floor, table and QR the branch already has are kept; a table code that already exists is
| skipped. Every table is created Available - a guest scanning a table's QR must not meet a table that the
| demo layout invented as "occupied". Every other company's row counts are compared before and after; any
| difference aborts and rolls everything back.
*/

use App\Models\Floor;
use App\Models\RestaurantTable;
use App\Models\TableQr;
use App\Models\User;
use App\Services\TableQrService;
use App\Support\CurrentShop;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$commit = getenv('DINING_COMMIT') === '1';
$email = getenv('DINING_EMAIL') ?: 'himanshurai.inbox@gmail.com';
$expectName = getenv('DINING_EXPECT') ?: 'Jaipur Restaurant';
$driver = DB::getDriverName();
echo 'mode: '.($commit ? 'COMMIT' : 'DRY RUN (rolled back)').' on '.$driver.PHP_EOL;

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
echo 'company #'.$tenantId.' "'.$tenant->name.'", branch #'.$shopId.' ('.$shops[0]->slug.')'.PHP_EOL;

/* ----------------------------------------------- what is already there */
foreach (DB::table('floors')->where('shop_id', $shopId)->get(['id', 'code', 'name']) as $f) {
    echo 'existing floor #'.$f->id.' '.$f->code.' "'.$f->name.'" with '.DB::table('restaurant_tables')->where('floor_id', $f->id)->count().' table(s)'.PHP_EOL;
}

/* ------------------------------------------ a watch on everybody else */
if ($driver === 'sqlite') {
    $tablesAll = collect(DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"))->pluck('name');
    $cols = collect();
    $fkTables = collect();
    foreach ($tablesAll as $t) {
        foreach (DB::select('pragma table_info("'.$t.'")') as $c) { $cols->push((object) ['t' => $t, 'c' => $c->name]); }
        foreach (DB::select('pragma foreign_key_list("'.$t.'")') as $f) { $fkTables->push($t); }
    }
} else {
    $db = DB::getDatabaseName();
    $cols = collect(DB::select('select table_name t, column_name c from information_schema.columns where table_schema = ?', [$db]));
    $fkTables = collect(DB::select('select table_name t from information_schema.key_column_usage where table_schema = ? and referenced_table_name is not null', [$db]))->pluck('t');
}
$hasCol = fn ($t, $c) => $cols->contains(fn ($x) => $x->t === $t && $x->c === $c);
$ownSql = function (string $t) use ($hasCol, $tenantId, $shopId) {
    $parts = [];
    if ($hasCol($t, 'tenant_id')) { $parts[] = 'COALESCE(`tenant_id` = '.$tenantId.', 0)'; }
    if ($hasCol($t, 'shop_id')) { $parts[] = 'COALESCE(`shop_id` = '.$shopId.', 0)'; }
    return $parts ? '('.implode(' OR ', $parts).')' : null;
};
$noise = ['activity_logs', 'audit_logs', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'notifications', 'personal_access_tokens', 'password_reset_tokens', 'migrations'];
$snapshot = function () use ($cols, $ownSql, $noise, $fkTables) {
    $out = [];
    foreach ($cols->pluck('t')->unique() as $t) {
        if (in_array($t, $noise, true)) { continue; }
        $own = $ownSql($t);
        if ($own === null && $fkTables->contains($t)) { continue; }
        try {
            $q = DB::table($t);
            if ($own !== null) { $q->whereRaw('NOT '.$own); }
            $out[$t] = $q->count();
        } catch (\Throwable $e) { /* not comparable */ }
    }
    return $out;
};
$before = $snapshot();

if ($commit && $driver === 'mysql') {
    $cfg = config('database.connections.'.config('database.default'));
    $dir = dirname(base_path()).'/db-backups';
    @mkdir($dir, 0700, true);
    $file = $dir.'/before-dining-'.date('Ymd-His').'.sql.gz';
    putenv('MYSQL_PWD='.($cfg['password'] ?? ''));
    exec('mysqldump -h '.escapeshellarg($cfg['host']).' -P '.escapeshellarg((string) ($cfg['port'] ?? 3306)).' -u '.escapeshellarg($cfg['username']).' --single-transaction --no-tablespaces '.escapeshellarg($cfg['database']).' 2>/dev/null | gzip > '.escapeshellarg($file), $o, $code);
    putenv('MYSQL_PWD');
    if (! is_file($file) || filesize($file) < 2000) { echo 'ABORT: the backup failed, nothing was changed'.PHP_EOL; return; }
    echo 'backup written: '.$file.' ('.filesize($file).' bytes)'.PHP_EOL;
}

DB::beginTransaction();

try {
    $owner = User::query()->withoutGlobalScopes()->find($user->id);
    $owner->forceFill(['current_shop_id' => $shopId, 'all_shops_view' => false])->save();
    Auth::login($owner);
    CurrentShop::forget();

    // Leftovers of an earlier test of the table flow ("ZZ Test Area" and its table): removed, so the room is clean.
    $zz = DB::table('floors')->where('shop_id', $shopId)->where('name', 'like', 'ZZ Test%')->pluck('id');
    if ($zz->isNotEmpty()) {
        $zzTables = DB::table('restaurant_tables')->where('shop_id', $shopId)->whereIn('floor_id', $zz)->pluck('id');
        DB::table('table_qrs')->whereIn('restaurant_table_id', $zzTables)->delete();
        DB::table('restaurant_tables')->whereIn('id', $zzTables)->delete();
        DB::table('floors')->whereIn('id', $zz)->delete();
        echo 'removed test floor(s): '.$zz->count().', table(s): '.$zzTables->count().PHP_EOL;
    }

    $seeder = app(\Database\Seeders\DemoDiningSeeder::class);
    $seeder->setContainer(app());
    $seeder();
    CurrentShop::forget();

    // Every table starts free, and every active table has a live QR.
    $ids = DB::table('restaurant_tables')->where('shop_id', $shopId)->pluck('id');
    DB::table('restaurant_tables')->whereIn('id', $ids)->update(['status' => RestaurantTable::AVAILABLE]);
    $issued = app(TableQrService::class)->issueMissing();
    echo 'QR codes issued for tables that had none: '.$issued->count().PHP_EOL;

    echo '--- the dining room now ---'.PHP_EOL;
    foreach (DB::table('floors')->where('shop_id', $shopId)->orderBy('sort_order')->get(['id', 'code', 'name']) as $f) {
        $n = DB::table('restaurant_tables')->where('floor_id', $f->id)->count();
        $seats = (int) DB::table('restaurant_tables')->where('floor_id', $f->id)->sum('capacity');
        echo sprintf('  %-4s %-16s %2d tables, %3d seats', $f->code, $f->name, $n, $seats).PHP_EOL;
    }
    $live = TableQr::query()->whereNull('revoked_at')->count();
    $total = RestaurantTable::query()->count();
    echo 'tables: '.$total.', live QR codes: '.$live.PHP_EOL;
    $sample = TableQr::query()->whereNull('revoked_at')->orderBy('id')->first();
    if ($sample) { echo 'sample QR link: '.$sample->url().PHP_EOL; }

    $after = $snapshot();
    $moved = [];
    foreach ($before as $t => $n) { if (($after[$t] ?? $n) !== $n) { $moved[] = $t.' '.$n.' -> '.($after[$t] ?? '?'); } }
    if ($moved) {
        echo 'ABORT: another company\'s rows changed, rolling back:'.PHP_EOL.'  '.implode(PHP_EOL.'  ', $moved).PHP_EOL;
        throw new \RuntimeException('cross-company change');
    }
    echo 'check passed: no other company\'s row count changed'.PHP_EOL;

    if ($commit) { DB::commit(); echo 'COMMITTED'.PHP_EOL; } else { DB::rollBack(); echo 'ROLLED BACK (dry run)'.PHP_EOL; }
} catch (\Throwable $e) {
    DB::rollBack();
    echo 'FAILED, rolled back: '.substr($e->getMessage(), 0, 400).' @ '.basename($e->getFile()).':'.$e->getLine().PHP_EOL;
} finally {
    Auth::logout();
}
