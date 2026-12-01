<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * One restaurant's own settings (the `tenant_settings` table), beside the platform's `settings`.
 *
 * ---------------------------------------------------------------------------
 * Not an Eloquent-scoped model, on purpose
 * ---------------------------------------------------------------------------
 *
 * Every read and write names its company: there is no ambient "current tenant" to get wrong, so a Super Admin
 * looking at the all-companies view, a webhook with no session and a guest at a table all ask the same way.
 *
 * ---------------------------------------------------------------------------
 * Secrets are encrypted at rest, and never cached in the clear
 * ---------------------------------------------------------------------------
 *
 * Keys listed in SECRETS go to the database as Laravel-encrypted text (APP_KEY), so a database dump alone is not
 * a company's Razorpay secret. The cache holds the stored (still encrypted) values and decryption happens on read:
 * the cache may be a Redis shared with other apps.
 */
class TenantSetting extends Model
{
    /** Values that are encrypted when stored. */
    public const SECRETS = ['razorpay_secret', 'razorpay_webhook_secret'];

    protected $fillable = ['tenant_id', 'key', 'value'];

    /**
     * Everything stored for a company, decrypted.
     *
     * @return array<string, string|null>
     */
    public static function for(int $tenantId): array
    {
        $stored = Cache::rememberForever(
            self::cacheKey($tenantId),
            fn () => static::query()->where('tenant_id', $tenantId)->pluck('value', 'key')->all(),
        );

        $out = [];

        foreach ($stored as $key => $value) {
            $out[$key] = in_array($key, self::SECRETS, true) ? self::reveal($value) : $value;
        }

        return $out;
    }

    public static function get(int $tenantId, string $key, mixed $default = null): mixed
    {
        $value = self::for($tenantId)[$key] ?? null;

        return $value === null || $value === '' ? $default : $value;
    }

    /** Whether the company has stored anything at all under this key (even an empty value). */
    public static function has(int $tenantId, string $key): bool
    {
        return array_key_exists($key, self::for($tenantId));
    }

    /**
     * Write a batch for one company. A null value removes the key.
     *
     * @param  array<string, string|null>  $values
     */
    public static function put(int $tenantId, array $values): void
    {
        foreach ($values as $key => $value) {
            if ($value === null) {
                static::query()->where('tenant_id', $tenantId)->where('key', $key)->delete();

                continue;
            }

            static::query()->updateOrCreate(
                ['tenant_id' => $tenantId, 'key' => $key],
                ['value' => in_array($key, self::SECRETS, true) && $value !== '' ? Crypt::encryptString($value) : $value],
            );
        }

        static::flush($tenantId);
    }

    public static function flush(int $tenantId): void
    {
        Cache::forget(self::cacheKey($tenantId));
    }

    private static function cacheKey(int $tenantId): string
    {
        return 'tenant-settings.'.$tenantId;
    }

    private static function reveal(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return $stored;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            // A value that cannot be read (the key changed) is treated as not set, never as garbage to send to a provider.
            return null;
        }
    }
}
