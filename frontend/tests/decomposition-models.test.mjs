import assert from 'node:assert/strict';
import test from 'node:test';

import {
  buildTourDocsUrl,
  chooseInitialView,
  getEnabledViews,
  getMapLayerLabel,
  getMapLayerOptions,
} from '../src/components/app/appViewModel.js';
import {
  getDistanceKm,
  groupProximateStops,
} from '../src/components/map/mapModel.js';
import {
  getDistanceKm as getPointDistanceKm,
  getMediaCoordinates,
  getStoryCoordinates,
  getStopCoordinates,
} from '../src/features/media/mediaCoordinates.js';
import { filterAndSortTourStories } from '../src/features/stories/storyFilters.js';
import {
  buildStopSchedule,
  buildStoryLocationOptions,
  getAutoStoryPlacement,
  parseTimeToMinutes,
} from '../src/features/stories/storyLocation.js';
import {
  buildSlideshowSlides,
  getHighlightSlideshowStopTypes,
  getStoryCaptureCandidates,
} from '../src/features/slideshow/slideshowModel.js';
import {
  buildBatchBuckets,
  buildBatchStopDayGroups,
  buildBatchStopSchedule,
  getDraftSignature,
  getBatchReadyStats,
  getStopCoordKey,
  hydrateDraftFile,
  isAutomaticallyAssignedFile,
  serializeDraftFile,
} from '../src/components/batch-upload/batchUploadModel.js';
import {
  batchUploadReducer,
  initialBatchUploadWorkflow,
} from '../src/components/batch-upload/batchUploadReducer.js';
import {
  flattenCreatorStops,
  getRouteLegsTotalDistance,
  reorderCreatorDays,
  selectBestRouteMode,
  serializeCreatorTourSettings,
} from '../src/components/admin/tour-creator/tourCreatorModel.js';

test('app view model normalizes enabled and initial views', () => {
  const tour = {
    enabled_views: 'sidebar,map-only,sidebar',
    default_view: 'slideshow',
    mobile_default_view: 'map-only',
  };

  assert.deepEqual(getEnabledViews(tour), ['timeline', 'map-only']);
  assert.equal(chooseInitialView({
    tourDetails: tour,
    isMobile: false,
    savedPreference: 'sidebar',
  }), 'timeline');
  assert.equal(chooseInitialView({
    tourDetails: tour,
    isMobile: true,
  }), 'map-only');
});

test('app view model projects map layers without duplicate defaults', () => {
  const { availableLayers, options } = getMapLayerOptions({
    available_map_layers: 'default,osm,osm,custom',
  });

  assert.deepEqual(availableLayers, ['osm', 'custom']);
  assert.deepEqual(options, [
    { id: 'default', label: 'Default Map' },
    { id: 'osm', label: 'OpenStreetMap' },
    { id: 'custom', label: 'custom' },
  ]);
  assert.equal(getMapLayerLabel('osm', options), 'OpenStreetMap');
  assert.equal(getMapLayerLabel('missing', options), 'Default Map');
});

test('tour docs URL carries access only to same-origin documentation', () => {
  const local = buildTourDocsUrl({
    tourDetails: { id: 7 },
    accessLinkToken: 'secret',
    helpPageUrl: 'https://example.test/tour/help/',
    currentUrl: 'https://example.test/tour/7/',
  });
  assert.equal(local, 'https://example.test/tour/help/?tour=7&token=secret');

  const external = buildTourDocsUrl({
    tourDetails: { id: 7, docs_url: 'https://docs.example.org/help' },
    accessLinkToken: 'secret',
    helpPageUrl: 'https://example.test/tour/help/',
    currentUrl: 'https://example.test/tour/7/',
  });
  assert.equal(external, 'https://docs.example.org/help');
});

test('map model groups only valid nearby stop coordinates', () => {
  const stops = [
    { id: 1, coords: [52.2297, 21.0122] },
    { id: 2, coords: [52.2298, 21.0123] },
    { id: 3, coords: [50.0614, 19.9383] },
    { id: 4, coords: [0, 0] },
  ];

  const grouped = groupProximateStops(stops);
  assert.deepEqual(grouped.map((group) => group.stops.map((stop) => stop.id)), [[1, 2], [3]]);
  assert.equal(getDistanceKm(stops[0].coords, stops[1].coords) < 0.1, true);
  assert.equal(getDistanceKm([0, 0], stops[0].coords), Infinity);
  assert.equal(groupProximateStops(stops, { enabled: false }).length, 3);
});

