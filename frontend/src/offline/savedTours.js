import { create } from 'zustand';

import { ApiError } from '../api/client';
import { fetchOpening, readOpeningPart } from '../store/tourOpening';
import { getMediaDisplayUrl, getMediaType, getStopGalleryMedia, getStoryMedia } from '../utils/mediaUtils';
import {
  SAVED_CACHE_PREFIX,
  parsePhotoAddress,
  savedCacheName,
  savedFileKey,
  savedPageKey,
  savedPhotoKey,
} from './savedKeys';
import { canWorkOffline, startTourWorker, stopTourWorkers, whenWorkerIsReady } from './tourWorker';
import { __, sprintf } from '../i18n';

const DOWNLOADS_AT_ONCE = 4;
// The site limits what one address may ask for, and a hotel's Wi-Fi is one address for the whole group.
const DOWNLOAD_INTERVAL_MS = 200;
const SITE_PATIENCE_MS = 10000;
const MAX_ATTEMPTS = 3;
const MAX_PHOTO_BYTES = 5 * 1024 * 1024;
const MAX_FILE_BYTES = 30 * 1024 * 1024;

/** What a page needs to start, without the login key, the log-out link or the site's own keys. */
const PAGE_SETTINGS = ['apiUrl', 'baseSlug', 'docsPageUrl', 'homeUrl', 'isLoggedIn', 'language', 'loginUrl', 'pwaEnabled', 'pwaScope', 'translations', 'userId', 'userName'];
/** Access links and the map's settings, which may hold a key, stay out. The lines are read again from the short form. */
const LEFT_OUT = new Set(['share_token', 'map_provider_config', 'map_tile_url', 'parsed_route_legs']);

/** What this device keeps of the open tour. `copy` is null when there is nothing. */
export const useSavedCopy = create(() => ({ copy: null, isSaving: false, done: 0, total: 0, error: '' }));

const pageData = () => window.communityTourData || {};
const currentUserId = () => Number(pageData().userId) || 0;
const isPageKey = ({ url }) => url.includes('?ct_saved_page=');
const isSaved = async (tourId) => 'caches' in window && caches.has(savedCacheName(tourId));

const findPage = async (cacheName) => {
  const cache = await caches.open(cacheName);
  const request = (await cache.keys()).find(isPageKey);
  return request ? cache.match(request) : undefined;
};

const savedCacheNames = async () => (
  'caches' in window ? (await caches.keys()).filter((name) => name.startsWith(SAVED_CACHE_PREFIX)) : []
);

export const hasSavedTours = async () => (await savedCacheNames()).length > 0;

const getOwner = (page) => Number(page?.headers.get('X-Saved-By')) || 0;

/**
 * Who used the site here last, also when their login has run out: 0 after a
 * log-out, null if unknown. The page of a copy names only the copy's owner, so
 * there the site's cookie decides.
 */
const lastUserId = () => {
  if (!pageData().isSavedCopy && currentUserId()) return currentUserId();
  const cookie = /(?:^|; )ct_device_user=(\d+)/.exec(document.cookie);
  return cookie ? Number(cookie[1]) : null;
};

let othersForgotten = null;

/** A copy may hold what only its owner may read. It goes when they log out and when somebody else logs in here. */
const forgetCopiesOfOthers = () => {
  othersForgotten = othersForgotten || (async () => {
    const userId = lastUserId();
    if (userId === null) return;
    await Promise.all((await savedCacheNames()).map(async (name) => {
      const owner = getOwner(await findPage(name));
      if (owner && owner !== userId) await caches.delete(name);
    }));
  })();
  return othersForgotten;
};

const getStops = (tour) => (tour.opening?.itinerary?.body || []).flatMap((day) => day.stops || []);

