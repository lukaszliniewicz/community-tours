import assert from 'node:assert/strict';
import test from 'node:test';

import {
  validateStyleMin,
  type GeoJSONSourceSpecification,
  type StyleSpecification,
} from '@maplibre/maplibre-gl-style-spec';

import {
  getProviderRequestUrl,
  resolveMapProviderCatalog,
} from '../src/features/map/providerRegistry';
import {
  getCameraPadding,
  getCameraTransition,
  getCardOffset,
  getMapDistanceKm,
} from '../src/features/map/cameraPolicy';
import {
  buildLocationFeatureCollection,
  buildMapLibreAnnotationFeatureCollection,
  buildStopFeatureCollection,
  parseAnnotationFeatureCollection,
} from '../src/features/map/overlayModel';
import type { MapLibreMapProvider } from '../src/features/map/mapTypes';
import {
  findNextWarmupStop,
  getRasterTileWarmupUrls,
} from '../src/features/map/rasterTileWarmup';
import {
  createMapLibreOverlayLayers,
  MAPLIBRE_SOURCE_IDS,
} from '../src/features/map/mapLibreOverlayStyle';
import {
  fromCreatorEditorGeoJson,
  toCreatorEditorGeoJson,
} from '../src/features/map/creatorGeometry';

test('legacy tours default to a keyless native OSM raster provider', () => {
  const catalog = resolveMapProviderCatalog({}, 'default');
  assert.equal(catalog.activeProvider.renderer, 'maplibre');
  assert.equal(catalog.activeProvider.id, 'default');
  assert.equal(catalog.activeProvider.source.kind, 'raster-xyz');
  if (catalog.activeProvider.source.kind === 'raster-xyz') {
    assert.deepEqual(catalog.activeProvider.source.tiles, [
      'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
    ]);
  }
});

test('legacy Google and optional provider presets remain compatible', () => {
  const catalog = resolveMapProviderCatalog({
    map_tile_url: 'google:satellite',
    available_map_layers: 'osm,google_roadmap,google_hybrid',
  }, 'google_hybrid', {
    googleMapsApiKey: 'referrer-restricted-browser-key',
  });
  assert.equal(catalog.activeProvider.renderer, 'google');
  assert.equal(catalog.activeProvider.mapType, 'hybrid');
  assert.equal(catalog.activeProvider.renderingType, 'vector');
  assert.deepEqual(
    catalog.providers.map((provider) => provider.id),
    ['default', 'osm', 'google_roadmap', 'google_hybrid'],
  );

  const circles = buildMapLibreAnnotationFeatureCollection({
    type: 'FeatureCollection',
    features: [{
      type: 'Feature',
      geometry: { type: 'Point', coordinates: [21, 52.2] },
      properties: { radius: 250 },
    }],
  });
  assert.equal(circles.features[0].geometry.type, 'Polygon');
  if (circles.features[0].geometry.type === 'Polygon') {
    assert.equal(circles.features[0].geometry.coordinates[0].length, 65);
  }
});

test('versioned catalogs select self-hosted styles, raster tiles, and vector PMTiles', () => {
  const catalog = resolveMapProviderCatalog({
    map_provider_config: {
      version: 1,
      defaultProviderId: 'vector',
      providers: [
        {
          id: 'vector',
          label: 'Local vector',
          renderer: 'maplibre',
          source: { kind: 'style', styleUrl: '/maps/style.json' },
          attribution: [],
          cachePolicy: 'self-hosted-warmable',
        },
        {
          id: 'satellite',
          label: 'Satellite',
          renderer: 'maplibre',
          source: {
            kind: 'raster-xyz',
            tiles: ['https://imagery.example.org/{z}/{x}/{y}.jpg'],
            tileSize: 256,
          },
          attribution: [{ label: 'Imagery provider' }],
          cachePolicy: 'http-only',
        },
        {
          id: 'archive',
          label: 'PMTiles vector',
          renderer: 'maplibre',
          source: {
            kind: 'pmtiles',
            url: '/maps/world.pmtiles',
            tileType: 'vector',
            styleUrl: '/maps/pmtiles-style.json',
          },
          attribution: [],
          cachePolicy: 'self-hosted-warmable',
        },
      ],
    },
  }, 'archive');
  assert.equal(catalog.activeProvider.id, 'archive');
  assert.equal(catalog.activeProvider.renderer, 'maplibre');
  assert.equal(catalog.activeProvider.source.kind, 'pmtiles');
});