test('media coordinate model rejects placeholders and measures real points', () => {
  assert.equal(getMediaCoordinates(null), null);
  assert.equal(getStoryCoordinates(null), null);
  assert.equal(getStopCoordinates(null), null);
  assert.equal(getMediaCoordinates({ lat: 0, lng: 0 }), null);
  assert.equal(getStopCoordinates({ coords: ['bad', 12] }), null);
  assert.deepEqual(
    getMediaCoordinates({ lat: '35.68', lng: '139.76' }),
    { lat: 35.68, lng: 139.76 },
  );
  assert.ok(
    getPointDistanceKm(
      { lat: 35.68, lng: 139.76 },
      { lat: 35.681, lng: 139.761 },
    ) < 0.2,
  );
});

test('story auto-placement tolerates empty media records', () => {
  assert.deepEqual(
    getAutoStoryPlacement({
      storyMedia: [null],
      allStops: [],
      stopSchedule: new Map(),
    }),
    {
      type: 'tour',
      reason: 'The photos do not say where or when they were taken.',
    },
  );
});

test('story location model builds schedules and chooses nearby GPS stops', () => {
  assert.equal(parseTimeToMinutes('09:30'), 570);
  assert.equal(parseTimeToMinutes('25:90'), null);

  const stops = [
    {
      id: 11,
      title: 'Temple',
      marker_label: 'A',
      coords: [35.68, 139.76],
      start_time: '09:00',
      end_time: '10:00',
    },
  ];
  const schedule = buildStopSchedule([
    { id: 1, actual_date: '2026-07-30', stops },
  ]);
  const placement = getAutoStoryPlacement({
    storyMedia: [{
      lat: 35.6801,
      lng: 139.7601,
      capturedDate: '2026-07-30',
      capturedMinutes: 570,
    }],
    allStops: stops,
    stopSchedule: schedule,
  });

  assert.equal(placement.type, 'stop');
  assert.equal(placement.stop.id, 11);
  assert.match(placement.reason, /\d+ m from this stop/);
  assert.equal(buildStoryLocationOptions(stops, true)[0].value, '0');
});

test('story filters preserve tour order with deterministic date fallback', () => {
  const stories = [
    {
      id: 1,
      stop_id: '20',
      author_name: 'Ada',
      created_at: '2026-07-30T10:00:00Z',
    },
    {
      id: 2,
      stop_id: '10',
      author_name: 'Ada',
      created_at: '2026-07-30T09:00:00Z',
    },
    {
      id: 3,
      stop_id: '10',
      author_name: 'Grace',
      created_at: '2026-07-30T11:00:00Z',
    },
  ];
  const filtered = filterAndSortTourStories({
    stories,
    allStops: [
      { id: 10, day_id: 1, sort_order: 1 },
      { id: 20, day_id: 2, sort_order: 1 },
    ],
    filterAuthor: 'Ada',
    sortBy: 'tour_order',
  });

  assert.deepEqual(filtered.map((story) => story.id), [2, 1]);
  assert.notEqual(filtered, stories);
});

test('slideshow model builds deterministic, filtered presentation slides', () => {
  const stops = [
    {
      id: 10,
      type: 'landmark',
      title: 'Temple',
      transit_to_next: { enabled: true, mode: 'walk' },
    },
    {
      id: 20,
      type: 'meal',
      title: 'Lunch',
    },
  ];
  const story = {
    id: 5,
    parent_id: 0,
    stop_id: 10,
    content: 'Arrival',
    created_at: '2026-07-30T09:00:00Z',
    media: [{
      url: 'https://example.test/photo.jpg',
      type: 'image',
      capturedDate: '2026-07-30',
      capturedMinutes: 540,
      annotations: { elements: [{ type: 'text', text: 'Gate' }] },
    }],
  };

  assert.deepEqual(getStoryCaptureCandidates(story), [{
    date: '2026-07-30',
    minutes: 540,
  }]);

  const slides = buildSlideshowSlides({
    activeStories: [story],
    allStops: stops,
    enabledStopTypes: getHighlightSlideshowStopTypes(),
    itinerary: [{
      actual_date: '2026-07-30',
      stops: [{ ...stops[0], start_time: '09:00' }],
    }],
  });

  assert.deepEqual(
    slides.map((slide) => slide.type),
    ['cover', 'media', 'media', 'media', 'transit'],
  );
  assert.equal(slides.filter((slide) => slide.type === 'cover').length, 1);
  assert.equal(slides.at(-1).originTitle, 'Temple');
});

