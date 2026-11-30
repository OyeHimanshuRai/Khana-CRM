<?php

/*
| One-off: give ONE restaurant three working staff logins (Kitchen Staff, Captain / Waiter, Cashier) and make sure
| every dish goes to a kitchen station. Run through `php artisan tinker`.
|
|   STAFF_COMMIT=1   really do it (after a database backup). Anything else is a dry run, rolled back.
|   STAFF_SLUG       the branch's address name        (default: jaipur-restaurant)
|   STAFF_EXPECT     the company's name, exact match  (default: Jaipur Restaurant)
|
| The logins use the owner's own mailbox with a "+role" tag (name+kitchen@domain), which mail providers that
| support it deliver to the same inbox. Their passwords are random and are NOT printed anywhere: each person (or
| the owner) sets one through the sign-in page's "Forgot password" link. Nothing secret is written to this
| repository or to the run log. Existing accounts are left alone. Every other company's row counts are compared
| before and after; any difference aborts and rolls everything back.
*/

use App\Models\Category;
use App\Models\KitchenStation;
use App\Models\Product;
use Spatie\Permission\Models\Role;
use App\Models\User;
use App\Support\CurrentShop;
use App\Support\PlanAccess;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

$commit = getenv('STAFF_COMMIT') === '1';
$slug = getenv('STAFF_SLUG') ?: 'jaipur-restaurant';
$expectName = getenv('STAFF_EXPECT') ?: 'Jaipur Restaurant';
$driver = DB::getDriverName();
echo 'mode: '.($commit ? 'COMMIT' : 'DRY RUN (rolled back)').' on '.$driver.PHP_EOL;

/* ------------------------------------------------------------------ guards */
$shop = DB::table('shops')->where('slug', $slug)->whereNull('deleted_at')->first(['id', 'tenant_id', 'name']);
if (! $shop) { echo 'ABORT: no such branch'.PHP_EOL; return; }
$tenant = DB::table('tenants')->where('id', $shop->tenant_id)->first(['id', 'name', 'code', 'deleted_at']);
if (! $tenant || $tenant->deleted_at !== null || $tenant->code === 'MAIN' || $tenant->name !== $expectName) {
    echo 'ABORT: the branch belongs to "'.($tenant->name ?? '?').'", not "'.$expectName.'" (or it is the in-house company)'.PHP_EOL;
    return;
}
$shopId = (int) $shop->id;
$tenantId = (int) $tenant->id;
if (DB::table('shops')->where('tenant_id', $tenantId)->whereNull('deleted_at')->count() !== 1) { echo 'ABORT: expected exactly one branch'.PHP_EOL; return; }
$owner = DB::table('users')->where('tenant_id', $tenantId)->where('is_admin', 1)->orderBy('id')->first(['id', 'email', 'name']);
if (! $owner || ! str_contains($owner->email, '@') || str_contains(explode('@', $owner->email)[0], '+')) { echo 'ABORT: cannot derive staff addresses from the owner\'s'.PHP_EOL; return; }
[$local, $domain] = explode('@', $owner->email, 2);
echo 'company #'.$tenantId.' "'.$tenant->name.'", branch #'.$shopId.', owner user #'.$owner->id.PHP_EOL;

