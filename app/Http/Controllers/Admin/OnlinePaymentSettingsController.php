<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\TenantSetting;
use App\Services\Payments\GatewayManager;
use App\Services\Payments\RazorpayGateway;
use App\Support\ApiResponse;
use App\Support\CurrentTenant;
use App\Support\TenantPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Settings > Online payments: a restaurant's own Razorpay account.
 *
 * ---------------------------------------------------------------------------
 * Whose money
 * ---------------------------------------------------------------------------
 *
 * Until a company saves its own settings here, its guests' online payments go through the platform's gateway (see
 * GatewayManager). Saving its own Razorpay key and secret moves them to the restaurant's own account; "pay at the
 * counter" switches online payment off for it. The screen says which of the three is in force.
 *
 * Gated on `settings.tenants.edit` - the owner-level right to edit the company's own details, which a Tenant Owner
 * holds and a manager does not - and always writes for the signed-in person's own company, never a company named in
 * the request.
 *
 * ---------------------------------------------------------------------------
 * Secrets go in and never come back out
 * ---------------------------------------------------------------------------
 *
 * The key id is public by design and is shown. The secret and the webhook secret are stored encrypted
 * (TenantSetting) and the form only ever says whether they are set; leaving a secret box empty keeps the saved one.
 */
class OnlinePaymentSettingsController extends Controller
{
    private const KEY_FORMAT = '/^rzp_(test|live)_[A-Za-z0-9]{6,40}$/';

    public function __construct(private readonly GatewayManager $gateways) {}

    public function edit(): View
    {
        $tenantId = $this->tenantId();
        $own = TenantPayments::for($tenantId);

        return view('admin.online-payments.settings', [
            'mode' => $own === null ? 'platform' : (($own['gateway'] ?? 'razorpay') === 'razorpay' ? 'own' : 'off'),
            'key' => $own['key'] ?? '',
            'secretSet' => filled($own['secret'] ?? null),
            'webhookSet' => filled($own['webhook_secret'] ?? null),
            'fallback' => (bool) config('payments.platform_fallback', true),
            'webhookUrl' => route('payments.webhook'),
            'live' => $this->gateways->forTenant($tenantId)->isConfigured(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $own = TenantPayments::for($tenantId);

        $data = $request->validate([
            'mode' => ['required', Rule::in(['platform', 'own', 'off'])],
            'razorpay_key' => ['nullable', 'string', 'max:80', 'regex:'.self::KEY_FORMAT],
            'razorpay_secret' => ['nullable', 'string', 'min:10', 'max:120'],
            'razorpay_webhook_secret' => ['nullable', 'string', 'min:8', 'max:120'],
        ], [
            'razorpay_key.regex' => 'The key id looks like rzp_test_XXXXXXXX or rzp_live_XXXXXXXX. Copy it from Razorpay > Settings > API keys.',
        ]);

        if ($data['mode'] === 'platform') {
            if (! config('payments.platform_fallback', true)) {
                return ApiResponse::error('The platform no longer takes payments for restaurants. Add your own Razorpay keys, or switch online payment off.');
            }

            // Forget everything this company saved: it is back on the platform's gateway.
            TenantSetting::put($tenantId, array_fill_keys(TenantPayments::KEYS, null));
            $this->log('platform');

            return ApiResponse::success('Online payments now go through the platform\'s account.');
        }

        if ($data['mode'] === 'off') {
            TenantSetting::put($tenantId, ['payment_gateway' => 'offline']);
            $this->log('off');

            return ApiResponse::success('Online payment is switched off. Guests pay at the counter.');
        }

        // Own account: a key is needed, and a secret the first time.
        $key = ($data['razorpay_key'] ?? null) ?: ($own['key'] ?? null);
        $secret = ($data['razorpay_secret'] ?? null) ?: ($own['secret'] ?? null);

        if (blank($key) || blank($secret)) {
            return ApiResponse::error(
                'Enter your Razorpay key id and secret.',
                array_filter([
                    'razorpay_key' => blank($key) ? ['The key id is required.'] : null,
                    'razorpay_secret' => blank($secret) ? ['The secret is required.'] : null,
                ]),
            );
        }

        $values = ['payment_gateway' => 'razorpay', 'razorpay_key' => $key];

        // A blank secret box means "keep the one saved".
        if (filled($data['razorpay_secret'] ?? null)) {
            $values['razorpay_secret'] = $data['razorpay_secret'];
        }

        if (filled($data['razorpay_webhook_secret'] ?? null)) {
            $values['razorpay_webhook_secret'] = $data['razorpay_webhook_secret'];
        }

        TenantSetting::put($tenantId, $values);
        $this->log('own');

        // Said straight away, so a wrong key is found now and not by a guest at the till.
        $gateway = $this->gateways->forTenant($tenantId);
        $check = $gateway instanceof RazorpayGateway ? $gateway->ping() : ['ok' => false, 'message' => 'Saved.'];

        return $check['ok']
            ? ApiResponse::success('Saved. '.$check['message'].(filled(TenantSetting::get($tenantId, 'razorpay_webhook_secret')) ? '' : ' Add the webhook secret below too, so payments are confirmed even if a guest closes the page.'))
            : ApiResponse::error('Saved, but '.lcfirst($check['message']));
    }

    /** Test what is saved, without changing anything. */
    public function verify(): JsonResponse
    {
        $gateway = $this->gateways->forTenant($this->tenantId());

        if (! $gateway instanceof RazorpayGateway) {
            return ApiResponse::error('This restaurant is not using its own Razorpay account yet.');
        }

        $check = $gateway->ping();

        return $check['ok'] ? ApiResponse::success($check['message']) : ApiResponse::error($check['message']);
    }

    /** The signed-in person's own company; a platform person must pick one first. */
    private function tenantId(): int
    {
        $id = CurrentTenant::id();

        abort_if($id === null, 403, 'Choose a company first: online payment is a restaurant\'s own setting.');

        return $id;
    }

    private function log(string $mode): void
    {
        // The mode only - never a key or a secret.
        ActivityLog::record('settings.online_payment', 'Changed online payment settings (now: '.$mode.')');
    }
}
