import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test, { mock } from 'node:test';
import { fileURLToPath } from 'node:url';

import { getDistanceKm, groupProximateStops, hasValidCoordinates } from '../src/components/map/mapModel.js';
import { MAPLIBRE_STOP_SOURCE_OPTIONS } from '../src/features/map/mapLibreOverlayStyle';
import { buildRouteFeatureCollections, buildStopFeatureCollection } from '../src/features/map/overlayModel';
import { resolveMapProviderCatalog, toMapRequest } from '../src/features/map/providerRegistry';
import { startVisibleTimeout } from '../src/features/map/visibleTimeout.js';

const mapFolder = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../src/features/map');
const OSM = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
const CARTO = 'https://a.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png';
const tilesOf = (tour, layer) => resolveMapProviderCatalog(tour, layer).activeProvider.source.tiles;

test('tile requests name the site but never the page, which may hold a share token', () => {
  assert.deepEqual(toMapRequest(OSM), { url: OSM, referrerPolicy: 'strict-origin' });
  for (const file of fs.readdirSync(mapFolder)) {
    const source = fs.readFileSync(path.join(mapFolder, file), 'utf8');
    if (source.includes('new maplibregl.Map(')) {
      assert.match(source, /transformRequest: [^\n]*toMapRequest/, `${file} sends a referrer`);
    }
  }
});

test('tours with a stored CARTO map fall back to OpenStreetMap', () => {
  assert.deepEqual(tilesOf({ map_tile_url: CARTO }, 'default'), [OSM]);
  assert.deepEqual(tilesOf({ map_tile_url: '', available_map_layers: 'carto_dark' }, 'carto_dark'), [OSM]);
  const provider = (tiles) => ({
    id: 'light', label: 'Light', renderer: 'maplibre', source: { kind: 'raster-xyz', tiles, tileSize: 256 },
  });
  const tour = (tiles) => ({ map_provider_config: JSON.stringify({ version: 1, providers: [provider(tiles)] }) });
  assert.deepEqual(tilesOf(tour([CARTO]), 'default'), [OSM]);

  const withKey = `${CARTO}?key=abc`;
  assert.deepEqual(tilesOf({ map_tile_url: withKey }, 'default'), [withKey]);
  assert.deepEqual(tilesOf(tour([withKey]), 'default'), [withKey]);

  const vectorStyle = 'https://basemaps.cartocdn.com/gl/positron-gl-style/style.json';
  assert.equal(
    resolveMapProviderCatalog({ map_tile_url: vectorStyle }).activeProvider.source.styleUrl,
    vectorStyle,
  );
});

test('a stop without a location is not a place in the Atlantic', () => {
  for (const coords of [null, [], [0, 0], ['0', '0'], [null, null], [null, 139.7], ['', ''], [91, 10], [10, 181]]) {
    assert.equal(hasValidCoordinates(coords), false, JSON.stringify(coords));
  }
  assert.equal(hasValidCoordinates(['35.68', '139.76']), true);
  assert.equal(hasValidCoordinates([0, 32.5]), true);
});

test('stops 60 metres apart share a marker wherever they are', () => {
  for (let longitude = 139; longitude < 140; longitude += 0.0137) {
    const pair = [
      { id: 1, coords: [35.68, longitude] },
      { id: 2, coords: [35.68054, longitude] },
    ];
    assert.ok(getDistanceKm(pair[0].coords, pair[1].coords) < 0.1);
    assert.equal(groupProximateStops(pair).length, 1, `at ${longitude}`);
  }
});

test('the highlight can find a stop by the id MapLibre keeps', () => {
  const { features } = buildStopFeatureCollection([
    { center: [35.68, 139.76], stops: [{ id: 1, color: 'bg-red-500', marker_label: '1' }] },
    { center: [34.69, 135.5], stops: [{ id: 2, color: 'bg-red-500', marker_label: '2' }] },
  ], null, 'circle');
  assert.deepEqual(
    features.map((feature) => feature.properties[MAPLIBRE_STOP_SOURCE_OPTIONS.promoteId]),
    features.map((feature) => feature.id),
  );
  assert.equal(new Set(features.map((feature) => feature.id)).size, 2);
});

