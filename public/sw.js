/*
|------------------------------------------------------------------------------
| Service worker for the guest menu (§14)
|------------------------------------------------------------------------------
|
| Deliberately the least a service worker can do and still make a page
| installable.
|
| ------------------------------------------------------------------------------
| Nothing dynamic is ever cached
| ------------------------------------------------------------------------------
|
| A cached menu is a menu showing a dish that sold out an hour ago. §8 asks for
| an instant sold-out toggle by name, and a worker that served pages from a
| cache would quietly undo it - the guest orders, the kitchen cannot make it,
| and somebody walks over to explain.
|
| So the rule below has no exceptions: only same-origin GETs for files under
| /assets/ are cached, and everything else goes to the network untouched. A
| menu that cannot be reached shows the browser's own offline page, which is
| honest. An offline menu that let somebody build a cart they could never send
| would be worse than no menu at all.
|
| The cache name carries a version. Changing it is how an old asset cache is
| thrown away on the next visit.
*/

const CACHE = 'guest-assets-v1';

/*
 | The staff app's one cached page: what a phone shows with no connection. Nothing about orders, tables or
 | stock is ever stored - a kitchen screen that showed an hour-old board would be worse than a clear "offline".
 */
const OFFLINE_CACHE = 'staff-offline-v1';
const OFFLINE_URL = '/offline';

/** Guest and storefront pages keep the browser's own offline behaviour, as before. */
const OWN_OFFLINE = /^\/(t|shop)(\/|$)/;

/** Only these are ever stored. Everything else is network, always. */
const CACHEABLE = /\/assets\/(css|js|img|icons)\//;

self.addEventListener('install', (event) => {
    // No pre-caching of assets: the asset list changes with every deploy and a stale
    // pre-cache is the thing this worker exists to avoid. Only the offline notice is kept.
    event.waitUntil(
        caches.open(OFFLINE_CACHE)
            .then((cache) => cache.add(new Request(OFFLINE_URL, { cache: 'reload' })))
            .catch(() => {})
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((names) => Promise.all(
                names.filter((name) => name !== CACHE && name !== OFFLINE_CACHE).map((name) => caches.delete(name)),
            ))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;

    // Anything that is not a plain same-origin GET for an asset is none of
    // this worker's business.
    if (request.method !== 'GET') { return; }

    const url = new URL(request.url);

    /*
     | A page that cannot be fetched shows the offline notice instead of the browser's error - for the
     | back office only. Every request still goes to the network first, so nothing is ever served stale.
     */
    if (request.mode === 'navigate' && url.origin === self.location.origin && !OWN_OFFLINE.test(url.pathname)) {
        event.respondWith(
            fetch(request).catch(() => caches.match(OFFLINE_URL).then((hit) => hit || Response.error())),
        );

        return;
    }

    if (url.origin !== self.location.origin || !CACHEABLE.test(url.pathname)) {
        return;
    }

    /*
     | Cache first, for assets only.
     |
     | Safe because every asset URL here carries a ?v= cache-buster derived
     | from the file's own modification time - a changed file is a different
     | URL, so a stale one can never be served.
     */
    event.respondWith(
        caches.match(request).then((hit) => hit || fetch(request).then((response) => {
            if (!response || response.status !== 200 || response.type !== 'basic') {
                return response;
            }

            const copy = response.clone();

            caches.open(CACHE).then((cache) => cache.put(request, copy));

            return response;
        })),
    );
});

/*
 |------------------------------------------------------------------------------
 | Web Push: the kitchen's phone buzzes with the screen off
 |------------------------------------------------------------------------------
 |
 | The payload is {title, body, url}, written by App\Services\PushService. A
 | notification for a page that is already open and in front is skipped: the
 | page's own bell and sound have it, and a banner on top of them is noise.
 */
self.addEventListener('push', (event) => {
    let data = {};

    try { data = event.data ? event.data.json() : {}; } catch (e) { data = { title: 'New notification', body: event.data ? event.data.text() : '' }; }

    const title = data.title || 'RestroOne';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
            if (windows.some((w) => w.visibilityState === 'visible' && w.focused)) {
                return null;
            }

            return self.registration.showNotification(title, {
                body: data.body || '',
                icon: '/assets/img/icon-192.png',
                badge: '/assets/img/icon-192.png',
                tag: data.url || title,
                renotify: true,
                data: { url: data.url || '/app' },
            });
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    const target = new URL((event.notification.data && event.notification.data.url) || '/app', self.location.origin).href;

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
            for (const w of windows) {
                if ('focus' in w) {
                    return w.navigate(target).then((c) => (c || w).focus()).catch(() => w.focus());
                }
            }

            return self.clients.openWindow(target);
        }),
    );
});
