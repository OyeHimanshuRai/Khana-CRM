<?php

/*
| One-off, READ-ONLY. Run through `php artisan tinker`. Looks up one owner by e-mail and prints which
| company it is, its plan, its branches and how many rows of each kind that company holds. Nothing is
| written. Used to decide what a clean-up of that one account must (and must not) touch.
*/

use Illuminate\Support\Facades\DB;

$email = 'himanshurai.inbox@gmail.com';

$user = DB::table('users')->where('email', $email)->first(['id', 'name', 'tenant_id', 'current_shop_id']);
if (! $user) { echo 'NO USER with that e-mail'.PHP_EOL; return; }

$tenant = DB::table('tenants')->where('id', $user->tenant_id)->first(['id', 'name', 'code', 'is_active', 'deleted_at']);
echo 'user id='.$user->id.' name='.$user->name.' tenant_id='.$user->tenant_id.' current_shop_id='.$user->current_shop_id.PHP_EOL;
echo 'tenant id='.$tenant->id.' name='.$tenant->name.' code='.$tenant->code.' active='.$tenant->is_active.' deleted_at='.($tenant->deleted_at ?? 'null').PHP_EOL;

$sub = DB::table('subscriptions')->where('tenant_id', $tenant->id)->orderByDesc('id')->first();
if ($sub) {
    $plan = DB::table('plans')->where('id', $sub->plan_id)->value('slug');
    echo 'subscription plan='.$plan.' status='.($sub->status ?? '?').PHP_EOL;
}

$shops = DB::table('shops')->where('tenant_id', $tenant->id)->get(['id', 'code', 'name', 'slug', 'deleted_at']);
foreach ($shops as $s) { echo 'shop id='.$s->id.' code='.$s->code.' name='.$s->name.' slug='.$s->slug.' deleted='.($s->deleted_at ?? 'no').PHP_EOL; }
echo 'users in this company: '.DB::table('users')->where('tenant_id', $tenant->id)->count().PHP_EOL;
foreach (DB::table('users')->where('tenant_id', $tenant->id)->get(['id', 'name']) as $u) { echo '  user '.$u->id.' '.$u->name.PHP_EOL; }

$db = DB::getDatabaseName();
$cols = collect(DB::select('select table_name t, column_name c from information_schema.columns where table_schema = ?', [$db]));
$hasCol = fn ($t, $c) => $cols->contains(fn ($x) => $x->t === $t && $x->c === $c);
$shopIds = $shops->pluck('id')->map(fn ($v) => (int) $v)->all();
$sList = $shopIds ? implode(',', $shopIds) : '0';

echo '--- rows held by this company (tables with at least one row) ---'.PHP_EOL;
foreach ($cols->pluck('t')->unique()->sort() as $t) {
    if (in_array($t, ['tenants', 'migrations'], true)) { continue; }
    $parts = [];
    if ($hasCol($t, 'tenant_id')) { $parts[] = 'COALESCE(`tenant_id` = '.(int) $tenant->id.', 0)'; }
    if ($hasCol($t, 'shop_id')) { $parts[] = 'COALESCE(`shop_id` IN ('.$sList.'), 0)'; }
    if (! $parts) { continue; }
    try {
        $n = DB::table($t)->whereRaw('('.implode(' OR ', $parts).')')->count();
        if ($n) { echo sprintf('%-34s %6d', $t, $n).PHP_EOL; }
    } catch (\Throwable $e) {
        echo 'WARN '.$t.': '.substr($e->getMessage(), 0, 100).PHP_EOL;
    }
}
echo 'disk: '.config('filesystems.default').' storage/app/public writable: '.(int) is_writable(storage_path('app/public')).PHP_EOL;
$ctx = stream_context_create(['http' => ['timeout' => 8, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
echo 'outbound image fetch test: '.(@file_get_contents('https://images.unsplash.com/photo-1546069901-ba9599a7e63c?w=64&q=40', false, $ctx) !== false ? 'ok' : 'blocked').PHP_EOL;
