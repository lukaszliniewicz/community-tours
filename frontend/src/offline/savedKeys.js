/**
 * Where the parts of a saved tour are filed in the browser's Cache Storage.
 * The page and the service worker share these names.
 */
export const SAVED_CACHE_PREFIX = 'community-tour-saved-';

export const savedCacheName = (tourId) => `${SAVED_CACHE_PREFIX}${tourId}`;

/** The address of the tour's page, without what follows the question mark. */
export const savedPageKey = (address) => {
  const { origin, pathname } = new URL(address);
  return `${origin}${pathname.replace(/\/*$/, '/')}?ct_saved_page=1`;
};

const PHOTO_ROUTE = /community-tour\/v1\/media\/(\d+)\/(?:derivative\/([a-z0-9_-]+)|(original))/;

/** The photo behind one of the plugin's own addresses, or null. */
export const parsePhotoAddress = (address) => {
  // Without pretty permalinks the route is in the query, with its slashes encoded.
  const match = String(address || '').replace(/%2F/gi, '/').match(PHOTO_ROUTE);
  if (!match) return null;
  return {
    id: match[1],
    // One photo in one size. The version changes when the photo is turned or replaced.
    edition: `${match[2] || match[3]}:${/[?&]v=([^&#]+)/.exec(address)?.[1] || ''}`,
  };
};

export const savedPhotoKey = (origin, id) => `${origin}/?ct_saved_photo=${id}`;

/**
 * An address below the tours, because the worker answers only there. The
 * signature in the address of a protected file is a new one every few hours.
 */
export const savedFileKey = (scope, address) => (
  `${scope}?ct_saved_file=${encodeURIComponent(String(address).replace(/ct_media_(?:exp|sig)=[^&#]*&?/g, ''))}`
);
