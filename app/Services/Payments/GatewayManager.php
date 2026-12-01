<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Models\PaymentIntent;
use App\Models\Shop;
use App\Support\CurrentTenant;
use App\Support\TenantPayments;
use RuntimeException;

/**
 * Which gateway is in use (§11).
 *
 * Resolved once and remembered, because a request that asked twice and got two
 * different answers - a screen rendering one provider's button and the
 * callback verifying against another's secret - is a bug nobody would find.
 *
 * Deliberately not a Laravel Manager subclass. This picks one of two or three
 * fixed classes from config; inheriting a driver framework to do that would be
 * more machinery than the thing it configures.
 */
class GatewayManager
{
    /** A gateway a test put in place: used for everybody. */
    private ?PaymentGateway $forced = null;

    /**
     * The gateway for the restaurant in context: a signed-in person's company, or the company a guest at a table or
     * on a storefront is standing in (CurrentTenant::pinForGuest). With neither (a Super Admin looking at every
     * company at once, a console command) it is the platform's own default.
     */
    public function gateway(): PaymentGateway
    {
        return $this->forTenant(CurrentTenant::id() ?? CurrentTenant::guestId());
    }

    /**
     * The gateway a company takes money through.
     *
     * 1. A company that has saved its own online-payment settings (Settings > Online payments) uses those and only
     *    those: its own Razorpay account, or "pay at the counter" if it switched online payment off. Its guests'
     *    money never goes to anybody else's account.
     * 2. A company that has saved nothing falls back to the platform's gateway - how it has always been - for as
     *    long as `payments.platform_fallback` is on. Switch it off and a company without its own keys takes no
     *    online payment at all.
     */
    public function forTenant(?int $tenantId): PaymentGateway
    {
        if ($this->forced !== null) {
            return $this->forced;
        }

        /*
         * Not remembered here: the company's settings are cached (and that cache is cleared when they are saved), and
         * a queue worker keeps this object for days - a remembered gateway would go on using keys an owner had
         * already replaced.
         */
        return $this->resolveFor($tenantId);
    }

    /** The gateway for the company that owns a branch - what a payment attempt is judged by. */
    public function forShop(?int $shopId): PaymentGateway
    {
        return $this->forTenant($shopId === null ? null : $this->tenantOfShop($shopId));
    }

    public function forIntent(PaymentIntent $intent): PaymentGateway
    {
        return $this->forShop($intent->shop_id !== null ? (int) $intent->shop_id : null);
    }

    /** Whether this company has its own gateway settings saved (as opposed to riding on the platform's). */
    public function hasOwnSettings(int $tenantId): bool
    {
        return TenantPayments::for($tenantId) !== null;
    }

    private function resolveFor(?int $tenantId): PaymentGateway
    {
        $own = $tenantId === null ? null : TenantPayments::for($tenantId);

        if ($own !== null) {
            if (($own['gateway'] ?? 'razorpay') !== 'razorpay') {
                return new OfflineGateway();
            }

            $config = array_merge((array) config('payments.gateways.razorpay'), [
                'key' => $own['key'],
                'secret' => $own['secret'],
                'webhook_secret' => $own['webhook_secret'],
            ]);

            $gateway = new RazorpayGateway($config);

            return $gateway->isConfigured() ? $gateway : new OfflineGateway();
        }

        if (! config('payments.platform_fallback', true) && $tenantId !== null) {
            return new OfflineGateway();
        }

        return $this->make((string) config('payments.gateway', 'offline'));
    }

    private function tenantOfShop(int $shopId): ?int
    {
        $tenantId = Shop::query()->withoutGlobalScopes()->whereKey($shopId)->value('tenant_id');

        return $tenantId === null ? null : (int) $tenantId;
    }

    private ?RazorpayGateway $platform = null;

    /**
     * The platform's own gateway, for restaurants paying for a plan.
     *
     * Never the restaurant's gateway above: that account receives a
     * restaurant's guests' money, and a subscription fee must not land there.
     */
    public function platform(): RazorpayGateway
    {
        return $this->platform ??= new RazorpayGateway((array) config('payments.platform'));
    }

    /** For tests that need a gateway with known credentials. */
    public function swapPlatform(RazorpayGateway $gateway): void
    {
        $this->platform = $gateway;
    }

    /** True when this outlet can actually take money online. */
    public function isLive(): bool
    {
        return $this->gateway()->isConfigured();
    }

    public function isLiveForShop(?int $shopId): bool
    {
        return $this->forShop($shopId)->isConfigured();
    }

    /**
     * Build one by name, falling back rather than failing.
     *
     * A typo in PAYMENT_GATEWAY should mean "no online payment tonight", not
     * a five-hundred on the guest's menu. The misconfiguration is reported so
     * somebody finds it; the restaurant keeps trading.
     */
    private function make(string $name): PaymentGateway
    {
        $config = config('payments.gateways.'.$name);

        if (! is_array($config)) {
            report(new RuntimeException("No payment gateway is configured as \"{$name}\"."));

            return new OfflineGateway();
        }

        return match ($config['driver'] ?? $name) {
            'razorpay' => new RazorpayGateway($config),
            'offline' => new OfflineGateway(),
            default => $this->unknown($name),
        };
    }

    private function unknown(string $name): PaymentGateway
    {
        report(new RuntimeException("Payment gateway \"{$name}\" has no driver."));

        return new OfflineGateway();
    }

    /** For tests and for a console command that needs a named one. */
    public function swap(PaymentGateway $gateway): void
    {
        $this->forced = $gateway;
    }
}
