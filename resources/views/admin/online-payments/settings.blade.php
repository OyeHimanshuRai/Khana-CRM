@extends('admin.layouts.app')

@section('title', 'Online payment settings')

@section('content')
    <x-page-header
        title="Online payment settings"
        subtitle="Which Razorpay account your guests' online payments go to"
        :crumbs="['Finance' => null, 'Online Payments' => route('admin.online-payments.index'), 'Settings' => null]"
    >
        <x-slot:actions>
            <a class="btn btn-sm" href="{{ route('admin.online-payments.index') }}"><x-icon name="wallet" :size="15" /> Payments</a>
        </x-slot:actions>
    </x-page-header>

    <div class="card" style="padding:18px; margin-bottom:14px">
        <div class="form-section-title">Right now</div>
        <p class="text-sm" style="margin:0">
            @if ($mode === 'own')
                <span class="badge badge-success">Your own account</span>
                Guests' online payments go to <strong>your</strong> Razorpay account.
            @elseif ($mode === 'off')
                <span class="badge">Off</span> Online payment is switched off. Guests pay at the counter.
            @elseif ($live)
                <span class="badge badge-warning">Platform's account</span>
                Guests' online payments currently go to the <strong>platform's</strong> Razorpay account, not yours.
                Add your own keys below to receive the money directly.
            @else
                <span class="badge">Off</span> No online payment is set up. Guests pay at the counter.
            @endif
        </p>
    </div>

    <form method="POST" action="{{ route('admin.online-payments.settings.update') }}" data-ajax>
        @csrf
        @method('PUT')

        <div class="card" style="padding:18px; margin-bottom:14px">
            <div class="form-section-title">Where should online payments go?</div>

            <label class="check" style="display:block; margin:8px 0">
                <input type="radio" name="mode" value="own" @checked($mode === 'own')>
                <strong>My own Razorpay account</strong> — the money lands in my bank account.
            </label>
            <label class="check" style="display:block; margin:8px 0">
                <input type="radio" name="mode" value="off" @checked($mode === 'off')>
                <strong>No online payment</strong> — guests pay at the counter.
            </label>
            @if ($fallback)
                <label class="check" style="display:block; margin:8px 0">
                    <input type="radio" name="mode" value="platform" @checked($mode === 'platform')>
                    <strong>The platform's account</strong> — as it is today. The platform receives the money.
                </label>
            @endif
        </div>

        <div class="card" style="padding:18px; margin-bottom:14px">
            <div class="form-section-title">Your Razorpay keys</div>

            <p class="text-sm text-muted">
                In your Razorpay dashboard: Settings → API keys → Generate key. Use <code>rzp_test_…</code> keys to try it out and
                <code>rzp_live_…</code> keys for real money. The secret is stored encrypted and is never shown again;
                leave its box empty to keep the one already saved.
            </p>

            <div class="settings-grid">
                <div class="field">
                    <label for="rz-key">Key id</label>
                    <input id="rz-key" type="text" name="razorpay_key" class="form-control" value="{{ $key }}"
                           placeholder="rzp_live_XXXXXXXXXX" autocomplete="off" spellcheck="false">
                </div>
                <div class="field">
                    <label for="rz-secret">Key secret</label>
                    <input id="rz-secret" type="password" name="razorpay_secret" class="form-control" autocomplete="new-password"
                           placeholder="{{ $secretSet ? '•••••••• saved — type to replace' : 'Paste the secret' }}">
                </div>
                <div class="field">
                    <label for="rz-hook">Webhook secret</label>
                    <input id="rz-hook" type="password" name="razorpay_webhook_secret" class="form-control" autocomplete="new-password"
                           placeholder="{{ $webhookSet ? '•••••••• saved — type to replace' : 'The secret you set on the webhook' }}">
                </div>
            </div>

            <p class="text-sm text-muted" style="margin-top:12px">
                <strong>Webhook (recommended).</strong> In Razorpay: Settings → Webhooks → Add. URL:
                <code>{{ $webhookUrl }}</code> · event <code>payment.captured</code> · choose a secret and paste the same one above.
                It confirms a payment even when a guest closes the page right after paying.
            </p>
        </div>

        <div style="display:flex; gap:8px; flex-wrap:wrap">
            <button type="submit" class="btn btn-primary">Save</button>
        </div>
    </form>

    @if ($mode === 'own')
        <form method="POST" action="{{ route('admin.online-payments.settings.verify') }}" data-ajax style="margin-top:10px">
            @csrf
            <button type="submit" class="btn">Test the saved keys</button>
        </form>
    @endif
@endsection