test('invalid or insecure external provider URLs fail closed to OSM', () => {
  const catalog = resolveMapProviderCatalog({
    map_provider_config: {
      version: 1,
      providers: [{
        id: 'insecure',
        label: 'Insecure',
        renderer: 'maplibre',
        source: { kind: 'style', styleUrl: 'http://tiles.example.org/style.json' },
        attribution: [],
        cachePolicy: 'http-only',
      }],
    },
  });
  assert.equal(catalog.activeProvider.renderer, 'maplibre');
  assert.equal(catalog.activeProvider.source.kind, 'raster-xyz');
});

test('editor-controlled origins cannot receive the Stadia browser credential', () => {
  const provider: MapLibreMapProvider = {
    id: 'external',
    label: 'External',
    renderer: 'maplibre',
    source: { kind: 'style', styleUrl: 'https://attacker.example/style.json' },
    attribution: [],
    cachePolicy: 'http-only',
    credential: 'stadia',
    allowedOrigins: ['https://attacker.example'],
  };
  assert.equal(
    getProviderRequestUrl(provider, 'https://attacker.example/tile.pbf', {
      stadiaApiKey: 'must-not-leak',
    }),
    'https://attacker.example/tile.pbf',
  );
  const trustedUrl = getProviderRequestUrl(
    provider,
    'https://tiles.stadiamaps.com/data/tile.pbf',
    { stadiaApiKey: 'allowed-key' },
  );
  assert.equal(new URL(trustedUrl).searchParams.get('api_key'), 'allowed-key');
});

test('camera policy jumps long distances and preserves useful nearby zoom', () => {
  const nearby = getCameraTransition({
    current: { lat: 52.2297, lng: 21.0122, zoom: 17 },
    target: { lat: 52.23, lng: 21.013 },
  });
  assert.equal(nearby.mode, 'ease');
  assert.equal(nearby.targetZoom, 17);
  assert.ok(nearby.duration <= 320);

  const far = getCameraTransition({
    current: { lat: 52.2297, lng: 21.0122, zoom: 17 },
    target: { lat: 35.6762, lng: 139.6503 },
  });
  assert.equal(far.mode, 'jump');
  assert.equal(far.duration, 0);
  assert.ok(getMapDistanceKm(
    { lat: 52.2297, lng: 21.0122 },
    { lat: 35.6762, lng: 139.6503 },
  ) > 8_000);
});

test('the card of a stop fits between the title and the bar at the bottom of a phone', () => {
  const cardAndTip = 350;
  [667, 736, 812, 932].forEach((height) => {
    const padding = getCameraPadding('map', 375);
    const pin = padding.top + (height - padding.top - padding.bottom) / 2 + getCardOffset(padding, height);
    assert.ok(pin - cardAndTip > padding.top, `${height}: below the title`);
    assert.ok(pin < height - padding.bottom, `${height}: above the bar`);
  });
});

test('overlay builders discard null and out-of-range coordinates', () => {
  const stops = buildStopFeatureCollection([
    { center: null, stops: [{ id: 1, title: 'Missing' }] },
    { center: [91, 10], stops: [{ id: 2, title: 'Invalid' }] },
    { center: [35.6, 139.7], stops: [{ id: 3, title: 'Valid' }] },
  ], null, 'circle');
  assert.equal(stops.features.length, 1);

  const locations = buildLocationFeatureCollection({
    stories: [
      { id: 1, stop_id: 0, lat: null, lng: 20 },
      { id: 2, stop_id: 0, lat: 35.6, lng: 139.7 },
    ],
  });
  assert.equal(locations.features.length, 1);
  assert.deepEqual(locations.features[0].geometry.coordinates, [139.7, 35.6]);

  assert.deepEqual(
    parseAnnotationFeatureCollection('{not-json'),
    { type: 'FeatureCollection', features: [] },
  );
});

