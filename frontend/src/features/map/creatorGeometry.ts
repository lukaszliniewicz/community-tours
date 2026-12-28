import type {
  Feature,
  FeatureCollection,
  GeoJsonProperties,
  Geometry,
  Point,
  Polygon,
  Position,
} from 'geojson';

const EARTH_RADIUS_METERS = 6_371_008.8;
const GM_PREFIX = '__gm_';

export type CreatorGeometryMode = 'annotations' | 'route';

const emptyCollection = (): FeatureCollection<Geometry, GeoJsonProperties> => ({
  type: 'FeatureCollection',
  features: [],
});

const asFeatureCollection = (
  value: unknown,
): FeatureCollection<Geometry, GeoJsonProperties> => {
  if (!value) return emptyCollection();
  try {
    const parsed = typeof value === 'string' ? JSON.parse(value) as unknown : value;
    if (!parsed || typeof parsed !== 'object') return emptyCollection();
    const record = parsed as Record<string, unknown>;
    if (record.type === 'FeatureCollection' && Array.isArray(record.features)) {
      return {
        type: 'FeatureCollection',
        features: record.features.filter((feature): feature is Feature<Geometry> => (
          Boolean(feature)
          && typeof feature === 'object'
          && (feature as Record<string, unknown>).type === 'Feature'
          && Boolean((feature as Record<string, unknown>).geometry)
        )),
      };
    }
    if (record.type === 'Feature' && record.geometry) {
      return {
        type: 'FeatureCollection',
        features: [record as unknown as Feature<Geometry>],
      };
    }
    if (typeof record.type === 'string' && Array.isArray(record.coordinates)) {
      return {
        type: 'FeatureCollection',
        features: [{
          type: 'Feature',
          properties: {},
          geometry: record as unknown as Geometry,
        }],
      };
    }
  } catch {
    return emptyCollection();
  }
  return emptyCollection();
};

const finitePoint = (value: unknown): [number, number] | null => {
  if (!Array.isArray(value) || value.length < 2) return null;
  const longitude = Number(value[0]);
  const latitude = Number(value[1]);
  if (
    !Number.isFinite(longitude)
    || !Number.isFinite(latitude)
    || longitude < -180
    || longitude > 180
    || latitude < -90
    || latitude > 90
  ) return null;
  return [longitude, latitude];
};

export const getDistanceMeters = (
  first: Position,
  second: Position,
): number => {
  const start = finitePoint(first);
  const end = finitePoint(second);
  if (!start || !end) return 0;
  const firstLatitude = start[1] * Math.PI / 180;
  const secondLatitude = end[1] * Math.PI / 180;
  const latitudeDelta = (end[1] - start[1]) * Math.PI / 180;
  const longitudeDelta = (end[0] - start[0]) * Math.PI / 180;
  const haversine = (
    Math.sin(latitudeDelta / 2) ** 2
    + Math.cos(firstLatitude)
      * Math.cos(secondLatitude)
      * Math.sin(longitudeDelta / 2) ** 2
  );
  return EARTH_RADIUS_METERS * (
    2 * Math.atan2(Math.sqrt(haversine), Math.sqrt(1 - haversine))
  );
};

export const createCirclePolygon = (
  center: Position,
  radiusMeters: number,
  steps = 80,
): Polygon | null => {
  const point = finitePoint(center);
  const radius = Number(radiusMeters);
  if (!point || !Number.isFinite(radius) || radius <= 0) return null;
  const angularDistance = radius / EARTH_RADIUS_METERS;
  const latitudeRadians = point[1] * Math.PI / 180;
  const longitudeRadians = point[0] * Math.PI / 180;
  const ring: Position[] = [];
  for (let step = 0; step <= steps; step += 1) {
    const bearing = (step / steps) * Math.PI * 2;
    const latitude = Math.asin(
      Math.sin(latitudeRadians) * Math.cos(angularDistance)
      + Math.cos(latitudeRadians)
        * Math.sin(angularDistance)
        * Math.cos(bearing),
    );
    const longitude = longitudeRadians + Math.atan2(
      Math.sin(bearing) * Math.sin(angularDistance) * Math.cos(latitudeRadians),
      Math.cos(angularDistance) - Math.sin(latitudeRadians) * Math.sin(latitude),
    );
    ring.push([
      ((longitude * 180 / Math.PI + 540) % 360) - 180,
      latitude * 180 / Math.PI,
    ]);
  }
  return { type: 'Polygon', coordinates: [ring] };
};

const inferredShape = (
  feature: Feature<Geometry>,
  mode: CreatorGeometryMode,
): string => {
  const properties = feature.properties || {};
  const explicit = properties[`${GM_PREFIX}shape`] ?? properties.shape;
  if (typeof explicit === 'string') return explicit;
  if (mode === 'annotations' && feature.geometry.type === 'Point') {
    if (properties.isText) return 'text_marker';
    if (Number(properties.radius) > 0) return 'circle';
    return 'marker';
  }
  if (feature.geometry.type === 'Polygon' || feature.geometry.type === 'MultiPolygon') {
    return 'polygon';
  }
  if (feature.geometry.type === 'Point' || feature.geometry.type === 'MultiPoint') {
    return 'marker';
  }
  return 'line';
};

