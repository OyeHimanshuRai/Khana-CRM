@extends('admin.layouts.app')

@section('title', 'Company Settings')

@section('content')
    <x-page-header
        title="Company Settings"
        subtitle="Identity, contact details and integration keys used across the app."
        :crumbs="['Settings' => null, 'General' => null]"
    />

    {{--
        One tab per section, driven by tabs.js. Which tab is open is kept in
        the URL hash, so a section is linkable and survives a reload.

        Without JavaScript the panels are never hidden and the screen reads
        as one long form - see the [data-tabs-ready] rules in theme.css.
    --}}
    <div class="tabs" role="tablist" aria-label="Settings sections" data-tabs="settings">
        @foreach ($sections as $key => $section)
            <button type="button" class="tab" role="tab"
                    id="tab-{{ $key }}"
                    data-tab="{{ $key }}"
                    aria-controls="panel-{{ $key }}"
                    aria-selected="{{ $loop->first ? 'true' : 'false' }}">
                <x-icon :name="$section['icon'] ?? 'settings'" :size="15" />
                <span>{{ $section['label'] }}</span>
            </button>
        @endforeach
    </div>

    <div data-tab-panels="settings">
        @foreach ($sections as $key => $section)
            @php $hasFiles = collect($section['fields'])->contains(fn ($f) => ($f['type'] ?? null) === 'image'); @endphp

            <div class="tab-panel" role="tabpanel" id="panel-{{ $key }}"
                 aria-labelledby="tab-{{ $key }}" data-tab-panel="{{ $key }}">

                {{--
                    One form per section, each data-ajax. Saving is per section
                    on purpose: a validation failure in Mail must not throw away
                    unsaved edits in SEO.

                    Fields, labels, types and rules all come from
                    config/company_settings.php - see App\Support\CompanySettings.
                --}}
                <form method="POST" action="{{ route('admin.settings.company.update', $key) }}"
                      @if ($hasFiles) enctype="multipart/form-data" @endif
                      data-ajax data-settings-section="{{ $key }}">
                    @csrf
                    @method('PUT')

                    <div class="card" style="border-top-width:0">
                        <div class="card-header">
                            <div>
                                <div class="card-title">{{ $section['label'] }}</div>
                                @if (! empty($section['hint']))
                                    <div class="text-xs text-muted">{{ $section['hint'] }}</div>
                                @endif
                            </div>

                            @allows('settings.general.edit')
                                <button type="submit" class="btn btn-primary btn-sm">Save</button>
                            @endallows
                        </div>

                        <div class="card-body">
                            {{--
                                The one thing a payment provider needs from us
                                rather than the other way round, and the one
                                nobody can guess: the URL to point the webhook
                                at. Shown here because this is the screen
                                somebody is on while they have the provider's
                                dashboard open in the next tab.
                            --}}
                            @if ($key === 'payments')
                                <div class="dash-alert is-info" style="margin-bottom:12px">
                                    <x-icon name="globe" :size="17" />
                                    <span class="dash-alert-text">
                                        Webhook URLs - add <strong>both</strong> in Razorpay, Settings, Webhooks, with the
                                        <strong>same secret</strong> (the one you put in the field below) and only the
                                        <strong>payment.captured</strong> event ticked:
                                        <span style="display:block;margin-top:6px">
                                            Plan payments (restaurants paying for their plan) -
                                            <code>{{ route('billing.webhook') }}</code>
                                        </span>
                                        <span style="display:block">
                                            Table payments (guests paying at a table) -
                                            <code>{{ route('payments.webhook') }}</code>
                                        </span>
                                        <span class="text-xs text-muted" style="display:block;margin-top:6px">
                                            Without a webhook, a payment still settles when the customer's browser reports it; the
                                            webhook is the backup for a phone that died mid-payment, which would otherwise leave an
                                            unsettled table or a plan that was paid for but not started.
                                        </span>
                                    </span>
                                </div>
                            @endif

                            <div class="settings-grid">
                                @foreach ($section['fields'] as $name => $field)
                                    <x-setting-field
                                        :name="$name"
                                        :field="$field"
                                        :value="$values[$name] ?? null"
                                        :file-url="$files[$name] ?? null"
                                        :has-secret="$filledSecrets->contains($name)"
                                        :remove-url="route('admin.settings.company.file.destroy', [$key, $name])"
                                    />
                                @endforeach
                            </div>
                        </div>

                        @allows('settings.general.edit')
                            <div class="card-footer" style="display:flex;justify-content:flex-end">
                                <button type="submit" class="btn btn-primary btn-sm">
                                    Save {{ $section['label'] }}
                                </button>
                            </div>
                        @endallows
                    </div>
                </form>

                @if ($key === 'mail')
                    @allows('settings.general.edit')
                        {{-- A separate form: nesting it in the one above would send the
                             test address along with the mail settings. Save first, then test. --}}
                        <form method="POST" action="{{ route('admin.settings.company.test-mail') }}" data-ajax>
                            @csrf
                            <div class="card" style="margin-top:12px">
                                <div class="card-header">
                                    <div>
                                        <div class="card-title">Send test email</div>
                                        <div class="text-xs text-muted">Uses the settings saved above. Save them first.</div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                                        <input type="email" name="email" class="form-control" required maxlength="190"
                                               style="flex:1;min-width:220px"
                                               value="{{ auth()->user()->email }}" placeholder="you@example.com"
                                               aria-label="Send the test email to">
                                        <button type="submit" class="btn btn-primary btn-sm">Send test email</button>
                                    </div>
                                </div>
                            </div>
                        </form>
                    @endallows
                @endif
            </div>
        @endforeach
    </div>
@endsection