test('self-hosted raster warmup is bounded to the next stop and a 3x3 tile window', () => {
  const provider: MapLibreMapProvider = {
    id: 'local-raster',
    label: 'Local raster',
    renderer: 'maplibre',
    source: {
      kind: 'raster-xyz',
      tiles: ['/maps/{z}/{x}/{y}.webp'],
      tileSize: 256,
    },
    attribution: [],
    cachePolicy: 'self-hosted-warmable',
    maxZoom: 16,
  };
  const nextStop = findNextWarmupStop([
    { id: 1, coords: [52.2, 21] },
    { id: 2, coords: [52.3, 21.1] },
    { id: 3, coords: null },
  ], 1);
  assert.equal(nextStop?.id, 2);
  const urls = getRasterTileWarmupUrls(provider, [52.3, 21.1], 14);
  assert.equal(urls.length, 9);
  assert.ok(urls.every((url) => /^\/maps\/14\/\d+\/\d+\.webp$/.test(url)));

  assert.deepEqual(getRasterTileWarmupUrls({
    ...provider,
    cachePolicy: 'http-only',
  }, [52.3, 21.1]), []);
});

test('native MapLibre overlay layers satisfy the v6 style specification', () => {
  const emptyGeoJsonSource = (): GeoJSONSourceSpecification => ({
    type: 'geojson',
    data: {
      type: 'FeatureCollection',
      features: [],
    },
  });
  const style: StyleSpecification = {
    version: 8,
    sources: {
      basemap: {
        type: 'raster',
        tiles: ['https://tiles.example.org/{z}/{x}/{y}.png'],
        tileSize: 256,
      },
      [MAPLIBRE_SOURCE_IDS.stops]: emptyGeoJsonSource(),
      [MAPLIBRE_SOURCE_IDS.routesSolid]: emptyGeoJsonSource(),
      [MAPLIBRE_SOURCE_IDS.routesWalk]: emptyGeoJsonSource(),
      [MAPLIBRE_SOURCE_IDS.routesTransit]: emptyGeoJsonSource(),
      [MAPLIBRE_SOURCE_IDS.annotations]: emptyGeoJsonSource(),
      [MAPLIBRE_SOURCE_IDS.locations]: emptyGeoJsonSource(),
    },
    layers: [
      {
        id: 'basemap',
        type: 'raster',
        source: 'basemap',
      },
      ...createMapLibreOverlayLayers(),
    ],
  };

  const errors = validateStyleMin(style);
  assert.equal(
    errors.length,
    0,
    errors.map((error) => error.message).join('\n'),
  );
});

test('creator adapter round-trips stable text and circle annotations', () => {
  const stableAnnotations = {
    type: 'FeatureCollection' as const,
    features: [
      {
        type: 'Feature' as const,
        id: 'label-one',
        properties: {
          isText: true,
          text: 'Meet here',
          audience: 'participants',
        },
        geometry: {
          type: 'Point' as const,
          coordinates: [21.0122, 52.2297],
        },
      },
      {
        type: 'Feature' as const,
        id: 'circle-one',
        properties: {
          radius: 275,
          meaning: 'walking area',
        },
        geometry: {
          type: 'Point' as const,
          coordinates: [139.6917, 35.6895],
        },
      },
    ],
  };

  const editor = toCreatorEditorGeoJson(stableAnnotations, 'annotations');
  assert.equal(editor.features[0].properties?.__gm_shape, 'text_marker');
  assert.equal(editor.features[1].geometry.type, 'Polygon');
  assert.equal(editor.features[1].properties?.__gm_shape, 'circle');

  const roundTripped = fromCreatorEditorGeoJson(editor, 'annotations');
  assert.deepEqual(roundTripped.features[0], stableAnnotations.features[0]);
  const circle = roundTripped.features[1];
  assert.equal(circle.id, 'circle-one');
  assert.equal(circle.geometry.type, 'Point');
  assert.deepEqual(circle.geometry.coordinates, [139.6917, 35.6895]);
  assert.equal(circle.properties?.meaning, 'walking area');
  assert.ok(Math.abs(Number(circle.properties?.radius) - 275) < 0.5);
  assert.ok(Object.keys(circle.properties || {}).every((key) => !key.startsWith('__gm_')));
});

test('creator route adapter preserves IDs, coordinates, and custom properties', () => {
  const route = {
    type: 'FeatureCollection' as const,
    features: [{
      type: 'Feature' as const,
      id: 'route-segment-a',
      properties: { surface: 'rail' },
      geometry: {
        type: 'LineString' as const,
        coordinates: [
          [139.6917, 35.6895],
          [135.5023, 34.6937],
        ],
      },
    }],
  };
  const editor = toCreatorEditorGeoJson(route, 'route');
  assert.equal(editor.features[0].properties?.__gm_shape, 'line');
  assert.deepEqual(
    fromCreatorEditorGeoJson(editor, 'route'),
    route,
  );
});
