const isWithin = (value, limit) => (
  value !== null
  && value !== ''
  && Number.isFinite(Number(value))
  && Math.abs(Number(value)) <= limit
);

/** A stop without a location is stored as null or as 0,0. */
export const hasValidCoordinates = (value) => (
  Array.isArray(value)
  && isWithin(value[0], 90)
  && isWithin(value[1], 180)
  && (Number(value[0]) !== 0 || Number(value[1]) !== 0)
);

export const getDistanceKm = (first, second) => {
  if (!hasValidCoordinates(first) || !hasValidCoordinates(second)) return Infinity;

  const radiusKm = 6371;
  const firstLat = Number(first[0]);
  const firstLng = Number(first[1]);
  const secondLat = Number(second[0]);
  const secondLng = Number(second[1]);
  const latitudeDelta = (secondLat - firstLat) * Math.PI / 180;
  const longitudeDelta = (secondLng - firstLng) * Math.PI / 180;
  const haversine = (
    Math.sin(latitudeDelta / 2) ** 2
    + Math.cos(firstLat * Math.PI / 180)
      * Math.cos(secondLat * Math.PI / 180)
      * Math.sin(longitudeDelta / 2) ** 2
  );

  return radiusKm * (2 * Math.atan2(Math.sqrt(haversine), Math.sqrt(1 - haversine)));
};

export const groupProximateStops = (
  stops,
  { enabled = true, thresholdKm = 0.1 } = {},
) => {
  const safeThresholdKm = Math.max(0.001, Number(thresholdKm) || 0.1);
  const grouped = [];
  for (const stop of stops || []) {
    if (!hasValidCoordinates(stop?.coords)) continue;
    const nearby = enabled && grouped.find((group) => (
      getDistanceKm(group.center, stop.coords) < safeThresholdKm
    ));
    if (nearby) nearby.stops.push(stop);
    else grouped.push({ center: stop.coords, stops: [stop] });
  }
  return grouped;
};
