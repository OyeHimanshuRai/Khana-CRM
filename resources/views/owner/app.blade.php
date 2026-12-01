<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#f97316">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Owner">
    <title>RestroOne Owner</title>
    <link rel="manifest" href="{{ route('owner.manifest') }}">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ route('staff.icon', 192) }}">
    <link rel="apple-touch-icon" href="{{ route('staff.icon', 180) }}">
    <link rel="stylesheet" href="{{ asset('assets/css/owner-app.css') }}?v={{ filemtime(public_path('assets/css/owner-app.css')) }}">
</head>
<body>
    {{-- Everything inside #app is drawn by owner-app.js from the API (/api/v1). Without JavaScript there is nothing to show. --}}
    <div id="app" data-api="{{ url('/api/v1') }}" data-sign-in="{{ route('login') }}"
         @if (app(\App\Services\PushService::class)->isEnabled()) data-push-key="{{ config('push.vapid.public_key') }}" @endif>
        <noscript><p class="oa-center">This app needs JavaScript.</p></noscript>
    </div>
    <script src="{{ asset('assets/js/owner-app.js') }}?v={{ filemtime(public_path('assets/js/owner-app.js')) }}"></script>
</body>
</html>
