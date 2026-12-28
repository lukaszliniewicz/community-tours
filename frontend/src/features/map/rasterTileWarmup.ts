import type { MapLibreMapProvider } from './mapTypes';

type StopLike = {
  id?: unknown;
  coords?: unknown;
};

type IdleWindow = Window & {
  requestIdleCallback?: (
    callback: () => void,
    options?: { timeout?: number },
  ) => number;
  cancelIdleCallback?: (handle: number) => void;
};

const warmedUrls = new Set<string>();
const MAX_WARMED_URLS = 180;

const finiteCoordinates = (value: unknown): [number, number] | null => {
  if (!Array.isArray(value) || value.length < 2) return null;
  if (
    value[0] === null
    || value[1] === null
    || value[0] === ''
    || value[1] === ''
  ) return null;
  const latitude = Number(value[0]);
  const longitude = Number(value[1]);
  if (
    !Number.isFinite(latitude)
    || !Number.isFinite(longitude)
    || latitude < -85.051129
    || latitude > 85.051129
    || longitude < -180
    || longitude > 180
  ) return null;
  return [latitude, longitude];
};

const getTileCoordinate = (latitude: number, longitude: number, zoom: number) => {
  const scale = 2 ** zoom;
  const x = Math.floor(((longitude + 180) / 360) * scale);
  const latitudeRadians = latitude * Math.PI / 180;
  const y = Math.floor(
    ((1 - Math.asinh(Math.tan(latitudeRadians)) / Math.PI) / 2) * scale,
  );
  return {
    x: Math.max(0, Math.min(scale - 1, x)),
    y: Math.max(0, Math.min(scale - 1, y)),
  };
};

const getQuadkey = (x: number, y: number, zoom: number) => {
  let quadkey = '';
  for (let level = zoom; level > 0; level -= 1) {
    let digit = 0;
    const mask = 1 << (level - 1);
    if ((x & mask) !== 0) digit += 1;
    if ((y & mask) !== 0) digit += 2;
    quadkey += String(digit);
  }
  return quadkey;
};

export const getRasterTileWarmupUrls = (
  provider: MapLibreMapProvider,
  coordinates: [number, number],
  requestedZoom = 14,
): string[] => {
  if (
    provider.cachePolicy !== 'self-hosted-warmable'
    || provider.source.kind !== 'raster-xyz'
    || !provider.source.tiles.length
  ) return [];
  const zoom = Math.max(
    provider.minZoom || 0,
    Math.min(provider.maxZoom || 18, requestedZoom),
  );
  const center = getTileCoordinate(coordinates[0], coordinates[1], zoom);
  const scale = 2 ** zoom;
  const urls: string[] = [];

  for (let yOffset = -1; yOffset <= 1; yOffset += 1) {
    for (let xOffset = -1; xOffset <= 1; xOffset += 1) {
      const x = ((center.x + xOffset) % scale + scale) % scale;
      const xyzY = Math.max(0, Math.min(scale - 1, center.y + yOffset));
      const template = provider.source.tiles[
        Math.abs(x + xyzY) % provider.source.tiles.length
      ];
      const tileY = provider.source.scheme === 'tms'
        ? scale - xyzY - 1
        : xyzY;
      const subdomain = ['a', 'b', 'c', 'd'][Math.abs(x + xyzY) % 4];
      urls.push(
        template
          .replaceAll('{s}', subdomain)
          .replaceAll('{z}', String(zoom))
          .replaceAll('{x}', String(x))
          .replaceAll('{y}', String(tileY))
          .replaceAll('{quadkey}', getQuadkey(x, xyzY, zoom))
          .replaceAll('{r}', ''),
      );
    }
  }
  return Array.from(new Set(urls));
};

const shouldWarmTiles = () => {
  if (typeof navigator === 'undefined') return false;
  const connection = (navigator as Navigator & {
    connection?: { saveData?: boolean; effectiveType?: string };
  }).connection;
  return !connection?.saveData
    && connection?.effectiveType !== 'slow-2g'
    && connection?.effectiveType !== '2g';
};

export const findNextWarmupStop = (
  stops: StopLike[],
  activeStep: unknown,
): StopLike | null => {
  const validStops = stops.filter((stop) => finiteCoordinates(stop.coords));
  if (!validStops.length) return null;
  const activeIndex = validStops.findIndex(
    (stop) => String(stop.id) === String(activeStep),
  );
  if (activeIndex < 0) return validStops[0];
  return validStops[activeIndex + 1] || null;
};

export const scheduleRasterTileWarmup = ({
  provider,
  stop,
}: {
  provider: MapLibreMapProvider;
  stop: StopLike | null;
}): (() => void) => {
  const coordinates = finiteCoordinates(stop?.coords);
  if (!coordinates || !shouldWarmTiles()) return () => {};
  const urls = getRasterTileWarmupUrls(provider, coordinates)
    .filter((url) => !warmedUrls.has(url));
  if (!urls.length) return () => {};

  const controller = new AbortController();
  let cancelled = false;
  const idleWindow = window as IdleWindow;
  const run = () => {
    if (cancelled) return;
    urls.forEach((url) => {
      warmedUrls.add(url);
      void fetch(url, {
        method: 'GET',
        cache: 'force-cache',
        credentials: new URL(url, window.location.href).origin === window.location.origin
          ? 'same-origin'
          : 'omit',
        referrerPolicy: 'strict-origin',
        signal: controller.signal,
      }).catch(() => {});
    });
    while (warmedUrls.size > MAX_WARMED_URLS) {
      const oldest = warmedUrls.values().next().value;
      if (typeof oldest !== 'string') break;
      warmedUrls.delete(oldest);
    }
  };
  const usesIdleCallback = typeof idleWindow.requestIdleCallback === 'function';
  const idleHandle = usesIdleCallback
    ? idleWindow.requestIdleCallback!(run, { timeout: 4_000 })
    : window.setTimeout(run, 1_500);

  return () => {
    cancelled = true;
    controller.abort();
    if (usesIdleCallback && idleWindow.cancelIdleCallback) {
      idleWindow.cancelIdleCallback(idleHandle);
    } else {
      window.clearTimeout(idleHandle);
    }
  };
};