test('a marker picture changes with the colour, label and shape of its stop', () => {
  const picture = (stop, shape) => (
    buildStopFeatureCollection([{ center: [35.68, 139.76], stops: [{ id: 1, ...stop }] }], null, shape)
      .features[0].properties.iconKey
  );
  const red = picture({ color: 'bg-red-500', marker_label: 'A' }, 'circle');
  assert.notEqual(picture({ color: 'bg-blue-500', marker_label: 'A' }, 'circle'), red);
  assert.notEqual(picture({ color: 'bg-red-500', marker_label: 'B' }, 'circle'), red);
  assert.notEqual(picture({ color: 'bg-red-500', marker_label: 'A' }, 'square'), red);
});

test('a leg whose route was never calculated is drawn as a straight line', () => {
  const stops = [{ id: 1, coords: [35.68, 139.76] }, { id: 2, coords: [34.69, 135.5] }];
  for (const mode of ['google_transit', 'google_walk', 'google_drive', 'stadia_pedestrian', 'stadia_auto']) {
    for (const geometry of ['', null, undefined, '_p~iF~ps|U']) {
      const lines = Object.values(buildRouteFeatureCollections(stops, { '1_2': { mode, geometry } }, null))
        .flatMap((collection) => collection.features);
      assert.deepEqual(
        lines.map((line) => line.geometry.coordinates),
        [[[139.76, 35.68], [135.5, 34.69]]],
        `${mode} with ${JSON.stringify(geometry)}`,
      );
    }
  }
});

test('the time a map gets to start does not run while the tab is hidden', () => {
  mock.timers.enable({ apis: ['setTimeout'] });
  const listeners = new Set();
  globalThis.document = {
    visibilityState: 'hidden',
    addEventListener: (type, listener) => listeners.add(listener),
    removeEventListener: (type, listener) => listeners.delete(listener),
  };
  globalThis.window = globalThis;
  try {
    let failures = 0;
    startVisibleTimeout(() => { failures += 1; }, 20_000);
    mock.timers.tick(60_000);
    assert.equal(failures, 0);
    document.visibilityState = 'visible';
    listeners.forEach((listener) => listener());
    mock.timers.tick(20_000);
    assert.equal(failures, 1);
    assert.equal(listeners.size, 0);

    startVisibleTimeout(() => { failures += 1; }, 20_000)();
    mock.timers.tick(60_000);
    assert.equal(failures, 1);
  } finally {
    mock.timers.reset();
    delete globalThis.document;
    delete globalThis.window;
  }
});

test('Google Maps can be tried again after its script failed to load', async () => {
  const scripts = [];
  globalThis.window = globalThis;
  globalThis.document = {
    getElementById: () => scripts.at(-1) || null,
    createElement: () => ({
      addEventListener() {}, removeEventListener() {},
      remove() { scripts.splice(scripts.indexOf(this), 1); },
    }),
    head: { appendChild: (script) => scripts.push(script) },
  };
  try {
    const { loadGoogleMapsLibrary } = await import('../src/hooks/useGoogleMapsScript.js');
    const first = loadGoogleMapsLibrary('key');
    scripts[0].onerror();
    await assert.rejects(first, /failed to load/);
    assert.equal(scripts.length, 0);

    const second = loadGoogleMapsLibrary('key');
    assert.equal(scripts.length, 1);
    globalThis.google = { maps: { importLibrary: async (name) => name } };
    globalThis.__communityTourGoogleMapsInit();
    assert.equal(await second, 'maps');
  } finally {
    delete globalThis.google;
    delete globalThis.document;
    delete globalThis.window;
  }
});