/** One picture of each photo: the first of a stop as wide as a phone needs it, the others small. */
export const listPhotos = (tour) => {
  const photos = new Map();
  const add = (media, profile) => {
    const url = getMediaDisplayUrl(media, profile);
    const photo = parsePhotoAddress(url);
    // Without a still picture this is the address of the whole video.
    if (getMediaType(media) === 'video' && photo?.edition.startsWith('original')) return;
    if (photo && !photos.has(photo.id)) photos.set(photo.id, { ...photo, url });
  };
  const galleries = getStops(tour).map(getStopGalleryMedia);
  galleries.forEach(([first]) => first && add(first, 'card'));
  galleries.flat().forEach((media) => add(media, 'thumb'));
  const { profile, stories } = tour.opening || {};
  [...(Array.isArray(stories?.body) ? stories.body : []), ...(profile?.body?.stories || [])]
    .flatMap(getStoryMedia)
    .forEach((media) => add(media, 'thumb'));
  return [...photos.values()];
};

const listFiles = (tour) => {
  const documents = [tour, ...getStops(tour)].flatMap((holder) => holder.documents || []);
  const urls = documents.map(({ url }) => url).filter((url) => {
    try {
      return new URL(url).origin === window.location.origin;
    } catch {
      return false;
    }
  });
  return [...new Set(urls)];
};

const pause = (milliseconds) => new Promise((resolve) => { setTimeout(resolve, milliseconds); });

let nextDownloadAt = 0;

const waitForTurn = async () => {
  const now = Date.now();
  nextDownloadAt = Math.max(now, nextDownloadAt + DOWNLOAD_INTERVAL_MS);
  if (nextDownloadAt > now) await pause(nextDownloadAt - now);
};

/** The server slows down whoever asks for many photos at once, so a refusal of that kind is only a pause. */
const download = async (url, maxBytes) => {
  for (let attempt = 1; ; attempt += 1) {
    await waitForTurn();
    const response = await fetch(url, { credentials: 'same-origin' });
    if (response.ok) {
      if (Number(response.headers.get('Content-Length')) <= maxBytes) return response;
      await response.body?.cancel();
      throw new Error(__('Too large to keep.'));
    }
    if (![429, 503].includes(response.status) || attempt === MAX_ATTEMPTS) throw new Error(sprintf(__('Status %s'), response.status));
    await pause(attempt * 2000);
  }
};

const isFull = (error) => error?.name === 'QuotaExceededError';

const downloadPhoto = async (cache, key, { edition, url }) => {
  const blob = await (await download(url, MAX_PHOTO_BYTES)).blob();
  await cache.put(key, new Response(blob, {
    headers: { 'Content-Type': blob.type, 'Content-Length': String(blob.size), 'X-Photo-Edition': edition },
  }));
};

const downloadFile = async (cache, key, url) => {
  const response = await download(url, MAX_FILE_BYTES);
  const type = response.headers.get('Content-Type') || '';
  if (/html/i.test(type)) {
    await response.body?.cancel();
    throw new Error(__('A page of the site, not a document.'));
  }
  const blob = await response.blob();
  const name = decodeURIComponent(new URL(url).pathname.split('/').pop() || 'document').replace(/[^\w.-]+/g, '-');
  await cache.put(key, new Response(blob, {
    headers: { 'Content-Type': type, 'Content-Length': String(blob.size), 'Content-Disposition': `inline; filename="${name}"` },
  }));
};

/** Fetches what the copy does not have yet and drops what the tour no longer shows. */
const storeParts = async (cache, photos, files) => {
  const { origin } = window.location;
  const wanted = new Map([
    ...files.map((url) => [savedFileKey(pageData().pwaScope, url), (key) => downloadFile(cache, key, url)]),
    ...photos.map((photo) => [savedPhotoKey(origin, photo.id), (key) => downloadPhoto(cache, key, photo)]),
  ]);
  const editions = new Map(photos.map((photo) => [savedPhotoKey(origin, photo.id), photo.edition]));

  await Promise.all((await cache.keys()).filter((request) => !isPageKey(request)).map(async (request) => {
    if (!wanted.has(request.url)) {
      await cache.delete(request);
      return;
    }
    const edition = (await cache.match(request)).headers.get('X-Photo-Edition') || '';
    if (edition === (editions.get(request.url) || '')) wanted.delete(request.url);
  }));

  const queue = [...wanted];
  let done = 0;
  let fullError = null;
  useSavedCopy.setState({ done, total: queue.length });
  await Promise.all(Array.from({ length: DOWNLOADS_AT_ONCE }, async () => {
    while (queue.length > 0 && !fullError) {
      const [key, store] = queue.shift();
      try {
        await store(key);
      } catch (error) {
        // One that is missing is counted as missing, and fetched the next time.
        if (isFull(error)) fullError = error;
      }
      done += 1;
      useSavedCopy.setState({ done });
    }
  }));
  if (fullError) throw fullError;
};

