<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\DeviceToken;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Services\AlertService;
use App\Services\KitchenService;
use App\Support\CurrentShop;
use App\Support\Modules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What the owner's phone app shows: how the day is going, without opening a laptop.
 *
 * ---------------------------------------------------------------------------
 * Read-only, and only what the person may already see
 * ---------------------------------------------------------------------------
 *
 * Each route names an ability (routes/api.php) and the ability names the permission behind the same figure on
 * the website. The dashboard answers with a block only when its own permission and the branch's modules allow
 * it - the same two gates as Admin\DashboardController - so a manager without profit rights gets no profit, and
 * a branch with no tables gets no floor.
 *
 * The figures are computed the way the dashboard computes them (cancelled and draft bills never count) and are
 * deliberately not cached: a stale sales number is worse than a slow one.
 */
class OwnerController extends Controller
{
    public function __construct(
        private readonly AlertService $alerts,
        private readonly KitchenService $kitchen,
    ) {}

    /* ---------------------------------------------------------- dashboard */

    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        $out = ['shop' => CurrentShop::get()?->name, 'as_of' => now()->toIso8601String()];

        if ($this->may($user, 'reports.sales_report.view')) {
            $out['sales'] = $this->salesBlock();
        }

        if ($this->may($user, 'dining.tables.view')) {
            $out['floor'] = $this->floorBlock();
        }

        if ($this->may($user, 'kitchen.tickets.view')) {
            $out['kitchen'] = $this->kitchen->counts();
        }

        $out['unread_alerts'] = Alert::badgeCount($user);