test('batch upload model round-trips persisted media without File objects', () => {
  const source = {
    id: 'photo-1',
    name: 'temple.jpg',
    file: { type: 'image/jpeg' },
    uploadedMedia: {
      media_id: 12,
      file_url: 'https://example.test/temple.jpg',
      mime_type: 'image/jpeg',
    },
    lat: 35.68,
    lng: 139.76,
    capturedDate: '2026-07-30',
    capturedMinutes: 540,
    manualStopId: null,
    caption: 'Gate',
  };

  const serialized = serializeDraftFile(source);
  const hydrated = hydrateDraftFile(serialized);

  assert.equal(hydrated.file, null);
  assert.equal(hydrated.uploadedMedia.id, 12);
  assert.equal(hydrated.uploadedMedia.type, 'image');
  assert.equal(isAutomaticallyAssignedFile(hydrated), true);
  assert.equal(getStopCoordKey({ coords: [35.68, 139.76] }), '35.680000,139.760000');
  assert.equal(
    getDraftSignature({ title: 'Arrival', files: [source] }),
    getDraftSignature({ title: 'Arrival', files: [source] }),
  );
});

test('batch upload model groups GPS, manual, and unassigned files', () => {
  const stops = [{
    id: 10,
    title: 'Temple',
    coords: [35.68, 139.76],
    start_time: '09:00',
    end_time: '10:00',
  }];
  const itinerary = [{
    id: 1,
    title: 'Arrival',
    actual_date: '2026-07-30',
    stops,
  }];
  const files = [
    {
      id: 'gps',
      lat: 35.6801,
      lng: 139.7601,
      manualStopId: null,
      capturedDate: '2026-07-30',
      capturedMinutes: 540,
    },
    {
      id: 'custom',
      lat: 35,
      lng: 140,
      manualStopId: 0,
    },
    {
      id: 'missing',
      lat: null,
      lng: null,
      manualStopId: null,
    },
  ];
  const stopSchedule = buildBatchStopSchedule(itinerary);
  const buckets = buildBatchBuckets({
    files,
    allStops: stops,
    radiusMeters: 500,
    stopSchedule,
  });

  assert.deepEqual(buckets.stops[10].files.map((file) => file.id), ['gps']);
  assert.deepEqual(buckets.custom.files.map((file) => file.id), ['custom']);
  assert.deepEqual(buckets.unassigned.files.map((file) => file.id), ['missing']);
  assert.equal(buildBatchStopDayGroups({ allStops: stops, itinerary })[0].title, 'Arrival');
  assert.deepEqual(getBatchReadyStats({ buckets }), {
    readyPhotoCount: 2,
    readyStoryCount: 2,
  });
});

test('batch upload reducer keeps queue phase and progress bounded', () => {
  let state = batchUploadReducer(initialBatchUploadWorkflow, {
    type: 'processing-started',
  });
  assert.equal(state.phase, 'processing');

  state = batchUploadReducer(state, {
    type: 'progress-changed',
    progress: 140,
  });
  assert.equal(state.progress, 100);

  state = batchUploadReducer(state, { type: 'processing-finished' });
  state = batchUploadReducer(state, { type: 'upload-started' });
  assert.equal(state.phase, 'uploading');
  assert.equal(
    batchUploadReducer(state, { type: 'upload-finished' }).phase,
    'idle',
  );
});

test('creator model preserves stop order and measures route lines', () => {
  const draftDays = [
    {
      id: 1,
      stops: [
        { id: 10, coords: [35.68, 139.76] },
        { id: 20, coords: [35.69, 139.77] },
      ],
    },
  ];
  const legs = { '10_20': { distance: '2.5', mode: 'straight' } };

  assert.deepEqual(
    flattenCreatorStops(draftDays).map((stop) => stop.marker_label),
    ['1.1', '1.2'],
  );
  assert.equal(getRouteLegsTotalDistance(legs, draftDays[0].stops), 2.5);
  assert.equal(selectBestRouteMode('car', { hasGoogle: true }), 'google_drive');
  assert.deepEqual(
    reorderCreatorDays([{ id: 1 }, { id: 2 }], 1, 2).map((day) => day.id),
    [2, 1],
  );
});

test('creator settings serializer normalizes integration flags', () => {
  const payload = serializeCreatorTourSettings({
    editor_details: [{ id: 4 }],
    participant_details: [{ id: 5 }],
    bp_group_id: '7',
    bp_integration: true,
    token_links_enabled: false,
  });

  assert.equal(payload.allowed_editors, '4');
  assert.equal(payload.allowed_participants, '5');
  assert.equal(payload.bp_group_id, 7);
  assert.equal(payload.bp_integration, 1);
  assert.equal(payload.token_links_enabled, 0);
});