const storeTour = async (tourId, tour, { withParts = true } = {}) => {
  // A tour that came without its days must not replace a good copy.
  readOpeningPart(tour, 'itinerary');
  const photos = listPhotos(tour);
  const files = listFiles(tour);
  const settings = pageData();
  const body = JSON.stringify({
    title: tour.name,
    language: document.documentElement.lang || 'en',
    tourId: String(tourId),
    settings: Object.fromEntries(PAGE_SETTINGS.map((name) => [name, settings[name]])),
    tour,
  }, (key, value) => (LEFT_OUT.has(key) ? undefined : value));

  const cache = await caches.open(savedCacheName(tourId));
  const key = savedPageKey(window.location.href);
  await cache.put(key, new Response(body, {
    headers: {
      'Content-Type': 'application/json',
      'Content-Length': String(new Blob([body]).size),
      'X-Saved-At': new Date().toISOString(),
      'X-Saved-By': String(currentUserId()),
      'X-Saved-Through-Link': settings.shareToken ? '1' : '0',
      'X-Saved-Parts': String(photos.length + files.length),
    },
  }));
  // The tour may have had another address when it was saved.
  await Promise.all((await cache.keys())
    .filter((request) => isPageKey(request) && request.url !== key)
    .map((request) => cache.delete(request)));

  if (withParts) await storeParts(cache, photos, files);
};

/** Looks up what this device keeps of the tour. */
export const describeCopy = async (tourId) => {
  let copy = null;
  if (await isSaved(tourId)) {
    const cache = await caches.open(savedCacheName(tourId));
    const page = await findPage(savedCacheName(tourId));
    if (page) {
      const parts = await cache.matchAll();
      copy = {
        savedAt: page.headers.get('X-Saved-At'),
        bytes: parts.reduce((sum, part) => sum + (Number(part.headers.get('Content-Length')) || 0), 0),
        missing: Math.max(0, Number(page.headers.get('X-Saved-Parts')) - (parts.length - 1)),
      };
    }
  }
  useSavedCopy.setState({ copy });
  return copy;
};

export const forgetTour = async (tourId) => {
  if (!('caches' in window)) return;
  await caches.delete(savedCacheName(tourId));
  useSavedCopy.setState({ copy: null, error: '' });
  if (Number(pageData().pwaEnabled) !== 1 && !(await hasSavedTours())) await stopTourWorkers();
};

/**
 * The site has refused the tour. The copy goes too when the tour was deleted or
 * closed to its owner, but not for a passing fault, a login that has run out,
 * or a visit without the link that opened it.
 */
export const forgetIfClosed = async (tourId, error) => {
  await forgetCopiesOfOthers();
  if (!(await isSaved(tourId))) return;
  const page = await findPage(savedCacheName(tourId));
  const cameWithLink = page?.headers.get('X-Saved-Through-Link') === '1' && !pageData().shareToken;
  const isClosed = error.code === 'forbidden' && error.status === 403 && getOwner(page) === currentUserId() && !cameWithLink;
  if (isClosed || (error.code === 'not_found' && error.status === 404)) await forgetTour(tourId);
};

const describeFailure = (error) => (isFull(error)
  ? __('There is no more room on this device. The days and stops are saved, some pictures are not.')
  : error.message || __('The tour could not be saved. Please try again.'));

