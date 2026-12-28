/// <reference lib="webworker" />

import { cleanupOutdatedCaches, precacheAndRoute } from 'workbox-precaching';
import { registerRoute, NavigationRoute } from 'workbox-routing';
import { ExpirationPlugin } from 'workbox-expiration';
import { CacheFirst, NetworkOnly, StaleWhileRevalidate } from 'workbox-strategies';
import { openNotificationTarget } from './shared/push/notificationOpen';
import { rebaseDistUrl, workerPaths, type WorkerConfig } from './worker/workerPaths';

declare const self: ServiceWorkerGlobalScope & {
    __WB_MANIFEST: Array<{ url: string; revision?: string | null }>;
    IARF_WORKER_CONFIG?: WorkerConfig;
};

cleanupOutdatedCaches();

// The server says where the site's root and the plugin's files are, and the app's picture for a message that names none.
const { siteBase, distBase, appIcon, appBadge } = workerPaths(self.IARF_WORKER_CONFIG);
const OFFLINE_FALLBACK_URL = `${distBase}offline.html`;
const LEGACY_PRIVATE_CACHE_NAMES = ['html-pages-cache', 'tour-api-cache'];

const clearPrivateCaches = () =>
    Promise.all(LEGACY_PRIVATE_CACHE_NAMES.map((cacheName) => caches.delete(cacheName)));

// Inject a neutral static document. It contains no WordPress bootstrap,
// authentication material, nonce, profile, or user-specific application state.
// The manifest stays inline in this one call: scripts/precache-report.mjs reads
// it from the generated worker to prove every asset the main HTML references
// is precached, so it must not become a shared variable.
const IARF_BUILD_ID = precacheWithBuildId([
    ...self.__WB_MANIFEST,
    { url: OFFLINE_FALLBACK_URL, revision: 'iarf-neutral-offline-v1' },
]);

// Build identity (N-03): a hash of the precache manifest this worker was
// built with. Any app-shell asset revision change changes the hash, while
// the `sw-v1` prefix lets a future worker-logic change bump the identity by
// hand. Pages ask for it so a dismissal can be remembered per build.
function precacheWithBuildId(
    precacheManifest: Array<{ url: string; revision?: string | null }>,
): string {
    const entries = precacheManifest.map((entry) => ({
        ...entry,
        url: rebaseDistUrl(entry.url, distBase),
    }));
    precacheAndRoute(entries);
    const source = entries.map((entry) => `${entry.url}@${entry.revision ?? ''}`).join('\n');
    let hash = 0x811c9dc5;
    for (let index = 0; index < source.length; index += 1) {
        hash ^= source.charCodeAt(index);
        hash = Math.imul(hash, 0x01000193);
    }
    return `sw-v1-${(hash >>> 0).toString(16).padStart(8, '0')}`;
}

// 2. Hashed frontend chunks are immutable, but most are not needed during SW install.
registerRoute(
    ({ url, request }) =>
        request.method === 'GET' &&
        url.origin === self.location.origin &&
        url.pathname.startsWith(`${distBase}assets/`),
    new CacheFirst({
        cacheName: 'iarf-static-assets',
        plugins: [
            new ExpirationPlugin({
                maxEntries: 96,
                maxAgeSeconds: 30 * 24 * 60 * 60,
                purgeOnQuotaError: true,
            }),
        ],
    }),
);

// 3. Fallback routing
const navigationHandler = new NetworkOnly();

registerRoute(
    new NavigationRoute(async (params) => {
        try {
            // Always fetch fresh WordPress HTML so reloads can pick up new hashed assets.
            return await navigationHandler.handle(params);
        } catch (error) {
            const fallback = await caches.match(OFFLINE_FALLBACK_URL);
            if (fallback) return fallback;
            throw error;
        }
    }),
);

// Community Tours API responses can contain viewer-specific state and are
// deliberately left to the network. Only public third-party map tiles are
// runtime-cached.
registerRoute(
    ({ url }) =>
        /tile\.openstreetmap\.org|basemaps\.cartocdn\.com|stadiamaps\.com|maps\.googleapis\.com/.test(
            url.hostname,
        ),
    new StaleWhileRevalidate({
        cacheName: 'tour-map-tiles',
        plugins: [
            new ExpirationPlugin({
                maxEntries: 192,
                maxAgeSeconds: 7 * 24 * 60 * 60,
                purgeOnQuotaError: true,
            }),
        ],
    }),
);

self.addEventListener('message', (event) => {
    if (event.data?.type === 'IARF_GET_BUILD_ID') {
        const payload = {
            type: 'IARF_BUILD_ID',
            requestId: event.data.requestId ?? null,
            buildId: IARF_BUILD_ID,
        };
        if (event.ports?.[0]) {
            event.ports[0].postMessage(payload);
        } else {
            event.source?.postMessage(payload);
        }
    }
    if (event.data?.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }
    if (event.data?.type === 'IARF_CLEAR_PRIVATE_CACHES') {
        event.waitUntil(clearPrivateCaches());
    }
});

// Navigation preload starts each page request while the worker is still waking up. The navigation
// route below takes that response (StrategyHandler reads event.preloadResponse), so a sleeping
// worker no longer delays the page. A browser that refuses the switch keeps the plain fetch.
const enableNavigationPreload = async () => {
    try {
        await self.registration.navigationPreload?.enable();
    } catch {
        // The worker still activates; the navigation request then starts when the worker answers it.
    }
};

self.addEventListener('activate', (event) => {
    event.waitUntil(
        (async () => {
            await clearPrivateCaches();
            await enableNavigationPreload();
            await self.clients.claim();
        })(),
    );
});

/** A picture a message names: a path on this site or an https address. Anything else gives the fallback. */
const pictureOr = (value: unknown, fallback: string): string =>
    typeof value === 'string' && /^(https:\/\/|\/(?!\/))\S+$/.test(value) ? value : fallback;

self.addEventListener('push', (event) => {
    if (!event.data) {
        return;
    }

    try {
        const textData = event.data.text();
        const data = JSON.parse(textData);
        const title = data.title || self.location.hostname;
        const options = {
            body: data.body || 'New activity.',
            // The app's own pictures, never `data.icon`: that one is the sender's photo, and a member who
            // hides the text of messages does not expect a face on the lock screen either. A message that names
            // no picture gets the server's configuration, and the built pictures when there is none.
            icon: pictureOr(data.app_icon, appIcon),
            badge: pictureOr(data.app_badge, appBadge),
            data: { url: data.url || `${siteBase}network/` },
            tag: data.tag || 'general-notification',
            renotify: true,
        };

        event.waitUntil(self.registration.showNotification(title, options));
    } catch {
        // Invalid push payloads are ignored without logging their raw contents.
    }
});

const safeNotificationTarget = (value: unknown): string => {
    try {
        const candidateUrl = new URL(
            typeof value === 'string' && value.trim() ? value : `${siteBase}network/`,
            self.location.origin,
        );
        if (candidateUrl.origin !== self.location.origin) {
            return new URL(`${siteBase}network/`, self.location.origin).href;
        }
        return candidateUrl.href;
    } catch {
        return new URL(`${siteBase}network/`, self.location.origin).href;
    }
};

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const urlToOpen = safeNotificationTarget(event.notification.data?.url);

    event.waitUntil(
        openNotificationTarget(
            urlToOpen,
            {
                matchAll: async () =>
                    (
                        await self.clients.matchAll({ type: 'window', includeUncontrolled: true })
                    ).filter((client): client is WindowClient => 'focus' in client),
                openWindow: (url) => self.clients.openWindow(url),
            },
            self.location.origin,
        ),
    );
});
