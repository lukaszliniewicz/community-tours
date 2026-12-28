import type {
  Feature,
  FeatureCollection,
  GeoJsonProperties,
  Geometry,
  LineString,
  MultiLineString,
  Point,
} from 'geojson';
import polyline from '@mapbox/polyline';

import { getStopColorHex, getStopTextHex } from '../../utils/stopColor';
import { __ } from '../../i18n';

type StopRecord = {
  id?: string | number;
  coords?: unknown;
  marker_label?: unknown;
  sort_order?: unknown;
  color?: unknown;
  title?: unknown;
  [key: string]: unknown;
};

type StopGroup = {
  center: unknown;
  stops: StopRecord[];
};

type RouteLeg = {
  mode?: unknown;
  geometry?: unknown;
  distance?: unknown;
};

type RouteLegs = Record<string, RouteLeg>;

export type RouteFeatureProperties = {
  id: string;
  color: string;
  opacity: number;
  width: number;
  pattern: 'solid' | 'walk' | 'transit';
};

export type MapLocationFeatureProperties = {
  id: string;
  kind: 'story' | 'bookmark' | 'photo' | 'gps';
  color: string;
  title: string;
  accuracy?: number;
};

const finiteCoordinateNumber = (value: unknown): number | null => {
  if (
    value === null
    || value === undefined
    || typeof value === 'boolean'
    || (typeof value === 'string' && !value.trim())
  ) return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
};

const finiteCoordinates = (value: unknown): [number, number] | null => {
  if (!Array.isArray(value) || value.length < 2) return null;
  const latitude = finiteCoordinateNumber(value[0]);
  const longitude = finiteCoordinateNumber(value[1]);
  if (latitude === null || longitude === null) return null;
  if (latitude < -90 || latitude > 90 || longitude < -180 || longitude > 180) return null;
  if (latitude === 0 && longitude === 0) return null;
  return [latitude, longitude];
};

const idsMatch = (left: unknown, right: unknown) => String(left) === String(right);

export const buildStopFeatureCollection = (
  groups: StopGroup[],
  activeStep: unknown,
  pinStyle: unknown,
): FeatureCollection<Point> => ({
  type: 'FeatureCollection',
  features: groups.flatMap((group, groupIndex) => {
    const coordinates = finiteCoordinates(group.center);
    const stops = Array.isArray(group.stops) ? group.stops : [];
    if (!coordinates || !stops.length) return [];
    const activeStop = stops.find((stop) => idsMatch(stop.id, activeStep));
    const primaryStop = activeStop || stops[0];
    const stopIds = stops
      .map((stop) => String(stop.id ?? ''))
      .filter(Boolean);
    const groupId = `stops-${stopIds.join('-') || groupIndex}`;
    const color = getStopColorHex(primaryStop.color);
    const shape = pinStyle === 'square' || pinStyle === 'teardrop' ? pinStyle : 'circle';
    const label = stops.length > 1
      ? String(stops.length)
      : String(primaryStop.marker_label || primaryStop.sort_order || '');

    return [{
      type: 'Feature',
      id: groupId,
      geometry: {
        type: 'Point',
        coordinates: [coordinates[1], coordinates[0]],
      },
      properties: {
        groupId,
        stopIds: JSON.stringify(stopIds),
        count: stops.length,
        label: label.slice(0, 12),
        color,
        textColor: getStopTextHex(primaryStop.color),
        shape,
        // Named after what it shows, so an edited stop gets a new picture.
        iconKey: `ct-stop-${shape}-${color}-${label.slice(0, 5)}`,
        active: Boolean(activeStop),
        title: String(primaryStop.title || ''),
      },
    } satisfies Feature<Point>];
  }),
});

const getRouteAppearance = (
  index: number,
  activeIndex: number,
  leg: RouteLeg | undefined,
) => {
  const mode = typeof leg?.mode === 'string' ? leg.mode : '';
  let color = '#4f46e5';
  let opacity = 0.8;
  let width = mode === 'google_transit' || mode === 'google_walk' || mode.includes('pedestrian')
    ? 4
    : 6;

  if (activeIndex !== -1) {
    if (index === activeIndex) {
      color = '#f59e0b';
      opacity = 1;
      width = 6;
    } else if (index === activeIndex - 1) {
      opacity = 1;
      width = 6;
    } else {
      color = '#cbd5e1';
      opacity = 0.4;
    }
  }

  const pattern = mode === 'google_walk' || mode === 'stadia_pedestrian'
    ? 'walk'
    : (mode === 'google_transit' || mode === 'osm_rail' ? 'transit' : 'solid');
  return { color, opacity, width, pattern } as const;
};

