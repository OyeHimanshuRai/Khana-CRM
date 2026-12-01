<?php

namespace App\Support;

use App\Models\TenantSetting;

/**
 * A restaurant's own online-payment settings (Razorpay), read from `tenant_settings`.
 *
 * Returns null when the company has saved none - which is "use the platform's, as before" to the GatewayManager -
 * and an array once it has: its choice of gateway and its three values.
 */
final class TenantPayments
{
    public const KEYS = ['payment_gateway', 'razorpay_key', 'razorpay_secret', 'razorpay_webhook_secret'];

    /** @return array{gateway: string, key: ?string, secret: ?string, webhook_secret: ?string}|null */
    public static function for(int $tenantId): ?array
    {
        $stored = TenantSetting::for($tenantId);

        $any = false;
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $stored)) {
                $any = true;
            }
        }

        if (! $any) {
            return null;
        }

        return [
            'gateway' => (string) ($stored['payment_gateway'] ?: 'razorpay'),
            'key' => ($stored['razorpay_key'] ?? null) ?: null,
            'secret' => ($stored['razorpay_secret'] ?? null) ?: null,
            'webhook_secret' => ($stored['razorpay_webhook_secret'] ?? null) ?: null,
        ];
    }
}
