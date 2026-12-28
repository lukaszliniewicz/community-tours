import type {
  CameraState,
  CameraTransition,
  MapPoint,
} from './mapTypes';

const EARTH_RADIUS_KM = 6371;

export const getMapDistanceKm = (first: MapPoint, second: MapPoint): number => {
  const firstLat = Number(first.lat);
  const firstLng = Number(first.lng);
  const secondLat = Number(second.lat);
  const secondLng = Number(second.lng);
  if (![firstLat, firstLng, secondLat, secondLng].every(Number.isFinite)) return Infinity;

  const latitudeDelta = (secondLat - firstLat) * Math.PI / 180;
  const longitudeDelta = (secondLng - firstLng) * Math.PI / 180;
  const haversine = (
    Math.sin(latitudeDelta / 2) ** 2
    + Math.cos(firstLat * Math.PI / 180)
      * Math.cos(secondLat * Math.PI / 180)
      * Math.sin(longitudeDelta / 2) ** 2
  );
  return EARTH_RADIUS_KM * (2 * Math.atan2(Math.sqrt(haversine), Math.sqrt(1 - haversine)));
};

export const getCameraTransition = ({
  current,
  target,
  reducedMotion = false,
}: {
  current: Required<Pick<CameraState, 'lat' | 'lng' | 'zoom'>>;
  target: CameraState;
  reducedMotion?: boolean;
}): CameraTransition => {
  const distanceKm = getMapDistanceKm(current, target);
  const explicitZoom = Number.isFinite(Number(target.zoom));
  const targetZoom = explicitZoom
    ? Math.max(0, Math.min(24, Number(target.zoom)))
    : (current.zoom > 15 && distanceKm < 8 ? current.zoom : 15);

  if (reducedMotion || !Number.isFinite(distanceKm) || distanceKm >= 50) {
    return { mode: 'jump', duration: 0, targetZoom, distanceKm };
  }
  if (distanceKm <= 2) {
    return { mode: 'ease', duration: 320, targetZoom, distanceKm };
  }
  return { mode: 'ease', duration: 560, targetZoom, distanceKm };
};

/** Room for the buttons and labels that lie over the map. */
export const getCameraPadding = (layout: string, viewportWidth: number) => {
  if (viewportWidth >= 768) return { top: 48, right: 48, bottom: 48, left: 48 };
  return layout === 'timeline'
    ? { top: 72, right: 24, bottom: 40, left: 24 }
    : { top: 124, right: 24, bottom: 160, left: 24 };
};

/**
 * A stop's card stands on its pin. The pin goes this far below the middle, so that the card is
 * not under the title.
 */
export const getCardOffset = (padding: { top: number; bottom: number }, viewportHeight: number) => (
  Math.max(0, Math.min(210, (viewportHeight - padding.top - padding.bottom) / 2 - 20))
);

export const prefersReducedMapMotion = () => (
  typeof window !== 'undefined'
  && typeof window.matchMedia === 'function'
  && window.matchMedia('(prefers-reduced-motion: reduce)').matches
);
