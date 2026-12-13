/*
 * Service worker for "install as a phone app" (PWA). Deliberately tiny and
 * safe for an accounting app:
 *
 *  - Pages, Inertia visits, API calls and every non-GET request go straight to
 *    the server, untouched — ERP figures must always be live, and the CSRF
 *    token / session cookie must never come from a cache.
 *  - Only the hashed build files (/build/assets/*, the hash changes whenever the
 *    file does) and the app icons (/icons/*) are cached, cache-first.
 *  - When a page cannot load because the phone is offline, a small built-in
 *    Roman-Urdu page is shown instead of the browser's error.
 *
 * Changing anything below? Bump VERSION so phones drop the old cache.
 */
const VERSION = 'v1';
const CACHE = `erp-static-${VERSION}`;
const MAX_ENTRIES = 300;

const OFFLINE_HTML = `<!DOCTYPE html>
<html lang="ur-PK">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#4f46e5">
<title>Internet nahi hai</title>
<style>
  html, body { margin: 0; height: 100%; }
  body {
    display: flex; align-items: center; justify-content: center;
    font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
    background: #f5f5f7; color: #18181b; padding: 24px; box-sizing: border-box;
  }
  .card {
    max-width: 360px; width: 100%; text-align: center; background: #fff;
    border-radius: 20px; padding: 32px 24px; box-shadow: 0 4px 24px rgba(0,0,0,.08);
  }
  .icon {
    width: 64px; height: 64px; margin: 0 auto 16px; border-radius: 16px;
    background: #4f46e5; color: #fff; display: flex; align-items: center;
    justify-content: center; font-size: 32px;
  }
  h1 { font-size: 22px; margin: 0 0 8px; }
  p { font-size: 17px; line-height: 1.5; margin: 0 0 24px; color: #52525b; }
  button {
    width: 100%; min-height: 48px; border: 0; border-radius: 12px;
    background: #4f46e5; color: #fff; font-size: 18px; font-weight: 600;
    cursor: pointer;
  }
</style>
</head>
<body>
  <div class="card">
    <div class="icon" aria-hidden="true">&#x1F4F6;</div>
    <h1>Internet nahi hai</h1>
    <p>Internet nahi hai — connection theek karke dobara khol lein.</p>
    <button type="button" onclick="location.reload()">Dobara koshish karein</button>
  </div>
</body>
</html>`;

const offlinePage = () =>
    new Response(OFFLINE_HTML, {
        status: 200,
        headers: {
            'Content-Type': 'text/html; charset=utf-8',
            'Cache-Control': 'no-store',
        },
    });

const isStaticAsset = (url) =>
    url.origin === self.location.origin &&
    (url.pathname.startsWith('/build/assets/') ||
        url.pathname.startsWith('/icons/'));

self.addEventListener('install', () => {
    // Nothing to pre-cache; take over from an older worker straight away.
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        (async () => {
            const keys = await caches.keys();
            await Promise.all(
                keys
                    .filter((key) => key.startsWith('erp-') && key !== CACHE)
                    .map((key) => caches.delete(key)),
            );

            // Start page downloads while the worker wakes up (faster opens).
            if (self.registration.navigationPreload) {
                await self.registration.navigationPreload.enable();
            }

            await self.clients.claim();
        })(),
    );
});

/** Keep the cache from growing forever as new builds come out. */
async function trim(cache) {
    const keys = await cache.keys();
    const extra = keys.length - MAX_ENTRIES;

    for (let i = 0; i < extra; i++) {
        await cache.delete(keys[i]);
    }
}

async function cacheFirst(request) {
    let cache = null;

    try {
        cache = await caches.open(CACHE);
        const hit = await cache.match(request);

        if (hit) {
            return hit;
        }
    } catch {
        cache = null; // storage unavailable — just use the network
    }

    const response = await fetch(request);

    // Only keep complete, same-origin, successful responses. A full cache
    // (phone storage) must never break loading the file itself.
    if (
        cache &&
        response.ok &&
        response.type === 'basic' &&
        response.status === 200
    ) {
        try {
            await cache.put(request, response.clone());
            await trim(cache);
        } catch {
            /* ignore — the file still loads from the network */
        }
    }

    return response;
}

self.addEventListener('fetch', (event) => {
    const request = event.request;

    // Never touch form posts, deletes, logins, Inertia saves, etc.
    if (request.method !== 'GET') {
        return;
    }

    const url = new URL(request.url);

    if (isStaticAsset(url)) {
        event.respondWith(cacheFirst(request));
        return;
    }

    // Opening / reloading a page: always from the server. Only if the network
    // itself fails (offline) do we show the built-in offline page.
    if (request.mode === 'navigate') {
        event.respondWith(
            (async () => {
                try {
                    const preloaded = await event.preloadResponse;

                    if (preloaded) {
                        return preloaded;
                    }

                    return await fetch(request);
                } catch {
                    return offlinePage();
                }
            })(),
        );
    }

    // Everything else (Inertia visits, JSON, images, the manifest…) is left to
    // the browser as if there were no service worker.
});