/* --------------------------------------------------------- watch the others */
if ($driver === 'sqlite') {
    $names = collect(DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"))->pluck('name');
    $cols = collect(); $fkTables = collect();
    foreach ($names as $t) {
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
// Roles and permissions belong to the platform's tables; assigning a role writes one link row there.
$linkTables = ['model_has_roles', 'model_has_permissions'];
$snapshot = function () use ($cols, $ownSql, $noise, $fkTables, $linkTables) {
    $out = [];
    foreach ($cols->pluck('t')->unique() as $t) {
        if (in_array($t, $noise, true) || in_array($t, $linkTables, true)) { continue; }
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
    $file = $dir.'/before-staff-'.date('Ymd-His').'.sql.gz';
    putenv('MYSQL_PWD='.($cfg['password'] ?? ''));
    exec('mysqldump -h '.escapeshellarg($cfg['host']).' -P '.escapeshellarg((string) ($cfg['port'] ?? 3306)).' -u '.escapeshellarg($cfg['username']).' --single-transaction --no-tablespaces '.escapeshellarg($cfg['database']).' 2>/dev/null | gzip > '.escapeshellarg($file), $o, $code);
    putenv('MYSQL_PWD');
    if (! is_file($file) || filesize($file) < 2000) { echo 'ABORT: the backup failed, nothing was changed'.PHP_EOL; return; }
    echo 'backup written: '.$file.' ('.filesize($file).' bytes)'.PHP_EOL;
}

DB::beginTransaction();

try {
    $ownerModel = User::query()->withoutGlobalScopes()->find($owner->id);
    $ownerModel->forceFill(['current_shop_id' => $shopId, 'all_shops_view' => false])->save();
    Auth::login($ownerModel);
    CurrentShop::forget();
    Mail::fake();
    Notification::fake();

    /* ---------------------------------------------------------- the logins */
    $people = [
        ['tag' => 'kitchen', 'name' => 'Kitchen Staff', 'role' => 'Kitchen Staff'],
        ['tag' => 'captain', 'name' => 'Captain', 'role' => 'Captain / Waiter'],
        ['tag' => 'cashier', 'name' => 'Cashier', 'role' => 'Cashier'],
    ];
    foreach ($people as $p) {
        $email = $local.'+'.$p['tag'].'@'.$domain;
        $role = Role::query()->where('name', $p['role'])->first();
        if (! $role) { throw new \RuntimeException('the role "'.$p['role'].'" does not exist for this company'); }

        $exists = User::query()->withoutGlobalScopes()->where('email', $email)->first();
        if ($exists) { echo 'login '.$p['role'].': already exists (user #'.$exists->id.'), left as it is'.PHP_EOL; continue; }

        if (! PlanAccess::canAddUser($tenantId)) { throw new \RuntimeException('the plan has no room for another user'); }

        $u = new User(['name' => $p['name'], 'email' => $email, 'password' => Str::random(48), 'is_admin' => true, 'is_active' => true]);
        $u->tenant_id = $tenantId;
        $u->email_verified_at = now();
        $u->save();
        $u->assignRole($role);
        $u->shops()->syncWithoutDetaching([$shopId => ['is_default' => true]]);
        $u->forceFill(['current_shop_id' => $shopId, 'all_shops_view' => false])->save();
        echo 'login created: '.str_pad($p['role'], 18).' -> '.$local.'+'.$p['tag'].'@(owner\'s mailbox)'.PHP_EOL;
    }

    /* ----------------------------------------------------- kitchen stations */
    CurrentShop::forget();
    $stations = KitchenStation::query()->active()->orderBy('sort_order')->get()->keyBy('name');
    echo 'stations: '.$stations->keys()->implode(', ').PHP_EOL;
    $main = $stations->get('Main Kitchen') ?? $stations->first(fn ($s) => $s->is_default);
    $tandoor = $stations->get('Tandoor');

    if ($main) {
        $n = 0;
        foreach (['Snacks & Chaat', 'Soups', 'Chinese'] as $name) {
            $n += Category::query()->where('name', $name)->whereNull('kitchen_station_id')->update(['kitchen_station_id' => $main->id]);
        }
        echo 'categories sent to '.$main->name.': '.$n.PHP_EOL;
    }
    if ($tandoor) {
        $n = Product::query()->whereIn('name', ['Paneer Tikka', 'Chicken Tikka', 'Tandoori Chicken', 'Hara Bhara Kebab', 'Dahi Ke Kebab'])
            ->whereNull('kitchen_station_id')->update(['kitchen_station_id' => $tandoor->id]);
        echo 'tandoori dishes sent to '.$tandoor->name.': '.$n.PHP_EOL;
    }

    echo '--- staff on the books now ---'.PHP_EOL;
    foreach (User::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)->orderBy('id')->get() as $u) {
        echo '  #'.$u->id.' '.str_pad($u->name, 16).' '.$u->roles->pluck('name')->implode(', ').PHP_EOL;
    }

    /* -------------------------------------------------------- the others */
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
