/* Vale PWA service worker. Served at /sw.js with the placeholders below
   replaced by PwaController::serviceWorker(). */
const PWA_VERSION = __PWA_VERSION__;
const PWA_BASE = __PWA_BASE__;
const PWA_SCOPE = __PWA_SCOPE__;
const OFFLINE_URL = __PWA_OFFLINE_URL__;
const MANIFEST_URL = __PWA_MANIFEST_URL__;
const PRECACHE = 'vale-pwa-precache-' + PWA_VERSION;
const RUNTIME = 'vale-pwa-runtime-' + PWA_VERSION;

const RUNTIME_MAX = 200;

const STATIC_PREFIXES = [
    PWA_BASE + '/assets/',
    PWA_BASE + '/themes/',
    PWA_BASE + '/uploads/',
    PWA_BASE + '/plugin-assets/'
];

self.addEventListener('install', function (event) {
    event.waitUntil(
        caches.open(PRECACHE).then(function (cache) {
            return cache.addAll([OFFLINE_URL, MANIFEST_URL]).catch(function () {
                return undefined;
            });
        }).then(function () {
            return self.skipWaiting();
        })
    );
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        caches.keys().then(function (keys) {
            return Promise.all(keys.map(function (key) {
                if (key.indexOf('vale-pwa-') === 0 && key !== PRECACHE && key !== RUNTIME) {
                    return caches.delete(key);
                }
                return undefined;
            }));
        }).then(function () {
            return self.clients.claim();
        })
    );
});

function isStaticAsset(pathname) {
    return STATIC_PREFIXES.some(function (prefix) {
        return pathname.indexOf(prefix) === 0;
    });
}

function store(request, response) {
    // 206 answers cannot be cached, and opaque or error answers must not be.
    if (!response || response.status !== 200 || response.type !== 'basic') {
        return Promise.resolve();
    }
    return caches.open(RUNTIME).then(function (cache) {
        return cache.put(request, response).then(function () {
            return cache.keys();
        }).then(function (keys) {
            return Promise.all(keys.slice(0, Math.max(0, keys.length - RUNTIME_MAX)).map(function (key) {
                return cache.delete(key);
            }));
        });
    }).catch(function () {
        return undefined;
    });
}

function fetchAndStore(event) {
    return fetch(event.request).then(function (response) {
        event.waitUntil(store(event.request, response.clone()));
        return response;
    });
}

/* A versioned URL (?v=...) never changes its content: the cached copy is final.
   Any other asset keeps its URL when it is replaced, so it is served from the
   cache and refreshed in the background. */
function cachedAsset(event, versioned) {
    return caches.match(event.request).then(function (cached) {
        if (!cached) {
            return fetchAndStore(event);
        }
        if (!versioned) {
            event.waitUntil(fetchAndStore(event).catch(function () {
                return undefined;
            }));
        }
        return cached;
    });
}

self.addEventListener('fetch', function (event) {
    const request = event.request;
    // Media players ask for byte ranges; a whole cached file is no valid answer.
    if (request.method !== 'GET' || request.headers.has('range')) {
        return;
    }

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) {
        return;
    }
    const path = PWA_BASE && url.pathname.indexOf(PWA_BASE + '/') === 0
        ? url.pathname.slice(PWA_BASE.length)
        : url.pathname;
    if (/^\/(admin|api|pay|webhooks|cron)(\/|$)/.test(path)) {
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(function () {
            return caches.match(OFFLINE_URL).then(function (cached) {
                return cached || new Response('Offline', {
                    status: 503,
                    headers: { 'Content-Type': 'text/plain; charset=UTF-8' }
                });
            });
        }));
        return;
    }

    if (isStaticAsset(url.pathname)) {
        event.respondWith(cachedAsset(event, url.searchParams.has('v')));
    }
});