const getLineGeometry = (
  stop: StopRecord,
  nextStop: StopRecord,
  leg: RouteLeg | undefined,
): LineString | MultiLineString | null => {
  const start = finiteCoordinates(stop.coords);
  const end = finiteCoordinates(nextStop.coords);
  if (!start || !end) return null;
  const mode = typeof leg?.mode === 'string' ? leg.mode : '';

  // A leg whose route could not be calculated has no geometry and gets the straight line below.
  if (typeof leg?.geometry === 'string' && (mode.startsWith('google_') || mode.startsWith('stadia_'))) {
    const decoded = polyline.decode(leg.geometry, mode.startsWith('google_') ? 5 : 6);
    if (decoded.length > 1) {
      return {
        type: 'LineString',
        coordinates: decoded.map(([latitude, longitude]) => [longitude, latitude]),
      };
    }
  }

  if (leg?.geometry && ['custom_draw', 'file_import', 'osm_rail'].includes(mode)) {
    try {
      const parsed = typeof leg.geometry === 'string'
        ? JSON.parse(leg.geometry) as unknown
        : leg.geometry;
      if (!parsed || typeof parsed !== 'object') return null;
      const record = parsed as Record<string, unknown>;
      const geometry = record.type === 'Feature'
        ? (record.geometry as Record<string, unknown> | undefined)
        : record;
      if (geometry?.type === 'LineString' && Array.isArray(geometry.coordinates)) {
        return { type: 'LineString', coordinates: geometry.coordinates as LineString['coordinates'] };
      }
      if (geometry?.type === 'MultiLineString' && Array.isArray(geometry.coordinates)) {
        return { type: 'MultiLineString', coordinates: geometry.coordinates as MultiLineString['coordinates'] };
      }
      if (record.type === 'FeatureCollection' && Array.isArray(record.features)) {
        const lines = record.features.flatMap((feature) => {
          if (!feature || typeof feature !== 'object') return [];
          const candidate = (feature as Record<string, unknown>).geometry;
          if (!candidate || typeof candidate !== 'object') return [];
          const candidateRecord = candidate as Record<string, unknown>;
          if (candidateRecord.type === 'LineString' && Array.isArray(candidateRecord.coordinates)) {
            return [candidateRecord.coordinates as LineString['coordinates']];
          }
          if (candidateRecord.type === 'MultiLineString' && Array.isArray(candidateRecord.coordinates)) {
            return candidateRecord.coordinates as MultiLineString['coordinates'];
          }
          return [];
        });
        return lines.length ? { type: 'MultiLineString', coordinates: lines } : null;
      }
    } catch {
      return null;
    }
  }

  return {
    type: 'LineString',
    coordinates: [[start[1], start[0]], [end[1], end[0]]],
  };
};

export const buildRouteFeatureCollections = (
  stops: StopRecord[],
  routeLegs: RouteLegs,
  activeStep: unknown,
  enabled = true,
): Record<'solid' | 'walk' | 'transit', FeatureCollection<LineString | MultiLineString, RouteFeatureProperties>> => {
  const collections = {
    solid: { type: 'FeatureCollection', features: [] },
    walk: { type: 'FeatureCollection', features: [] },
    transit: { type: 'FeatureCollection', features: [] },
  } as Record<'solid' | 'walk' | 'transit', FeatureCollection<LineString | MultiLineString, RouteFeatureProperties>>;
  if (!enabled) return collections;

  const activeIndex = activeStep === null || activeStep === undefined
    ? -1
    : stops.findIndex((stop) => idsMatch(stop.id, activeStep));

  for (let index = 0; index < stops.length - 1; index += 1) {
    const stop = stops[index];
    const nextStop = stops[index + 1];
    const legKey = `${stop.id}_${nextStop.id}`;
    const leg = routeLegs?.[legKey];
    const geometry = getLineGeometry(stop, nextStop, leg);
    if (!geometry) continue;
    const appearance = getRouteAppearance(index, activeIndex, leg);
    collections[appearance.pattern].features.push({
      type: 'Feature',
      id: `route-${legKey}`,
      geometry,
      properties: {
        id: legKey,
        ...appearance,
      },
    });
  }

  return collections;
};

export const parseAnnotationFeatureCollection = (
  value: unknown,
): FeatureCollection<Geometry, GeoJsonProperties> => {
  if (!value) return { type: 'FeatureCollection', features: [] };
  try {
    const parsed = typeof value === 'string' ? JSON.parse(value) as unknown : value;
    if (!parsed || typeof parsed !== 'object') throw new Error('Annotations must be GeoJSON.');
    const record = parsed as Record<string, unknown>;
    if (record.type === 'FeatureCollection' && Array.isArray(record.features)) {
      return {
        type: 'FeatureCollection',
        features: record.features.filter((feature): feature is Feature<Geometry> => (
          Boolean(feature)
          && typeof feature === 'object'
          && (feature as Record<string, unknown>).type === 'Feature'
        )),
      };
    }
    if (record.type === 'Feature') {
      return {
        type: 'FeatureCollection',
        features: [record as unknown as Feature<Geometry>],
      };
    }
    return { type: 'FeatureCollection', features: [] };
  } catch {
    return { type: 'FeatureCollection', features: [] };
  }
};

