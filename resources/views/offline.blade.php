<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f97316">
    <title>No connection</title>
    {{--
        Shown by the service worker when a page cannot be fetched. It is cached once and
        carries no data of its own: nothing about orders, tables or stock is ever kept on
        the phone, so what a screen shows is always what the server says right now.
    --}}
    <style>
        :root { color-scheme: light dark; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; min-height: 100dvh; display: grid; place-items: center; padding: 24px;
               font-family: -apple-system, BlinkMacSystemFont, 'Inter', 'Segoe UI', Roboto, Arial, sans-serif;
               background: #faf7f0; color: #3b362f; text-align: center; }
        .card { max-width: 360px; }
        .mark { width: 72px; height: 72px; margin: 0 auto 20px; border-radius: 20px; background: #f97316; display: grid; place-items: center; }
        .mark i { display: block; width: 30px; height: 30px; border: 6px solid #fff; border-radius: 50%; }
        h1 { margin: 0 0 8px; font-size: 22px; }
        p { margin: 0 0 22px; line-height: 1.5; color: #6b645a; }
        button { font: inherit; font-weight: 600; min-height: 46px; padding: 0 28px; border: 0; border-radius: 999px; background: #c2410c; color: #fff; cursor: pointer; }
        @media (prefers-color-scheme: dark) { body { background: #1b221b; color: #f3efe6; } p { color: #b9b1a4; } }
    </style>
</head>
<body>
    <main class="card">
        <div class="mark" aria-hidden="true"><i></i></div>
        <h1>You are offline</h1>
        <p>This screen needs a connection so that it always shows what is happening right now. It will come back by itself once the network does.</p>
        <button type="button" data-reload>Try again</button>
    </main>
    <script @nonce>
        // Go back to where the person was the moment the network returns.
        window.addEventListener('online', function () { location.reload(); });
        document.addEventListener('click', function (e) { if (e.target.closest('[data-reload]')) { location.reload(); } });
    </script>
</body>
</html>