        return response()->json(['data' => $out]);
    }

    /** @return array<string, mixed> */
    private function salesBlock(): array
    {
        $counted = fn () => Invoice::query()->counted();

        $today = (float) $counted()->whereOnDate('invoiced_at', today())->sum('grand_total');
        $yesterday = (float) $counted()->whereOnDate('invoiced_at', today()->subDay())->sum('grand_total');

        return [
            'today' => round($today, 2),
            'today_count' => $counted()->whereOnDate('invoiced_at', today())->count(),
            'yesterday' => round($yesterday, 2),
            'change_percent' => $yesterday > 0 ? round((($today - $yesterday) / $yesterday) * 100, 1) : null,
            'month' => round((float) $counted()->whereBetween('invoiced_at', [today()->startOfMonth(), now()])->sum('grand_total'), 2),
            'open_orders' => Order::query()->whereIn('status', [Order::PENDING, Order::CONFIRMED, Order::PREPARING, Order::READY])->count(),
        ];
    }

    /** @return array<string, int> */
    private function floorBlock(): array
    {
        $byStatus = RestaurantTable::query()->active()
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $floor = ['total' => (int) $byStatus->sum()];

        foreach (array_keys(RestaurantTable::STATUSES) as $status) {
            $floor[$status] = (int) ($byStatus[$status] ?? 0);
        }

        return $floor;
    }

    /* -------------------------------------------------------------- sales */

    /**
     * Day by day, for a chart: `?from=2026-11-01&to=2026-11-30` (default the last seven days, at most 92).
     */
    public function sales(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $to = $request->filled('to') ? Carbon::parse($request->string('to')->toString())->endOfDay() : now()->endOfDay();
        $from = $request->filled('from') ? Carbon::parse($request->string('from')->toString())->startOfDay() : $to->copy()->subDays(6)->startOfDay();

        if ($from->diffInDays($to) > 92) {
            return response()->json(['message' => 'Ask for at most 92 days at a time.', 'errors' => ['to' => ['Ask for at most 92 days at a time.']]], 422);
        }

        $rows = Invoice::query()->counted()
            ->whereBetween('invoiced_at', [$from, $to])
            ->selectRaw('DATE(invoiced_at) as day, COUNT(*) as bills, SUM(grand_total) as total')
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $days = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $row = $rows->get($d->toDateString());
            $days[] = ['date' => $d->toDateString(), 'bills' => (int) ($row->bills ?? 0), 'total' => round((float) ($row->total ?? 0), 2)];
        }

        $total = round(collect($days)->sum('total'), 2);
        $bills = (int) collect($days)->sum('bills');

        $top = InvoiceItem::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.shop_id', CurrentShop::id() ?? 0)
            ->whereNotIn('invoices.status', [Invoice::DRAFT, Invoice::CANCELLED])
            ->whereBetween('invoices.invoiced_at', [$from, $to])
            ->selectRaw('invoice_items.product_name as name, SUM(invoice_items.quantity) as quantity, SUM(invoice_items.line_total) as revenue')
            ->groupBy('invoice_items.product_name')
            ->orderByDesc('revenue')
            ->limit(5)
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'quantity' => (float) $r->quantity, 'revenue' => round((float) $r->revenue, 2)]);

        return response()->json(['data' => [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'total' => $total,
            'bills' => $bills,
            'average_bill' => $bills > 0 ? round($total / $bills, 2) : null,
            'days' => $days,
            'top_dishes' => $top,
        ]]);
    }

    /* ------------------------------------------------------------- alerts */

    public function alerts(Request $request): JsonResponse
    {
        $user = $request->user();

        $rows = Alert::acrossShopsFor($user, min(100, max(1, (int) $request->integer('limit', 30))))
            ->when($request->boolean('unread'), fn ($c) => $c->filter(fn (Alert $a) => ! $a->isRead()));

        return response()->json(['data' => [
            'unread' => Alert::badgeCount($user),
            'items' => $rows->values()->map(fn (Alert $a) => [
                'id' => $a->id,
                'type' => $a->type,
                'level' => $a->level,
                'title' => $a->title,
                'body' => $a->body,
                'shop' => $a->shop?->name,
                'read' => $a->isRead(),
                'at' => $a->created_at?->toIso8601String(),
            ])->all(),
        ]]);
    }

    public function readAlert(Request $request, int $alert): JsonResponse
    {
        $user = $request->user();
        $row = Alert::acrossShopsFor($user, 200)->firstWhere('id', $alert);

        // Not found rather than forbidden: whether somebody else's alert exists is not for a caller to learn.
        if ($row === null) {
            return response()->json(['message' => 'No such notification.'], 404);
        }

        $this->alerts->markRead($row);

        return response()->json(['data' => ['unread' => Alert::badgeCount($user)]]);
    }

    /* -------------------------------------------------------------- staff */

    public function staff(Request $request): JsonResponse
    {
        $shopId = CurrentShop::id() ?? 0;

        $people = User::query()
            ->whereHas('shops', fn ($q) => $q->where('shops.id', $shopId))
            ->where('is_admin', true)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'is_active', 'last_seen_at', 'last_login_at']);

        return response()->json(['data' => $people->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'active' => (bool) $u->is_active,
            'roles' => $u->getRoleNames()->values()->all(),
            'last_seen_at' => $u->last_seen_at?->toIso8601String(),
        ])->all()]);
    }

    /* ------------------------------------------------------------ devices */

    /** Register this phone's Firebase token so the owner's alerts reach it. Re-registering is the same row. */
    public function registerDevice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:500'],
            'label' => ['nullable', 'string', 'max:120'],
        ]);

        $user = $request->user();
        $shopId = CurrentShop::id() ?? $user->current_shop_id ?? CurrentShop::accessibleIds()[0] ?? null;

        if ($shopId === null) {
            return response()->json(['message' => 'No branch to attach this phone to.'], 422);
        }

        DeviceToken::query()->withoutGlobalScopes()->updateOrCreate(
            ['endpoint_hash' => DeviceToken::hashFor($data['token'])],
            [
                'shop_id' => $shopId,
                'user_id' => $user->id,
                'kind' => DeviceToken::FCM,
                'endpoint' => $data['token'],
                'label' => $data['label'] ?? null,
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
                'last_used_at' => now(),
            ],
        );

        return response()->json(['data' => ['registered' => true]]);
    }

    /**
     * Register this phone for Web Push - the way the installed Android app (a Trusted Web Activity, so Chrome)
     * and the home-screen app get an alert with the app closed. Labelled "Owner app", so the notification opens
     * the app's own alerts tab instead of the website's bell (App\Services\AlertPushService).
     */
    public function registerWebPush(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'url:https', 'max:1000'],
            'keys.p256dh' => ['required', 'string', 'max:200'],
            'keys.auth' => ['required', 'string', 'max:100'],
        ]);

        $user = $request->user();
        $shopId = CurrentShop::id() ?? $user->current_shop_id ?? CurrentShop::accessibleIds()[0] ?? null;

        if ($shopId === null) {
            return response()->json(['message' => 'No branch to attach this phone to.'], 422);
        }

        DeviceToken::query()->withoutGlobalScopes()->updateOrCreate(
            ['endpoint_hash' => DeviceToken::hashFor($data['endpoint'])],
            [
                'shop_id' => $shopId,
                'user_id' => $user->id,
                'kind' => DeviceToken::WEB_PUSH,
                'endpoint' => $data['endpoint'],
                'p256dh' => $data['keys']['p256dh'],
                'auth' => $data['keys']['auth'],
                'label' => DeviceToken::OWNER_APP_LABEL,
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
                'last_used_at' => now(),
            ],
        );

        return response()->json(['data' => ['registered' => true]]);
    }

    public function unregisterWebPush(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1000']]);

        DeviceToken::query()->withoutGlobalScopes()
            ->where('endpoint_hash', DeviceToken::hashFor($data['endpoint']))
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json(['data' => ['registered' => false]]);
    }

    /** Stop notifying this phone. Only the signed-in person's own row can be removed. */
    public function unregisterDevice(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:500']]);

        DeviceToken::query()->withoutGlobalScopes()
            ->where('endpoint_hash', DeviceToken::hashFor($data['token']))
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json(['data' => ['registered' => false]]);
    }

    private function may(User $user, string $permission): bool
    {
        return Modules::allows($permission) && $user->can($permission);
    }
}