const circlePolygon = (
  longitude: number,
  latitude: number,
  radiusMeters: number,
): Geometry => {
  const earthRadiusMeters = 6_371_008.8;
  const angularDistance = radiusMeters / earthRadiusMeters;
  const latitudeRadians = latitude * Math.PI / 180;
  const longitudeRadians = longitude * Math.PI / 180;
  const coordinates: Array<[number, number]> = [];
  const steps = 64;
  for (let step = 0; step <= steps; step += 1) {
    const bearing = (step / steps) * Math.PI * 2;
    const targetLatitude = Math.asin(
      Math.sin(latitudeRadians) * Math.cos(angularDistance)
      + Math.cos(latitudeRadians) * Math.sin(angularDistance) * Math.cos(bearing),
    );
    const targetLongitude = longitudeRadians + Math.atan2(
      Math.sin(bearing) * Math.sin(angularDistance) * Math.cos(latitudeRadians),
      Math.cos(angularDistance) - Math.sin(latitudeRadians) * Math.sin(targetLatitude),
    );
    coordinates.push([
      ((targetLongitude * 180 / Math.PI + 540) % 360) - 180,
      targetLatitude * 180 / Math.PI,
    ]);
  }
  return { type: 'Polygon', coordinates: [coordinates] };
};

/**
 * MapLibre circle layers are pixel-sized. Convert editor circles to bounded
 * geodesic polygons so their saved radius remains correct at every zoom.
 */
export const buildMapLibreAnnotationFeatureCollection = (
  annotations: FeatureCollection<Geometry, GeoJsonProperties>,
): FeatureCollection<Geometry, GeoJsonProperties> => ({
  type: 'FeatureCollection',
  features: annotations.features.map((feature) => {
    const radius = Number(feature.properties?.radius);
    if (
      feature.geometry?.type !== 'Point'
      || !Number.isFinite(radius)
      || radius <= 0
      || radius > 1_000_000
    ) return feature;
    const [longitude, latitude] = feature.geometry.coordinates;
    if (!Number.isFinite(longitude) || !Number.isFinite(latitude)) return feature;
    return {
      ...feature,
      geometry: circlePolygon(longitude, latitude, radius),
      properties: {
        ...feature.properties,
        __communityTourCircle: true,
      },
    };
  }),
});

const coordinateRecord = (item: Record<string, unknown>): [number, number] | null => {
  const latitude = finiteCoordinateNumber(item.lat);
  const longitude = finiteCoordinateNumber(item.lng);
  if (latitude === null || longitude === null) return null;
  if (latitude < -90 || latitude > 90 || longitude < -180 || longitude > 180) return null;
  if (latitude === 0 && longitude === 0) return null;
  return [latitude, longitude];
};

export const buildLocationFeatureCollection = ({
  bookmarks = [],
  stories = [],
  photoLocationTarget,
  gpsPosition,
}: {
  bookmarks?: Array<Record<string, unknown>>;
  stories?: Array<Record<string, unknown>>;
  photoLocationTarget?: Record<string, unknown> | null;
  gpsPosition?: Record<string, unknown> | null;
}): FeatureCollection<Point, MapLocationFeatureProperties> => {
  const features: Array<Feature<Point, MapLocationFeatureProperties>> = [];
  const append = (
    item: Record<string, unknown>,
    kind: MapLocationFeatureProperties['kind'],
    color: string,
    title: string,
  ) => {
    const coordinates = coordinateRecord(item);
    if (!coordinates) return;
    features.push({
      type: 'Feature',
      id: `${kind}-${String(item.id || 'current')}`,
      geometry: { type: 'Point', coordinates: [coordinates[1], coordinates[0]] },
      properties: {
        id: String(item.id || 'current'),
        kind,
        color,
        title,
        ...(kind === 'gps' && Number.isFinite(Number(item.accuracy))
          ? { accuracy: Number(item.accuracy) }
          : {}),
      },
    });
  };

  stories
    .filter((story) => Number(story.stop_id) === 0)
    .forEach((story) => append(story, 'story', '#a855f7', __('A place on the map')));
  bookmarks
    .filter((bookmark) => !bookmark.stop_id || Number(bookmark.stop_id) === 0)
    .forEach((bookmark) => append(
      bookmark,
      'bookmark',
      '#f59e0b',
      String(bookmark.title || __('Bookmarked Location')),
    ));
  if (photoLocationTarget) {
    append(photoLocationTarget, 'photo', '#f97316', String(photoLocationTarget.title || __('Story photo')));
  }
  if (gpsPosition) append(gpsPosition, 'gps', '#4f46e5', __('Your position'));

  return { type: 'FeatureCollection', features };
};
