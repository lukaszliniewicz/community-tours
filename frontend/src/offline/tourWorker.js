import { __ } from '../i18n'

const isTourWorker = (registration) => {
  const { scriptURL = '' } = registration.active || registration.waiting || registration.installing || {};
  try {
    const url = new URL(scriptURL, window.location.href);
    return url.searchParams.get('ct_pwa_file') === 'sw' || url.pathname.endsWith('/ct-sw.js');
  } catch {
    return false;
  }
};

export const stopTourWorkers = async (shouldStop = () => true) => {
  const registrations = await navigator.serviceWorker.getRegistrations();
  await Promise.all(
    registrations
      .filter((registration) => isTourWorker(registration) && shouldStop(registration))
      .map((registration) => registration.unregister()),
  );
};

const getScope = () => {
  const { homeUrl = '/', pwaScope = homeUrl } = window.communityTourData || {};
  return pwaScope;
};

/**
 * Where the app is switched off, now or later, the server sends a worker that
 * removes itself, unless this device says that it keeps a tour.
 */
export const startTourWorker = async ({ hasSavedTours = false } = {}) => {
  const { homeUrl = '/' } = window.communityTourData || {};
  const scope = getScope();
  await stopTourWorkers((registration) => registration.scope !== scope);
  return navigator.serviceWorker.register(`${homeUrl}?ct_pwa_file=sw${hasSavedTours ? '&saved=1' : ''}`, { scope });
};

/** Resolves when the worker has stored the app's own files and answers for the tours. */
export const whenWorkerIsReady = (registration) => new Promise((resolve, reject) => {
  if (registration.active) {
    resolve(registration);
    return;
  }
  const worker = registration.installing || registration.waiting;
  worker?.addEventListener('statechange', () => {
    if (worker.state === 'activated') resolve(registration);
    if (worker.state === 'redundant') reject(new Error(__('The app could not be stored on this device. Please try again.')));
  });
});

/** Only the tour's own page can be opened without a connection, not a tour inside another page. */
export const canWorkOffline = () => {
  if (!('serviceWorker' in navigator) || !('caches' in window) || !window.communityTourData?.pwaScope) return false;
  const scope = new URL(getScope(), window.location.href);
  return scope.origin === window.location.origin
    && window.location.pathname.startsWith(scope.pathname)
    && window.location.pathname !== scope.pathname;
};
