import polyline from '@mapbox/polyline';

const toCoordinates = (line, precision = 5) => polyline.decode(line, precision).map(([latitude, longitude]) => [longitude, latitude]);

/**
 * Drawn, imported and rail lines arrive encoded, which takes a tenth of the
 * space; the map draws GeoJSON. They are for viewing only and must not be saved.
 */
export const readRouteLines = (legs) => Object.fromEntries(
    Object.entries(legs || {}).map(([key, { lines, ...leg }]) => [
        key,
        lines ? { ...leg, geometry: { type: 'MultiLineString', coordinates: lines.map((line) => toCoordinates(line)) } } : leg,
    ]),
);

/** The line of one leg as lists of [longitude, latitude]. Empty where the stops are only joined by a straight one. */
export const getLegLines = ({ geometry, mode = '' }) => {
    if (geometry?.type === 'MultiLineString') return geometry.coordinates;
    if (typeof geometry !== 'string' || !/^(google|stadia)_/.test(mode)) return [];
    return [toCoordinates(geometry, mode.startsWith('google_') ? 5 : 6)];
};
