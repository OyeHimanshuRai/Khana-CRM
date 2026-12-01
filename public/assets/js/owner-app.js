/*
|------------------------------------------------------------------------------
| The owner's phone app
|------------------------------------------------------------------------------
| A small single-page app over the owner API (/api/v1, see docs/owner-app-api.md). It signs in for a token,
| keeps it on this phone, and draws four screens - today, sales, alerts, staff - for whichever the person's
| token allows. Nothing here decides what somebody may see: the server does, and a screen the token does not
| carry is simply not offered.
|
| Every piece of text that came from the server is put on the page with textContent, never as HTML.
*/
(function (window, document) {
    'use strict';

    var root = document.getElementById('app');
    if (!root) { return; }

    var API = root.getAttribute('data-api');
    var STORE = 'ownerApp.session';
    var session = load();
    var current = null;     // the tab being shown
    var main = null;        // its container
    var refreshTimer = null;
    var online = true;

    var TABS = [
        { id: 'home', label: 'Today', ability: 'dashboard:read' },
        { id: 'sales', label: 'Sales', ability: 'reports:read' },
        { id: 'alerts', label: 'Alerts', ability: 'alerts:read' },
        { id: 'staff', label: 'Staff', ability: 'staff:read' }
    ];

    /* ------------------------------------------------------------ helpers */

    function load() {
        try { return JSON.parse(window.localStorage.getItem(STORE) || 'null'); } catch (e) { return null; }
    }

    function save(value) {
        session = value;
        try {
            if (value) { window.localStorage.setItem(STORE, JSON.stringify(value)); } else { window.localStorage.removeItem(STORE); }
        } catch (e) { /* private mode: the session lasts until the page closes */ }
    }

    /** Build an element. Text goes in as text; attributes are plain strings. */
    function h(tag, attrs, children) {
        var el = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'text') { el.textContent = attrs[k]; }
            else if (k.slice(0, 2) === 'on') { el.addEventListener(k.slice(2), attrs[k]); }
            else if (attrs[k] === true) { el.setAttribute(k, ''); }
            else if (attrs[k] !== false && attrs[k] !== null && attrs[k] !== undefined) { el.setAttribute(k, attrs[k]); }
        });
        [].concat(children || []).forEach(function (c) {
            if (c === null || c === undefined || c === false) { return; }
            el.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
        });
        return el;
    }

    var inr = window.Intl ? new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 0 }) : null;
    function money(n) { return inr ? inr.format(n || 0) : '₹' + Math.round(n || 0); }

    function ymd(d) {
        return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
    }

    function can(ability) { return !!(session && session.abilities && session.abilities.indexOf(ability) !== -1); }

    function ago(iso) {
        if (!iso) { return 'never'; }
        var s = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
        if (s < 90) { return 'just now'; }
        if (s < 3600) { return Math.round(s / 60) + ' min ago'; }
        if (s < 86400) { return Math.round(s / 3600) + ' h ago'; }
        return Math.round(s / 86400) + ' d ago';
    }

    /* ---------------------------------------------------------------- api */

    function api(method, path, body) {
        var headers = { 'Accept': 'application/json' };
        if (session) { headers.Authorization = 'Bearer ' + session.token; }
        if (body) { headers['Content-Type'] = 'application/json'; }

        return window.fetch(API + path, { method: method, headers: headers, body: body ? JSON.stringify(body) : undefined })
            .then(function (res) {
                setOnline(true);
                return res.json().catch(function () { return {}; }).then(function (json) {
                    if (res.status === 401 && session) { save(null); stopRefresh(); showLogin('Your session ended. Please sign in again.'); throw { handled: true }; }
                    if (!res.ok) { throw { status: res.status, body: json }; }
                    return json.data !== undefined ? json.data : json;
                });
            }, function () {
                setOnline(false);
                throw { offline: true };
            });
    }

    function setOnline(value) {
        if (online === value) { return; }
        online = value;
        var bar = document.getElementById('oa-offline');
        if (bar) { bar.hidden = value; }
    }

    function firstError(err) {
        var b = err && err.body;
        if (b && b.errors) { var k = Object.keys(b.errors)[0]; if (k) { return [].concat(b.errors[k])[0]; } }
        return (b && b.message) || 'Something went wrong. Please try again.';
    }

    /* ------------------------------------------------------------ web push */

    /*
     | Alerts with the app closed. The phone's browser (the installed Android app is Chrome) subscribes to the
     | server's Web Push key and the server remembers it against this person (POST /owner/devices/webpush).
     | Only ever asked for by a tap on the button in the Alerts tab - a permission prompt nobody expected is the
     | one people tap Block on. Once allowed, the subscription is refreshed quietly each time the app opens.
     */
    var PUSH_KEY = root.getAttribute('data-push-key');

    function pushSupported() {
        return !!(PUSH_KEY && 'serviceWorker' in window.navigator && 'PushManager' in window && 'Notification' in window);
    }

    function toKey(base64) {
        var padding = '='.repeat((4 - (base64.length % 4)) % 4);
        var raw = window.atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'));
        var out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) { out[i] = raw.charCodeAt(i); }
        return out;
    }

    function subscribePush() {
        return window.navigator.serviceWorker.ready.then(function (reg) {
            return reg.pushManager.getSubscription().then(function (existing) {
                return existing || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toKey(PUSH_KEY) });
            });
        }).then(function (sub) {
            var json = sub.toJSON();
            return api('POST', '/owner/devices/webpush', { endpoint: json.endpoint, keys: json.keys });
        });
    }

    function forgetPush() {
        if (!pushSupported()) { return Promise.resolve(); }
        return window.navigator.serviceWorker.ready.then(function (reg) {
            return reg.pushManager.getSubscription();
        }).then(function (sub) {
            return sub ? api('DELETE', '/owner/devices/webpush', { endpoint: sub.endpoint }) : null;
        }).catch(function () { /* signing out must never wait on this */ });
    }

    function isIos() { return /iphone|ipad|ipod/i.test(window.navigator.userAgent); }
    function installed() { return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true; }

    /** The card at the top of the Alerts tab, shown only while there is something to offer or explain. */
    function pushCard() {
        if (!pushSupported() || !can('alerts:read')) { return null; }

        if (Notification.permission === 'denied') {
            return h('section', { 'class': 'oa-card' }, [h('h2', { text: 'Phone alerts are blocked' }), h('div', { 'class': 'oa-sub', text: 'Allow notifications for this app in your phone settings to get alerts with the app closed.' })]);
        }

        if (Notification.permission === 'granted') { return null; }

        // An iPhone can only be asked once the app is on the Home Screen.
        if (isIos() && !installed()) {
            return h('section', { 'class': 'oa-card' }, [h('h2', { text: 'Get alerts on this phone' }), h('div', { 'class': 'oa-sub', text: 'Tap Share, then Add to Home Screen, and open the app from there to turn alerts on.' })]);
        }

        var note = h('div', { 'class': 'oa-sub', text: 'A buzz for new orders, low stock and anything that needs you - even when the app is closed.' });
        var button = h('button', { 'class': 'oa-btn', type: 'button', text: 'Turn on alerts', onclick: function () {
            button.disabled = true;
            Notification.requestPermission().then(function (permission) {
                if (permission !== 'granted') { renderAlerts(); return; }
                return subscribePush().then(renderAlerts);
            }).catch(function () { button.disabled = false; note.textContent = 'Could not turn alerts on. Please try again.'; });
        } });

        return h('section', { 'class': 'oa-card', style: 'display:grid;gap:10px' }, [h('h2', { text: 'Get alerts on this phone' }), note, button]);
    }

    /* -------------------------------------------------------------- login */

    function showLogin(message) {
        stopRefresh();
        root.textContent = '';

        var error = h('div', { 'class': 'oa-error', role: 'alert', text: message || '' });
        var email = h('input', { id: 'oa-email', type: 'email', autocomplete: 'username', required: true, inputmode: 'email' });
        var pass = h('input', { id: 'oa-pass', type: 'password', autocomplete: 'current-password', required: true });
        var button = h('button', { 'class': 'oa-btn', type: 'submit', text: 'Sign in' });

        var form = h('form', { 'class': 'oa-login', novalidate: true, onsubmit: function (e) {
            e.preventDefault();
            error.textContent = '';
            button.disabled = true;
            api('POST', '/auth/login', { email: email.value.trim(), password: pass.value, device_name: deviceName() })
                .then(function (data) {
                    save({ token: data.token, abilities: data.abilities, user: data.user, expires_at: data.expires_at });
                    boot();
                }, function (err) {
                    button.disabled = false;
                    pass.value = '';
                    error.textContent = err && err.offline ? 'No connection. Check your internet and try again.' : firstError(err);
                });
        } }, [
            h('h1', { text: 'RestroOne Owner' }),
            h('p', { text: 'Sign in with your restaurant account to see how the day is going.' }),
            h('div', { 'class': 'oa-field' }, [h('label', { 'for': 'oa-email', text: 'Email' }), email]),
            h('div', { 'class': 'oa-field' }, [h('label', { 'for': 'oa-pass', text: 'Password' }), pass]),
            error,
            button
        ]);

        root.appendChild(form);
        email.focus();
    }

    function deviceName() {
        var ua = window.navigator.userAgent || '';
        var kind = /iphone|ipad/i.test(ua) ? 'iPhone' : /android/i.test(ua) ? 'Android' : 'Browser';
        return 'Owner app (' + kind + ')';
    }

    /* -------------------------------------------------------------- shell */

    function allowedTabs() { return TABS.filter(function (t) { return can(t.ability); }); }

    function showShell() {
        root.textContent = '';

        var title = h('h1', { id: 'oa-title', text: 'Today' });
        var refresh = h('button', { 'class': 'oa-icon-btn', type: 'button', 'aria-label': 'Refresh', text: '↻', onclick: function () { render(true); } });
        var out = h('button', { 'class': 'oa-icon-btn', type: 'button', text: 'Sign out', onclick: signOut });
        main = h('main', { 'class': 'oa-main', id: 'oa-main' });

        var tabs = h('nav', { 'class': 'oa-tabs', 'aria-label': 'Sections' }, allowedTabs().map(function (t) {
            return h('button', { 'class': 'oa-tab', type: 'button', 'data-tab': t.id, onclick: function () { go(t.id); } }, [t.label]);
        }));

        root.appendChild(h('div', { 'class': 'oa-shell' }, [
            h('div', { id: 'oa-offline', 'class': 'oa-offline', hidden: true, text: 'No connection. Showing the last numbers.' }),
            h('header', { 'class': 'oa-top' }, [title, refresh, out]),
            main
        ]));
        root.appendChild(tabs);
    }

    function go(id) {
        window.location.hash = id;
    }

    function route() {
        if (!session) { return; }
        var wanted = (window.location.hash || '').replace('#', '');
        var tabs = allowedTabs();
        var tab = tabs.filter(function (t) { return t.id === wanted; })[0] || tabs[0];
        if (!tab) { return; }
        current = tab.id;

        document.querySelectorAll('.oa-tab').forEach(function (b) {
            if (b.getAttribute('data-tab') === current) { b.setAttribute('aria-current', 'page'); } else { b.removeAttribute('aria-current'); }
        });
        var t = document.getElementById('oa-title');
        if (t) { t.textContent = tab.label; }
        main.textContent = '';
        render(false);
    }

    function render(silent) {
        var screens = { home: renderHome, sales: renderSales, alerts: renderAlerts, staff: renderStaff };
        if (screens[current]) { screens[current](silent); }
    }

    function badge(count) {
        var tab = document.querySelector('.oa-tab[data-tab="alerts"]');
        if (!tab) { return; }
        var dot = tab.querySelector('.oa-dot');
        if (dot) { dot.remove(); }
        if (count > 0) { tab.appendChild(h('span', { 'class': 'oa-dot', text: count > 99 ? '99+' : String(count) })); }
    }

    function fail(err) {
        if (err && err.handled) { return; }
        if (err && err.offline) { return; }
        main.textContent = '';
        main.appendChild(h('p', { 'class': 'oa-center', text: err && err.status === 403 ? 'You no longer have access to this.' : firstError(err) }));
    }

    function swap(nodes) {
        main.textContent = '';
        nodes.forEach(function (n) { if (n) { main.appendChild(n); } });
    }

    /* -------------------------------------------------------------- today */

    function renderHome() {
        api('GET', '/owner/dashboard').then(function (d) {
            var cards = [];
            var title = document.getElementById('oa-title');
            if (title && d.shop) { title.textContent = ''; title.appendChild(document.createTextNode('Today')); title.appendChild(h('small', { text: d.shop })); }

            if (d.sales) {
                var s = d.sales;
                var change = s.change_percent === null || s.change_percent === undefined ? null :
                    h('span', { 'class': s.change_percent >= 0 ? 'oa-up' : 'oa-down', text: (s.change_percent >= 0 ? '▲ ' : '▼ ') + Math.abs(s.change_percent) + '% vs yesterday' });
                cards.push(h('section', { 'class': 'oa-card' }, [
                    h('h2', { text: 'Sales today' }),
                    h('div', { 'class': 'oa-big', text: money(s.today) }),
                    h('div', { 'class': 'oa-sub' }, [s.today_count + (s.today_count === 1 ? ' bill' : ' bills') + (change ? ' · ' : ''), change]),
                ]));
                cards.push(h('div', { 'class': 'oa-grid' }, [
                    stat(money(s.yesterday), 'Yesterday'),
                    stat(money(s.month), 'This month'),
                    stat(String(s.open_orders), 'Open orders'),
                    d.unread_alerts !== undefined ? stat(String(d.unread_alerts), 'New alerts') : null
                ]));
            }

            if (d.floor) {
                var f = d.floor;
                cards.push(h('section', { 'class': 'oa-card' }, [
                    h('h2', { text: 'Tables' }),
                    row('Total', f.total), row('Free', f.available), row('Occupied', f.occupied),
                    f.reserved !== undefined ? row('Reserved', f.reserved) : null
                ]));
            }

            if (d.kitchen) {
                var k = d.kitchen;
                cards.push(h('section', { 'class': 'oa-card' }, [
                    h('h2', { text: 'Kitchen right now' }),
                    row('Waiting', (k.pending || 0) + (k.confirmed || 0)), row('Preparing', k.preparing || 0), row('Ready to serve', k.ready || 0),
                    row('Running late', k.late || 0)
                ]));
            }

            badge(d.unread_alerts || 0);
            swap(cards.length ? cards : [h('p', { 'class': 'oa-center', text: 'Nothing to show for your account yet.' })]);
        }).catch(fail);
    }

    function stat(value, label) {
        return h('div', { 'class': 'oa-card oa-stat' }, [h('b', { text: value }), h('span', { text: label })]);
    }

    function row(label, value) {
        return h('div', { 'class': 'oa-row' }, [h('span', { text: label }), h('span', { text: String(value) })]);
    }

    /* -------------------------------------------------------------- sales */

    var days = 7;

    function renderSales() {
        var to = new Date();
        var from = new Date(); from.setDate(to.getDate() - (days - 1));

        api('GET', '/owner/sales?from=' + ymd(from) + '&to=' + ymd(to)).then(function (d) {
            var max = Math.max.apply(null, d.days.map(function (x) { return x.total; }).concat([1]));

            var seg = h('div', { 'class': 'oa-seg', role: 'group', 'aria-label': 'Range' }, [7, 30].map(function (n) {
                return h('button', { type: 'button', 'aria-pressed': days === n ? 'true' : 'false', text: n + ' days', onclick: function () { days = n; renderSales(); } });
            }));

            var bars = h('div', { 'class': 'oa-bars', role: 'img', 'aria-label': 'Sales per day' }, d.days.map(function (x) {
                var bar = h('div', { 'class': 'oa-bar', title: x.date + ': ' + money(x.total), style: 'height:' + Math.max(2, Math.round((x.total / max) * 100)) + '%' });
                if (!x.total) { bar.setAttribute('data-zero', ''); }
                return bar;
            }));

            swap([
                h('div', {}, [seg]),
                h('section', { 'class': 'oa-card' }, [
                    h('h2', { text: 'Total · last ' + days + ' days' }),
                    h('div', { 'class': 'oa-big', text: money(d.total) }),
                    h('div', { 'class': 'oa-sub', text: d.bills + ' bills' + (d.average_bill ? ' · average ' + money(d.average_bill) : '') }),
                    bars,
                    h('div', { 'class': 'oa-axis' }, [h('span', { text: d.from }), h('span', { text: d.to })])
                ]),
                h('section', { 'class': 'oa-card' }, [h('h2', { text: 'Top dishes' })].concat(
                    d.top_dishes.length ? d.top_dishes.map(function (t) { return h('div', { 'class': 'oa-row' }, [h('span', { text: t.name }), h('span', { text: money(t.revenue) })]); })
                        : [h('div', { 'class': 'oa-sub', text: 'No sales in this period.' })]))
            ]);
        }).catch(fail);
    }

    /* ------------------------------------------------------------- alerts */

    function renderAlerts() {
        api('GET', '/owner/alerts?limit=40').then(function (d) {
            badge(d.unread || 0);

            var card = pushCard();

            if (!d.items.length) { swap([card, h('p', { 'class': 'oa-center', text: 'No notifications.' })]); return; }

            swap([card].concat(d.items.map(function (a) {
                var node = h('button', { 'class': 'oa-alert', type: 'button', 'data-level': a.level || 'info', onclick: function () { dismiss(a, node); } }, [
                    h('b', { text: a.title }),
                    a.body ? h('span', { text: a.body }) : null,
                    h('span', { text: (a.shop ? a.shop + ' · ' : '') + ago(a.at) })
                ]);
                if (a.read) { node.setAttribute('data-read', ''); }
                return node;
            })));
        }).catch(fail);
    }

    function dismiss(alert, node) {
        if (alert.read) { return; }
        api('POST', '/owner/alerts/' + alert.id + '/read').then(function (d) {
            alert.read = true;
            node.setAttribute('data-read', '');
            badge(d.unread || 0);
        }).catch(function () { /* the next refresh shows the truth */ });
    }

    /* -------------------------------------------------------------- staff */

    function renderStaff() {
        api('GET', '/owner/staff').then(function (people) {
            swap([h('section', { 'class': 'oa-card' }, [h('h2', { text: 'Staff at this branch' })].concat(
                people.map(function (p) {
                    return h('div', { 'class': 'oa-row' }, [
                        h('span', {}, [h('b', { text: p.name }), h('div', { 'class': 'oa-sub', text: (p.roles.join(', ') || 'No role') + (p.active ? '' : ' · deactivated') })]),
                        h('span', { 'class': 'oa-sub', text: ago(p.last_seen_at) })
                    ]);
                })))]);
        }).catch(fail);
    }

    /* ------------------------------------------------------------ session */

    function signOut() {
        var done = function () { save(null); stopRefresh(); showLogin(''); };
        // This phone stops getting this person's alerts before its token goes.
        forgetPush().then(function () { return api('POST', '/auth/logout'); }).then(done, done);
    }

    function stopRefresh() { window.clearInterval(refreshTimer); refreshTimer = null; }

    function startRefresh() {
        stopRefresh();
        // Every half minute while the app is in front; coming back to it refreshes at once.
        refreshTimer = window.setInterval(function () { if (!document.hidden) { render(true); } }, 30000);
    }

    function boot() {
        if (!session || (session.expires_at && new Date(session.expires_at) < new Date())) {
            save(null);
            showLogin(session ? 'Your session ended. Please sign in again.' : '');
            return;
        }

        showShell();
        route();
        startRefresh();

        if (pushSupported() && can('alerts:read') && Notification.permission === 'granted') {
            subscribePush().catch(function () { /* the Alerts tab still polls */ });
        }
    }

    window.addEventListener('hashchange', route);
    window.addEventListener('online', function () { setOnline(true); if (session) { render(true); } });
    window.addEventListener('offline', function () { setOnline(false); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden && session) { render(true); } });

    if ('serviceWorker' in window.navigator) {
        window.addEventListener('load', function () { window.navigator.serviceWorker.register('/sw.js').catch(function () {}); });
    }

    boot();
})(window, document);