/**
 * Convert the stable Community Tours format into MapLibre-Geoman's editable
 * format. This is deliberately one-way; stored JSON never contains Geoman's
 * private properties.
 */
export const toCreatorEditorGeoJson = (
  value: unknown,
  mode: CreatorGeometryMode,
): FeatureCollection<Geometry, GeoJsonProperties> => {
  const collection = asFeatureCollection(value);
  return {
    type: 'FeatureCollection',
    features: collection.features.flatMap((feature) => {
      const shape = inferredShape(feature, mode);
      const properties = { ...(feature.properties || {}) };
      if (
        mode === 'annotations'
        && shape === 'circle'
        && feature.geometry.type === 'Point'
      ) {
        const center = finitePoint(feature.geometry.coordinates);
        const radius = Number(properties.radius);
        const polygon = center ? createCirclePolygon(center, radius) : null;
        if (!center || !polygon) return [];
        delete properties.radius;
        return [{
          ...feature,
          geometry: polygon,
          properties: {
            ...properties,
            shape: 'circle',
            [`${GM_PREFIX}shape`]: 'circle',
            [`${GM_PREFIX}center`]: center,
          },
        }];
      }
      if (mode === 'annotations' && shape === 'text_marker') {
        const text = String(properties.text || properties[`${GM_PREFIX}text`] || '');
        delete properties.isText;
        return [{
          ...feature,
          properties: {
            ...properties,
            shape: 'text_marker',
            text,
            [`${GM_PREFIX}shape`]: 'text_marker',
            [`${GM_PREFIX}text`]: text,
          },
        }];
      }
      return [{
        ...feature,
        properties: {
          ...properties,
          shape,
          [`${GM_PREFIX}shape`]: shape,
        },
      }];
    }),
  };
};

const cleanEditorProperties = (
  properties: GeoJsonProperties,
): GeoJsonProperties => {
  const clean: Record<string, unknown> = {};
  Object.entries(properties || {}).forEach(([key, value]) => {
    if (
      !key.startsWith(GM_PREFIX)
      && key !== 'shape'
      && key !== 'gm_id'
    ) clean[key] = value;
  });
  return clean;
};

const circleCenter = (feature: Feature<Geometry>): [number, number] | null => {
  const properties = feature.properties || {};
  const explicit = finitePoint(
    properties[`${GM_PREFIX}center`] ?? properties.center,
  );
  if (explicit) return explicit;
  if (feature.geometry.type !== 'Polygon') return null;
  const ring = feature.geometry.coordinates[0] || [];
  if (!ring.length) return null;
  const unique = ring.length > 1 ? ring.slice(0, -1) : ring;
  const longitude = unique.reduce((sum, point) => sum + Number(point[0]), 0) / unique.length;
  const latitude = unique.reduce((sum, point) => sum + Number(point[1]), 0) / unique.length;
  return finitePoint([longitude, latitude]);
};

/**
 * Convert Geoman output back into the stable Community Tours wire format.
 * Text stays a Point with isText/text and circles stay Point + radius metres.
 */
export const fromCreatorEditorGeoJson = (
  value: unknown,
  mode: CreatorGeometryMode,
): FeatureCollection<Geometry, GeoJsonProperties> => {
  const collection = asFeatureCollection(value);
  return {
    type: 'FeatureCollection',
    features: collection.features.flatMap((feature) => {
      const shape = inferredShape(feature, mode);
      const properties = cleanEditorProperties(feature.properties);
      if (mode === 'annotations' && shape === 'text_marker') {
        if (feature.geometry.type !== 'Point') return [];
        const text = String(
          feature.properties?.[`${GM_PREFIX}text`]
          ?? feature.properties?.text
          ?? '',
        ).trim();
        if (!text) return [];
        return [{
          ...feature,
          geometry: feature.geometry,
          properties: {
            ...properties,
            isText: true,
            text,
          },
        }];
      }
      if (mode === 'annotations' && shape === 'circle') {
        if (feature.geometry.type !== 'Polygon') return [];
        const center = circleCenter(feature);
        const rim = finitePoint(feature.geometry.coordinates[0]?.[0]);
        if (!center || !rim) return [];
        const radius = getDistanceMeters(center, rim);
        if (!Number.isFinite(radius) || radius <= 0) return [];
        return [{
          ...feature,
          geometry: {
            type: 'Point',
            coordinates: center,
          } satisfies Point,
          properties: {
            ...properties,
            radius,
          },
        }];
      }
      return [{
        ...feature,
        properties,
      }];
    }),
  };
};

export const serializeCreatorGeoJson = (
  value: unknown,
  mode: CreatorGeometryMode,
): string => JSON.stringify(fromCreatorEditorGeoJson(value, mode));
