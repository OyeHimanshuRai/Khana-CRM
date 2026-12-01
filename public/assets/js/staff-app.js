/*
|------------------------------------------------------------------------------
| The staff app: install it, and get its notifications
|------------------------------------------------------------------------------
|
| Three things, all optional and all opt-in:
|
|   1. A service worker (the same /sw.js the guest menu uses), which makes the
|      back office installable and shows a clear page when there is no network.
|      It never stores orders, tables or stock - see public/sw.js.
|   2. An "Install" bar. Android and desktop Chrome offer the real install
|      prompt; an iPhone cannot be asked, so it is told how (Share, then Add to
|      Home Screen). The bar stays away once the app is installed, and a person
|      who says "Not now" is left alone for two weeks.
|   3. "Turn on notifications". Never asked on page load - a permission prompt
|      nobody expected is the one people tap Block on, and Block cannot be undone
|      from a page. Once allowed, the phone is re-registered quietly on each
|      visit, which also refreshes a subscription the browser rotated.
|
| Notifications need the server's Web Push key (window.__push, printed by the
| layout only when it is configured). On an iPhone they work only for an app
| that has been added to the Home Screen (iOS 16.4 and later).
*/
(function (window, document, navigator) {
    'use strict';

    var STORE = 'staffAppBar';
    var standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    var cfg = window.__push || null;
    var deferred = null;
    var registration = null;

    function remembered() {
        try { return Number(window.localStorage.getItem(STORE) || 0) > Date.now(); } catch (e) { return false; }
    }

    function remember(days) {
        try { window.localStorage.setItem(STORE, String(Date.now() + days * 864e5)); } catch (e) { /* private mode */ }
    }

    function csrf() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function isIos() {
        return /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    }

    /* ----------------------------------------------------- the worker */
    function register() {
        if (!('serviceWorker' in navigator)) { return Promise.resolve(null); }

        return navigator.serviceWorker.register('/sw.js').then(function (reg) {
            registration = reg;
            return reg;
        }).catch(function () { return null; });
    }

    /* ------------------------------------------------------- web push */
    function toKey(base64) {
        var padding = '='.repeat((4 - (base64.length % 4)) % 4);
        var raw = window.atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'));
        var out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) { out[i] = raw.charCodeAt(i); }
        return out;
    }

    function pushSupported() {
        return !!(cfg && cfg.publicKey && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window);
    }

    /** Subscribe (or re-read the existing subscription) and tell the server. */
    function subscribe() {
        return navigator.serviceWorker.ready.then(function (reg) {
            return reg.pushManager.getSubscription().then(function (existing) {
                return existing || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toKey(cfg.publicKey) });
            });
        }).then(function (sub) {
            var json = sub.toJSON();

            return window.fetch(cfg.url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ endpoint: json.endpoint, keys: json.keys, label: (document.title || '').slice(0, 100) }),
            });
        });
    }

    function enableNotifications() {
        return Notification.requestPermission().then(function (permission) {
            if (permission !== 'granted') { return false; }
            return subscribe().then(function () { return true; });
        });
    }

    /* ----------------------------------------------------------- the bar */
    var bar = null;
    var updateBar = null;

    /*
     | A new version of the app arrives silently (the worker takes over by itself), but the page in front of a
     | cook is still the old one until it is reloaded - possibly for days on a tablet that never closes. So when a
     | newer worker takes over a page that was already open, say so and offer the reload. Never on first install,
     | and never reloads by itself: a ticket half-typed is not ours to throw away.
     */
    function watchForUpdates() {
        if (!('serviceWorker' in navigator) || !navigator.serviceWorker.controller) {
            // First visit: the worker taking control is not an update.
            return;
        }

        navigator.serviceWorker.addEventListener('controllerchange', function () {
            if (updateBar) { return; }

            hide();
            updateBar = document.createElement('div');
            updateBar.className = 'staff-app-bar staff-app-update';
            updateBar.setAttribute('role', 'status');
            updateBar.innerHTML =
                '<span class="staff-app-text"><strong>A new version is ready</strong><span>Reload to use it.</span></span>' +
                '<span class="staff-app-actions"><button type="button" class="btn btn-sm" data-staff-update="later">Later</button>' +
                '<button type="button" class="btn btn-sm btn-primary" data-staff-update="now">Reload</button></span>';
            document.body.appendChild(updateBar);

            updateBar.addEventListener('click', function (e) {
                var button = e.target.closest('[data-staff-update]');
                if (!button) { return; }

                if (button.getAttribute('data-staff-update') === 'now') { window.location.reload(); return; }

                updateBar.remove();
            });
        });
    }

    function show(html, onClick) {
        if (bar) { bar.remove(); }

        bar = document.createElement('div');
        bar.className = 'staff-app-bar';
        bar.setAttribute('role', 'region');
        bar.setAttribute('aria-label', 'Staff app');
        bar.innerHTML = html;
        document.body.appendChild(bar);

        bar.addEventListener('click', function (e) {
            var button = e.target.closest('[data-staff-app]');
            if (!button) { return; }
            onClick(button.getAttribute('data-staff-app'));
        });
    }

    function hide() {
        if (bar) { bar.remove(); bar = null; }
    }

    function offerNotifications() {
        if (!pushSupported() || Notification.permission !== 'default') { return false; }
        // iPhone: only an app added to the Home Screen may ask.
        if (isIos() && !standalone) { return false; }

        show(
            '<span class="staff-app-text"><strong>Get new orders on this phone</strong><span>A buzz when a ticket arrives, even with the screen off.</span></span>' +
            '<span class="staff-app-actions"><button type="button" class="btn btn-sm" data-staff-app="later">Not now</button>' +
            '<button type="button" class="btn btn-sm btn-primary" data-staff-app="notify">Turn on</button></span>',
            function (what) {
                if (what === 'notify') { enableNotifications().then(hide, hide); } else { remember(14); hide(); }
            }
        );

        return true;
    }

    function offerInstall() {
        if (standalone || remembered()) { return false; }

        if (deferred) {
            show(
                '<span class="staff-app-text"><strong>Install this app</strong><span>Opens straight on your screen, full size, from the home screen.</span></span>' +
                '<span class="staff-app-actions"><button type="button" class="btn btn-sm" data-staff-app="later">Not now</button>' +
                '<button type="button" class="btn btn-sm btn-primary" data-staff-app="install">Install</button></span>',
                function (what) {
                    if (what !== 'install') { remember(14); hide(); return; }
                    deferred.prompt();
                    deferred.userChoice.then(function () { deferred = null; hide(); });
                }
            );

            return true;
        }

        if (isIos() && /safari/i.test(navigator.userAgent) && !/crios|fxios/i.test(navigator.userAgent)) {
            show(
                '<span class="staff-app-text"><strong>Add this app to your Home Screen</strong><span>Tap <b>Share</b>, then <b>Add to Home Screen</b>. Notifications need it.</span></span>' +
                '<span class="staff-app-actions"><button type="button" class="btn btn-sm" data-staff-app="later">Got it</button></span>',
                function () { remember(30); hide(); }
            );

            return true;
        }

        return false;
    }

    window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault();
        deferred = e;
        // Let the page settle before offering anything.
        window.setTimeout(function () { if (!bar) { offerInstall(); } }, 4000);
    });

    window.addEventListener('appinstalled', function () { deferred = null; hide(); window.setTimeout(offerNotifications, 1500); });

    function start() {
        watchForUpdates();

        register().then(function (reg) {
            // A tablet left on for weeks never "visits" again, so look for a new version now and then.
            if (reg && reg.update) { window.setInterval(function () { reg.update().catch(function () {}); }, 6 * 60 * 60 * 1000); }

            if (!reg) { return; }

            if (pushSupported() && Notification.permission === 'granted') {
                subscribe().catch(function () { /* the bell still polls */ });
                return;
            }

            window.setTimeout(function () {
                if (bar) { return; }
                // Standalone (installed) first asks for notifications; the browser tab asks to install.
                if (standalone) { if (!remembered()) { offerNotifications(); } } else { offerInstall(); }
            }, 5000);
        });
    }

    if (document.readyState === 'complete') { start(); } else { window.addEventListener('load', start); }
})(window, document, navigator);