const keepBusy = async (tourId, work) => {
  if (useSavedCopy.getState().isSaving) return;
  useSavedCopy.setState({ isSaving: true, done: 0, total: 0, error: '' });
  try {
    await work();
  } catch (error) {
    useSavedCopy.setState({ error: describeFailure(error) });
  } finally {
    await describeCopy(tourId).catch(() => {});
    useSavedCopy.setState({ isSaving: false });
  }
};

/** Saves the tour as it is now, or brings the copy up to date. */
export const saveTour = (tourId) => keepBusy(tourId, async () => {
  // Without this a browser that runs short of space may drop the copy.
  void navigator.storage?.persist?.().catch(() => {});
  const [tour] = await Promise.all([fetchOpening(tourId), startTourWorker({ hasSavedTours: true }).then(whenWorkerIsReady)]);
  await storeTour(tourId, tour);
});

/** Pictures can wait for Wi-Fi. The text has already been loaded. */
const isMeteredConnection = () => Boolean(navigator.connection?.saveData || navigator.connection?.type === 'cellular');

/** Every visit with a connection brings the copy up to date, for the person who made it. */
export const refreshCopy = async (tourId, tour) => {
  if (!canWorkOffline()) return;
  await forgetCopiesOfOthers();
  if (!(await isSaved(tourId))) return;
  const owner = getOwner(await findPage(savedCacheName(tourId)));
  // A visitor sees less than the member whose login has run out.
  if (owner && owner !== currentUserId()) {
    await describeCopy(tourId);
    return;
  }
  await keepBusy(tourId, () => storeTour(tourId, tour, { withParts: !isMeteredConnection() }));
  useSavedCopy.setState({ error: '' });
};

const withSavedFiles = (holder, savedKeys) => ({
  ...holder,
  documents: (holder.documents || []).map((item) => {
    const key = savedFileKey(pageData().pwaScope, item.url);
    return savedKeys.has(key) ? { ...item, url: key } : item;
  }),
});

const readCopy = async (tourId) => {
  await forgetCopiesOfOthers();
  if (!(await isSaved(tourId))) return null;
  const page = await findPage(savedCacheName(tourId));
  if (!page) return null;
  const { tour } = await page.json();
  const savedKeys = new Set((await (await caches.open(savedCacheName(tourId))).keys()).map(({ url }) => url));
  tour.opening.itinerary.body = (tour.opening.itinerary.body || []).map((day) => ({
    ...day,
    stops: (day.stops || []).map((stop) => withSavedFiles(stop, savedKeys)),
  }));
  return { ...withSavedFiles(tour, savedKeys), saved_at: page.headers.get('X-Saved-At') };
};

/** With a copy at hand, nobody needs to wait for a connection that hangs. */
const fetchInTime = async (tourId) => {
  const answer = fetchOpening(tourId);
  answer.catch(() => {});
  if (!(await isSaved(tourId))) return answer;
  let timer;
  const deadline = new Promise((resolve, reject) => {
    timer = setTimeout(() => reject(new ApiError(__('The server takes too long to answer. Please try again.'), { code: 'network_error' })), SITE_PATIENCE_MS);
  });
  return Promise.race([answer, deadline]).finally(() => clearTimeout(timer));
};

const cannotAnswer = ({ code, status }) => code === 'network_error' || status === 429 || status >= 500;

/** The tour from the site or, when that cannot answer, as this device keeps it. That one has `saved_at`. */
export const openTour = async (tourId) => {
  let failure = new ApiError(__('This tour is not saved on this device. Connect to the internet and try again.'), { code: 'network_error' });
  if (!pageData().isSavedCopy) {
    try {
      return await fetchInTime(tourId);
    } catch (error) {
      if (!cannotAnswer(error)) throw error;
      failure = error;
    }
  }
  const copy = await readCopy(tourId).catch(() => null);
  if (!copy) throw failure;
  return copy;
};
