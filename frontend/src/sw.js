import { setCacheNameDetails } from 'workbox-core';
import { cleanupOutdatedCaches, precacheAndRoute } from 'workbox-precaching';
import { registerRoute } from 'workbox-routing';
import { StaleWhileRevalidate } from 'workbox-strategies';
import { ExpirationPlugin } from 'workbox-expiration';
import { parsePhotoAddress, savedCacheName, savedPageKey, savedPhotoKey } from './offline/savedKeys';
import { __ } from './i18n';

setCacheNameDetails({
  prefix: 'community-tour',
  precache: 'precache',
  runtime: 'runtime',
});

// The worker is served from the site root, but its files are in the plugin
// folder. WordPress writes that address above this script when it serves it.
precacheAndRoute(self.__WB_MANIFEST.map(({ url, revision }) => ({
  url: new URL(url, self.COMMUNITY_TOUR_ASSETS).href,
  revision,
})));
cleanupOutdatedCaches();

// REST responses can be user-, nonce-, or share-token-specific. They must
// remain in the browser HTTP cache boundary and never enter shared CacheStorage.
// The one exception is a tour that somebody saves on their own device, which
// the page stores without keys and tokens (offline/savedTours.js).
self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((cacheNames) => Promise.all(
      cacheNames
        .filter((cacheName) => cacheName === 'community-tour-api-cache' || /^community-tour-.*api-cache$/.test(cacheName))
        .map((cacheName) => caches.delete(cacheName))
    ))
  );
});

const PAGE_PATIENCE_MS = 6000;
const PHOTO_PATIENCE_MS = 4000;

/** The site's answer or, when it fails or takes too long, the saved one. */
const answerOrSaved = async (request, patience, readSaved) => {
  const answer = await Promise.race([
    fetch(request).catch(() => null),
    new Promise((resolve) => { setTimeout(resolve, patience); }),
  ]);
  return answer && answer.status < 500 && answer.status !== 429 ? answer : readSaved();
};

const escapeHtml = (text) => String(text).replace(/[&<>"]/g, (character) => `&#${character.charCodeAt(0)};`);

/** The tour page as templates/tour-fullscreen.php prints it, with the present files of the app. */
const buildSavedPage = async (saved) => {
  const { language, settings, title, tourId } = await saved.json();
  const { script, style } = self.COMMUNITY_TOUR_PAGE;
  const pageData = JSON.stringify({ ...settings, cssUrl: style, isSavedCopy: true }).replace(/</g, '\\u003c');
  return new Response(`<!DOCTYPE html>
<html lang="${escapeHtml(language)}">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>${escapeHtml(title)}</title>
<link rel="stylesheet" href="${escapeHtml(style)}">
<style>body, html { margin: 0; width: 100%; height: 100dvh; overflow: hidden; background-color: #0f172a; }</style>
</head>
<body class="community-tour-active">
<div id="community-tour-root" class="community-tour-root iarf-app iarf-app--community-tour" data-tour-id="${escapeHtml(tourId)}" data-ct-render-mode="light"></div>
<script>window.communityTourData = ${pageData};</script>
<script type="module" src="${escapeHtml(script)}"></script>
</body>
</html>`, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
};

/** The page of a deleted tour is an ordinary "not found", where the app cannot remove the copy. */
const forgetIfDeleted = async (saved, pageKey) => {
  const { settings, tourId } = await saved.json();
  const response = await fetch(`${settings.apiUrl}tours/${tourId}`);
  if (response.status === 404 && (await response.json()).code === 'not_found') {
    const cache = await caches.open(savedCacheName(tourId));
    // The tour may have a copy under a new address by now.
    if (await cache.match(pageKey)) await caches.delete(savedCacheName(tourId));
  }
};

registerRoute(
  ({ request }) => request.mode === 'navigate',
  async ({ event, request, url }) => {
    const file = url.searchParams.get('ct_saved_file');
    if (file) {
      const original = new URL(file, url);
      return (await caches.match(url.href)) || (original.origin === url.origin ? Response.redirect(original.href) : fetch(request));
    }
    const pageKey = savedPageKey(url.href);
    const saved = await caches.match(pageKey);
    if (!saved) return fetch(request);
    const answer = await answerOrSaved(request, PAGE_PATIENCE_MS, () => buildSavedPage(saved));
    if (answer.status === 404) event.waitUntil(forgetIfDeleted(saved, pageKey).catch(() => {}));
    return answer;
  }
);

registerRoute(
  ({ request, sameOrigin, url }) => sameOrigin && request.destination === 'image' && parsePhotoAddress(url.href) !== null,
  async ({ request, url }) => {
    const { edition, id } = parsePhotoAddress(url.href);
    const saved = await caches.match(savedPhotoKey(url.origin, id));
    if (!saved) return fetch(request);
    // The very same picture need not be loaded again. In another size it is better than none.
    return saved.headers.get('X-Photo-Edition') === edition ? saved : answerOrSaved(request, PHOTO_PATIENCE_MS, () => saved);
  }
);

const CACHEABLE_TILE_HOSTS = new Set([
  'tile.openstreetmap.org',
  'a.tile.openstreetmap.org',
  'b.tile.openstreetmap.org',
  'c.tile.openstreetmap.org',
]);

// Only the OSM preset explicitly opts into a bounded current-view runtime
// cache. Google remains provider-managed; Esri and custom styles remain
// inside their HTTP-cache contract; PMTiles range responses are never copied
// into CacheStorage. Self-hosted raster warmup also uses the browser HTTP cache.
registerRoute(
  ({ request, url }) => (
    request.method === 'GET'
    && CACHEABLE_TILE_HOSTS.has(url.hostname)
    && /\.(?:png|jpe?g|webp)$/i.test(url.pathname)
  ),
  new StaleWhileRevalidate({
    cacheName: 'community-tour-osm-current-view',
    plugins: [
      new ExpirationPlugin({
        maxEntries: 600,
        maxAgeSeconds: 7 * 24 * 60 * 60,
        purgeOnQuotaError: true
      })
    ]
  })
);

const getSafeNotificationUrl = (candidate) => {
  try {
    const url = new URL(candidate || '/', self.location.origin);
    return url.origin === self.location.origin ? url.href : `${self.location.origin}/`;
  } catch (error) {
    return `${self.location.origin}/`;
  }
};

// Push notifications
self.addEventListener('push', function (event) {
  let data = { title: __('New Notification'), body: __('You have a new message.'), url: '/' };
  
  if (event.data) {
    try {
      data = event.data.json();
    } catch (e) {
      data = { title: __('Notification'), body: event.data.text(), url: '/' };
    }
  }

  const options = {
    body: data.body,
    icon: data.icon || undefined,
    badge: data.badge || data.icon || undefined,
    tag: data.tag || data.url || 'community-tour-notification',
    renotify: false,
    data: { url: data.url || '/' }
  };

  event.waitUntil(self.registration.showNotification(data.title, options));
});

// Notification click
self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  
  const urlToOpen = getSafeNotificationUrl(event.notification.data?.url);

  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then(windowClients => {
      // Check if there is already a window/tab open with the target URL
      for (let i = 0; i < windowClients.length; i++) {
        const client = windowClients[i];
        if (client.url === urlToOpen && 'focus' in client) {
          return client.focus();
        }
      }
      // If not, open a new window
      if (clients.openWindow) {
        return clients.openWindow(urlToOpen);
      }
    })
  );
});
