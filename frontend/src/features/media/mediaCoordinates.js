export function normalizeCoordinates(latValue, lngValue) {
  const lat = Number(latValue);
  const lng = Number(lngValue);
  if (
    !Number.isFinite(lat)
    || !Number.isFinite(lng)
    || (lat === 0 && lng === 0)
  ) {
    return null;
  }
  return { lat, lng };
}

export function getMediaCoordinates(media) {
  return normalizeCoordinates(media?.lat, media?.lng);
}

export function getStoryCoordinates(story) {
  return normalizeCoordinates(story?.lat, story?.lng);
}

export function getStopCoordinates(stop) {
  if (!Array.isArray(stop?.coords) || stop.coords.length < 2) return null;
  return normalizeCoordinates(stop.coords[0], stop.coords[1]);
}

export function getDistanceKm(first, second) {
  if (!first || !second) return Number.POSITIVE_INFINITY;

  const radiusKm = 6371;
  const toRadians = (value) => (value * Math.PI) / 180;
  const latitudeDelta = toRadians(second.lat - first.lat);
  const longitudeDelta = toRadians(second.lng - first.lng);
  const firstLatitude = toRadians(first.lat);
  const secondLatitude = toRadians(second.lat);
  const haversine = Math.sin(latitudeDelta / 2) ** 2
    + Math.cos(firstLatitude)
      * Math.cos(secondLatitude)
      * Math.sin(longitudeDelta / 2) ** 2;

  return 2 * radiusKm * Math.atan2(
    Math.sqrt(haversine),
    Math.sqrt(1 - haversine),
  );
}
