<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\ShopScope;
use App\Support\CurrentShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * One in-app notification (SRS 15).
 *
 * Named `alerts` rather than `notifications` because Laravel reserves that
 * table for DatabaseNotification, whose shape - a uuid key and an untyped JSON
 * payload - cannot be filtered by shop, grouped by kind or deduplicated across
 * a scheduler run. All three are things SRS 15 needs. See the migration.
 *
 * Two ways an alert is addressed, and both are real:
 *
 *     user_id set    for one person - "your job order was approved"
 *     `can` set      for whoever holds a permission at that branch, which is
 *                    how SRS 15's own table actually reads: "Low stock ->
 *                    Branch Admin / Warehouse" is a role, not a person, and
 *                    addressing it to whoever happened to be on shift would
 *                    hide it from the person who came in next.
 */
class Alert extends Model
{
    use BelongsToShop;

    /* One key per row of SRS 15's notification table. */
    public const LOW_STOCK = 'low_stock';

    public const PAYMENT_RECEIVED = 'payment_received';

    public const INVOICE_GENERATED = 'invoice_generated';

    public const DAY_CLOSE_PENDING = 'day_close_pending';

    /** A sitting nobody ever closed - see AlertService::stuckSittings(). */
    public const TABLE_STUCK = 'table_stuck';

    public const SECURITY = 'security';

    /* Raised by EventNotifier, as they happen rather than by a sweep. */

    /** A guest's ticket - QR, storefront or API. */
    public const ORDER_PLACED = 'order_placed';

    /** A guest at a table pressed "Call a waiter". */
    public const SERVICE_CALL = 'service_call';

    /** A guest at a table pressed "Ask for the bill". */
    public const BILL_REQUEST = 'bill_request';

    /** The kitchen finished a table's ticket: the floor's cue to carry it out. */
    public const ORDER_READY = 'order_ready';

    public const FEEDBACK = 'feedback';

    // A guest booked a table online.
    public const RESERVATION = 'reservation';

    /** Platform-only: a business signed itself up. */
    public const SIGNUP = 'signup';

    /** Platform-only: a business paid for its plan. */
    public const SUBSCRIPTION_PAID = 'subscription_paid';

    /** Platform-only: a lead from the landing page's demo form. */
    public const DEMO_REQUEST = 'demo_request';

    /** Platform-only: a lapsed business asked to renew, where nothing is paid online. */
    public const RENEWAL_REQUEST = 'renewal_request';

    /** Platform-only: a customer entered a license key and is waiting for approval. */
    public const LICENSE_REQUEST = 'license_request';

    /**
     * What the platform's own people (the Super Admins) are told: the business itself - who signed up,
     * who paid, who wrote to support, who asked to renew. Never what happens inside a customer's restaurant
     * (its orders, its stock, its till): that is the restaurant's own news, for its own staff.
     *
     * @var array<int, string>
     */
    public const PLATFORM_TYPES = [self::SIGNUP, self::SUBSCRIPTION_PAID, self::DEMO_REQUEST, self::RENEWAL_REQUEST, self::LICENSE_REQUEST];

    /** @var array<string, array{label: string, icon: string}> */
    public const TYPES = [
        self::LOW_STOCK => ['label' => 'Low stock', 'icon' => 'package'],
        self::PAYMENT_RECEIVED => ['label' => 'Payment received', 'icon' => 'wallet'],
        self::INVOICE_GENERATED => ['label' => 'Invoice raised', 'icon' => 'file'],
        self::DAY_CLOSE_PENDING => ['label' => 'Day close pending', 'icon' => 'wallet'],
        self::TABLE_STUCK => ['label' => 'Table still open', 'icon' => 'users'],
        self::SECURITY => ['label' => 'Security', 'icon' => 'shield'],
        self::ORDER_PLACED => ['label' => 'New order', 'icon' => 'cart'],
        self::ORDER_READY => ['label' => 'Order ready to serve', 'icon' => 'bell'],
        self::SERVICE_CALL => ['label' => 'Table calling a waiter', 'icon' => 'bell'],
        self::BILL_REQUEST => ['label' => 'Table wants the bill', 'icon' => 'wallet'],
        self::FEEDBACK => ['label' => 'Guest feedback', 'icon' => 'star'],
        self::RESERVATION => ['label' => 'Table booking', 'icon' => 'calendar'],
        self::SIGNUP => ['label' => 'New sign-up', 'icon' => 'user-plus'],
        self::SUBSCRIPTION_PAID => ['label' => 'Plan payment', 'icon' => 'wallet'],
        self::DEMO_REQUEST => ['label' => 'Support request', 'icon' => 'phone'],
        self::RENEWAL_REQUEST => ['label' => 'Renewal request', 'icon' => 'wallet'],
        self::LICENSE_REQUEST => ['label' => 'License approval', 'icon' => 'shield'],
    ];

    /* Written by AlertService alone. */
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /* --------------------------------------------------------- relations */

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    /* ------------------------------------------------------------ scopes */

    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }

    public function scopeOfType(Builder $query, ?string $type): Builder
    {
        return blank($type) ? $query : $query->where('type', $type);
    }

    /**
     * The alerts one person should actually see.
     *
     * Addressed to them, or unaddressed and gated on a permission they hold.
     * The permission check is done in PHP against the user's own rights rather
     * than in SQL, because that is where the answer lives - and the list is
     * small enough that filtering after the fetch costs nothing.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query
            // A Super Admin's bell is the platform's, not any restaurant's (see PLATFORM_TYPES).
            ->when($user->isSuperAdmin(), fn (Builder $q) => $q->whereIn('type', self::PLATFORM_TYPES))
            ->where(fn (Builder $q) => $q
                ->where('user_id', $user->getKey())
                ->orWhereNull('user_id'))
            ->where(fn (Builder $q) => $q
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', now()));
    }

    /* --------------------------------------------------------- behaviour */

    public function isRead(): bool
    {
        return $this->read_at !== null;
    }

    /**
     * Whether this user is allowed to see it.
     *
     * The half of visibleTo() that cannot be expressed in SQL. Called on the
     * fetched rows; an alert with no `can` is for everybody at the branch.
     */
    public function isVisibleTo(User $user): bool
    {
        // The same rule as the scope above, for the rows already fetched and for the push devices.
        if ($user->isSuperAdmin() && ! in_array($this->type, self::PLATFORM_TYPES, true)) {
            return false;
        }

        if ($this->user_id !== null && (int) $this->user_id !== (int) $user->getKey()) {
            return false;
        }

        return blank($this->can) || $user->can($this->can);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type]['label'] ?? Str::headline($this->type);
    }

    public function icon(): string
    {
        return self::TYPES[$this->type]['icon'] ?? 'bell';
    }

    /**
     * What the bell says out loud, in each language it speaks.
     *
     * Short on purpose. A voice reading "POS/MAIN/2026/00034 raised for
     * 1,560.00" across a kitchen is noise; "New order, Table 4" is the part
     * somebody needs while their hands are full. The detail is on screen.
     *
     * @return array{en: string, hi: string}
     */
    public function spoken(): array
    {
        // Titles EventNotifier writes as "<what> · <where>".
        $where = Str::contains($this->title, '·') ? trim(Str::afterLast($this->title, '·')) : '';
        $whereHi = str_replace(['Table', 'Delivery', 'Takeaway', 'Online'], ['टेबल', 'डिलीवरी', 'टेकअवे', 'ऑनलाइन'], $where);

        return match ($this->type) {
            self::ORDER_PLACED => [
                'en' => trim('New order, '.$where, ', '),
                'hi' => trim('नया ऑर्डर, '.$whereHi, ', '),
            ],
            self::RESERVATION => [
                'en' => 'New table booking',
                'hi' => 'नई टेबल बुकिंग आई है',
            ],
            self::FEEDBACK => [
                'en' => 'New guest feedback',
                'hi' => 'नया फ़ीडबैक आया है',
            ],
            self::SIGNUP => [
                'en' => 'New sign up',
                'hi' => 'नया साइन अप हुआ है',
            ],
            self::SUBSCRIPTION_PAID => [
                'en' => 'Plan payment received',
                'hi' => 'प्लान का भुगतान मिला',
            ],
            self::DEMO_REQUEST => [
                'en' => 'New support request',
                'hi' => 'नई सपोर्ट रिक्वेस्ट आई है',
            ],
            self::RENEWAL_REQUEST => [
                'en' => 'A business asked to renew',
                'hi' => 'प्लान रिन्यू करने की रिक्वेस्ट आई है',
            ],
            self::LICENSE_REQUEST => [
                'en' => 'A license is waiting for approval',
                'hi' => 'एक लाइसेंस अप्रूवल का इंतज़ार कर रहा है',
            ],
            self::PAYMENT_RECEIVED => [
                'en' => 'Payment received',
                'hi' => 'भुगतान मिला',
            ],
            self::INVOICE_GENERATED => [
                'en' => 'New bill raised',
                'hi' => 'नया बिल बना',
            ],
            self::LOW_STOCK => [
                'en' => 'Stock is running low',
                'hi' => 'स्टॉक कम हो रहा है',
            ],
            self::DAY_CLOSE_PENDING => [
                'en' => 'Day close is pending',
                'hi' => 'डे क्लोज़ बाकी है',
            ],
            self::SERVICE_CALL => [
                'en' => trim('Waiter wanted, '.$where, ', '),
                'hi' => trim('वेटर चाहिए, '.$whereHi, ', '),
            ],
            self::BILL_REQUEST => [
                'en' => trim('Bill please, '.$where, ', '),
                'hi' => trim('बिल चाहिए, '.$whereHi, ', '),
            ],
            self::ORDER_READY => [
                'en' => trim('Order ready, '.$where, ', '),
                'hi' => trim('ऑर्डर तैयार है, '.$whereHi, ', '),
            ],
            self::TABLE_STUCK => [
                'en' => 'A table is still open',
                'hi' => 'एक टेबल अभी भी खुली है',
            ],
            self::SECURITY => [
                'en' => 'Security alert',
                'hi' => 'सुरक्षा चेतावनी',
            ],
            default => ['en' => $this->typeLabel(), 'hi' => $this->typeLabel()],
        };
    }

    /**
     * The unread count for the header bell.
     *
     * Scoped to the branch in context and filtered by what this user may see,
     * so the number always agrees with the list that opens beneath it - a
     * count that does not match what you then find is worse than no count.
     */
    public static function badgeCount(User $user): int
    {
        return static::query()
            ->unread()
            ->visibleTo($user)
            ->get(['id', 'user_id', 'can'])
            ->filter(fn (self $alert) => $alert->isVisibleTo($user))
            ->count();
    }

    /**
     * Recent alerts for the bell, newest first.
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function recentFor(User $user, int $limit = 15)
    {
        return static::query()
            ->visibleTo($user)
            ->orderByDesc('created_at')
            ->limit($limit * 2)
            ->get()
            ->filter(fn (self $alert) => $alert->isVisibleTo($user))
            ->take($limit)
            ->values();
    }

    /**
     * Every branch this user can reach, not only the selected one.
     *
     * The bell is the one place a branch-scoped default is wrong: a manager
     * covering three shops needs to know that one of them is out of stock
     * without having to switch into it to find out.
     */
    public static function acrossShopsFor(User $user, int $limit = 15)
    {
        /*
         | The pivot, not a permission - which shops a person may reach is data
         | (docs/ERP-OVERVIEW section 1). An empty list has to stay empty rather
         | than becoming "no filter", so it falls back to an id nothing matches.
         */
        $shopIds = CurrentShop::accessibleIds() ?: [0];

        return static::withoutGlobalScope(ShopScope::class)
            ->whereIn('shop_id', $shopIds)
            ->visibleTo($user)
            ->with('shop')
            ->orderByDesc('created_at')
            ->limit($limit * 2)
            ->get()
            ->filter(fn (self $alert) => $alert->isVisibleTo($user))
            ->take($limit)
            ->values();
    }
}
