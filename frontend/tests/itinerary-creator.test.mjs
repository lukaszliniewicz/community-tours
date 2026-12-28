import assert from 'node:assert/strict';
import test from 'node:test';

import publishCreatorDraft from '../src/components/admin/tour-creator/publishCreatorDraft.js';
import {
  changeStop,
  clearLinesOfMovedStop,
  createCreatorDraft,
  createDraftId,
  describeAudience,
  flattenCreatorStops,
  getNewStopCoords,
  getRouteModeOptions,
  hasUnsavedChanges,
  moveCreatorStop,
  readRouteLegs,
  selectBestRouteMode,
  stepCreatorDay,
  stepCreatorStop,
} from '../src/components/admin/tour-creator/tourCreatorModel.js';
import {
  createTextDrawing,
  describeDrawing,
  getDrawingPlaces,
  getDrawingRemover,
  getShapes,
  readDrawings,
  replaceShapes,
  serializeDrawings,
} from '../src/components/admin/tour-creator/drawingModel.js';
import { readUnfinishedShapes, undoLastPoint } from '../src/components/admin/tour-creator/unfinishedShapes.js';
import { TRANSIT_MODES } from '../src/utils/tourUtils.js';

const clone = (value) => JSON.parse(JSON.stringify(value));

const createTour = () => ({
  id: 7,
  name: 'Spring tour',
  slug: 'spring-tour',
  visibility: 'logged_in',
  token_links_enabled: '1',
  editor_details: [{ id: 4, name: 'Ada' }],
  participant_details: [],
  route_legs: JSON.stringify({
    '10_20': { mode: 'google_walk', geometry: 'abc', distance: '1.5' },
    '20_30': { mode: 'custom_draw', geometry: { type: 'FeatureCollection', features: [{}] }, distance: '9' },
  }),
});

const createDays = () => [
  {
    id: 1,
    title: 'First',
    image_url: '',
    stops: [
      { id: 10, title: 'A', coords: [50, 20], image: 'https://example.org/a.jpg', media: [] },
      { id: 20, title: 'B', coords: [51, 20], image: '', media: [] },
    ],
  },
  { id: 2, title: 'Second', image_url: '', stops: [{ id: 30, title: 'C', coords: [52, 20], image: '', media: [] }] },
];

/**
 * Behaves as the REST routes do: ids for what is new, one revision for every write, 409 if it is old.
 */
const createServer = ({ revision = 5 } = {}) => {
  let nextId = 100;
  const server = {
    revision,
    requests: [],
    failures: {},
    onRequest: () => {},
    async put(endpoint, data) {
      server.requests.push({ endpoint, data: clone(data) });
      await server.onRequest(endpoint);
      const failure = server.failures[endpoint];
      if (failure) {
        delete server.failures[endpoint];
        throw Object.assign(new Error(failure.message), { status: failure.status });
      }
      if (data.revision !== server.revision) {
        throw Object.assign(new Error('Somebody else has changed this tour.'), { status: 409 });
      }
      server.revision += 1;
      if (!endpoint.endsWith('/itinerary')) {
        return { success: true, revision: server.revision, slug: data.slug || 'spring-tour', url: 'https://example.org/tour/spring-tour/', share_token: 'token' };
      }
      return {
        success: true,
        revision: server.revision,
        days: data.days.map((day) => ({
          id: day.id ?? (nextId += 1),
          stops: day.stops.map((stop) => stop.id ?? (nextId += 1)),
        })),
      };
    },
  };
  return server;
};

const openTour = (server = createServer()) => {
  let draft = createCreatorDraft(createTour(), createDays(), server.revision);
  const creator = {
    server,
    uploads: [],
    confirmations: [],
    confirmAnswer: true,
    getDraft: () => draft,
    update: (change) => { draft = change(draft); },
    publish: () => publishCreatorDraft({
      tourId: 7,
      getDraft: () => draft,
      updateDraft: creator.update,
      put: server.put,
      uploadPhoto: async (file) => {
        if (file.fails) {
          file.fails = false;
          throw new Error('The photo is too large.');
        }
        creator.uploads.push(file.name);
        return { id: 900 + creator.uploads.length, url: `https://example.org/${file.name}` };
      },
      confirmEmptying: async (emptied) => {
        creator.confirmations.push(emptied);
        return creator.confirmAnswer;
      },
    }),
    editStop: (id, changes) => creator.update((previous) => ({
      ...previous,
      days: previous.days.map((day) => ({
        ...day,
        stops: day.stops.map((stop) => (stop.id === id ? { ...stop, ...changes } : stop)),
      })),
    })),
    editSettings: (changes) => creator.update((previous) => ({ ...previous, settings: { ...previous.settings, ...changes } })),
    editLeg: (key, leg) => creator.update((previous) => ({ ...previous, legs: { ...previous.legs, [key]: leg } })),
  };
  return creator;
};

const findRequest = (creator, endpoint) => creator.server.requests.filter((request) => request.endpoint === endpoint);

test('a cover is sent only when it was changed, because a day may show that of its first stop', async () => {
  const creator = openTour();
  const [day] = creator.getDraft().days;
  const setDay = (changes) => creator.update((draft) => ({
    ...draft,
    days: draft.days.map((other) => (other.id === day.id ? { ...other, ...changes } : other)),
  }));
  const sentDay = () => findRequest(creator, 'tours/7/itinerary').at(-1).data.days[0];

  setDay({ title: 'Renamed' });
  await creator.publish();
  assert.equal('image_url' in sentDay(), false);

  setDay({ image_url: 'https://example.org/new.jpg' });
  await creator.publish();
  assert.equal(sentDay().image_url, 'https://example.org/new.jpg');

  setDay({ title: 'Renamed again' });
  await creator.publish();
  assert.equal('image_url' in sentDay(), false);

  setDay({ image_url: '' });
  await creator.publish();
  assert.equal(sentDay().image_url, '');
});

test('a tour that was only opened has nothing to publish', async () => {
  const creator = openTour();
  assert.equal(hasUnsavedChanges(creator.getDraft()), false);
  await creator.publish();
  assert.deepEqual(creator.server.requests, []);
});

test('publishing sends only what the person changed', async () => {
  const creator = openTour();
  creator.editSettings({ name: 'Summer tour' });
  await creator.publish();

  assert.deepEqual(creator.server.requests, [{ endpoint: 'tours/7', data: { name: 'Summer tour', revision: 5 } }]);
  assert.equal(hasUnsavedChanges(creator.getDraft()), false);
});

test('a change that was taken back leaves nothing to publish', async () => {
  const creator = openTour();
  creator.editSettings({ name: 'Summer tour' });
  creator.editSettings({ name: 'Spring tour' });
  await creator.publish();

  assert.deepEqual(creator.server.requests, []);
  assert.equal(hasUnsavedChanges(creator.getDraft()), false);
});

test('a changed or removed cover is sent under both names the server knows', async () => {
  const creator = openTour();
  creator.editStop(10, { image: '' });
  creator.editStop(20, { image: 'https://example.org/new.jpg' });
  await creator.publish();

  const [first, second] = findRequest(creator, 'tours/7/itinerary')[0].data.days[0].stops;
  assert.deepEqual([first.image, first.image_url], ['', '']);
  assert.deepEqual([second.image, second.image_url], ['https://example.org/new.jpg', 'https://example.org/new.jpg']);
});

test('a line between new stops is saved for the ids the server gives them', async () => {
  const creator = openTour();
  const [first, second] = [createDraftId(), createDraftId()];
  creator.update((draft) => ({
    ...draft,
    days: draft.days.map((day) => (day.id === 2
      ? { ...day, stops: [...day.stops, { id: first, title: 'D', coords: [53, 20] }, { id: second, title: 'E', coords: [54, 20] }] }
      : day)),
  }));
  creator.editLeg(`${first}_${second}`, { mode: 'custom_draw', geometry: { type: 'FeatureCollection', features: [{}] }, distance: 3 });
  await creator.publish();

  const sentStops = findRequest(creator, 'tours/7/itinerary')[0].data.days[1].stops;
  assert.deepEqual(sentStops.map((stop) => stop.id), [30, undefined, undefined]);
  assert.deepEqual(Object.keys(findRequest(creator, 'tours/7')[0].data.route_legs), ['101_102']);

  // What is on the screen keeps its id, and is not created a second time.
  creator.editStop(first, { title: 'D2' });
  await creator.publish();
  assert.deepEqual(findRequest(creator, 'tours/7/itinerary')[1].data.days[1].stops.map((stop) => stop.id), [30, 101, 102]);
  assert.equal(findRequest(creator, 'tours/7').length, 1);
});

test('edits made while publishing is running stay unsaved changes', async () => {
  const creator = openTour();
  creator.editStop(10, { title: 'A2' });
  creator.editSettings({ name: 'Summer tour' });
  creator.server.onRequest = async (endpoint) => {
    if (endpoint === 'tours/7/itinerary') {
      creator.editStop(20, { title: 'B2' });
      creator.editSettings({ description: 'Typed meanwhile' });
      creator.server.onRequest = () => {};
    }
  };
  await creator.publish();

  assert.equal(flattenCreatorStops(creator.getDraft().days)[1].title, 'B2');
  assert.equal(findRequest(creator, 'tours/7')[0].data.description, undefined);
  assert.equal(hasUnsavedChanges(creator.getDraft()), true);

  await creator.publish();
  assert.equal(findRequest(creator, 'tours/7/itinerary')[1].data.days[0].stops[1].title, 'B2');
  assert.equal(findRequest(creator, 'tours/7')[1].data.description, 'Typed meanwhile');
  assert.equal(hasUnsavedChanges(creator.getDraft()), false);
});

test('a line drawn while the settings are being saved stays an unsaved change', async () => {
  const creator = openTour();
  creator.editSettings({ name: 'Summer tour' });
  creator.server.onRequest = () => {
    creator.server.onRequest = () => {};
    creator.editLeg('10_20', { mode: 'google_walk', geometry: 'def', distance: 2 });
  };
  await creator.publish();
  assert.equal(hasUnsavedChanges(creator.getDraft()), true);

  await creator.publish();
  assert.deepEqual(Object.keys(findRequest(creator, 'tours/7')[1].data.route_legs), ['10_20']);
  assert.equal(hasUnsavedChanges(creator.getDraft()), false);
});

test('when the settings fail after the itinerary, publishing again sends only the settings', async () => {
  const creator = openTour();
  creator.editStop(10, { title: 'A2' });
  creator.editSettings({ name: 'Summer tour' });
  creator.server.failures['tours/7'] = { message: 'The name is too long.', status: 400 };

  await assert.rejects(creator.publish(), /days and stops are published, but the settings and route lines are not\. The name is too long\./);
  assert.equal(hasUnsavedChanges(creator.getDraft()), true);
  assert.equal(creator.getDraft().settings.name, 'Summer tour');

  await creator.publish();
  assert.equal(findRequest(creator, 'tours/7/itinerary').length, 1);
  assert.equal(findRequest(creator, 'tours/7').length, 2);
  assert.equal(hasUnsavedChanges(creator.getDraft()), false);
});

test('a photo that was uploaded is not uploaded again after a failure', async () => {
  const creator = openTour();
  creator.editStop(20, {
    pendingUploads: [
      { id: 'a', role: 'cover', file: { name: 'cover.jpg' } },
      { id: 'b', role: 'gallery', file: { name: 'gallery.jpg', fails: true } },
    ],
  });
  await assert.rejects(creator.publish(), /The photo gallery\.jpg could not be uploaded\. The photo is too large\./);
  assert.deepEqual(creator.server.requests, []);
  assert.equal(flattenCreatorStops(creator.getDraft().days)[1].image, 'https://example.org/cover.jpg');

  await creator.publish();
  assert.deepEqual(creator.uploads, ['cover.jpg', 'gallery.jpg']);
  const stop = findRequest(creator, 'tours/7/itinerary')[0].data.days[0].stops[1];
  assert.equal(stop.image, 'https://example.org/cover.jpg');
  assert.equal(stop.media.length, 1);
  assert.equal(stop.pendingUploads, undefined);
});

test('a conflict keeps the draft, and replacing the other version sends everything', async () => {
  const creator = openTour();
  creator.editStop(10, { title: 'A2' });
  creator.server.revision = 6;

  await assert.rejects(creator.publish(), (error) => error.status === 409);
  assert.equal(flattenCreatorStops(creator.getDraft().days)[0].title, 'A2');
  assert.equal(hasUnsavedChanges(creator.getDraft()), true);

  creator.update((draft) => ({ ...draft, revision: 6, overwrite: true }));
  await creator.publish();
  assert.equal(findRequest(creator, 'tours/7/itinerary')[1].data.confirm_empty, true);
  assert.deepEqual(Object.keys(findRequest(creator, 'tours/7')[0].data.route_legs), ['10_20', '20_30']);
  assert.equal(hasUnsavedChanges(creator.getDraft()), false);
});

test('an itinerary is emptied only after a confirmation', async () => {
  const creator = openTour();
  creator.confirmAnswer = false;
  creator.update((draft) => ({ ...draft, days: [] }));
  assert.equal(await creator.publish(), null);
  assert.deepEqual(creator.confirmations, [{ days: 2, stops: 3 }]);
  assert.deepEqual(creator.server.requests, []);

  creator.confirmAnswer = true;
  await creator.publish();
  assert.equal(findRequest(creator, 'tours/7/itinerary')[0].data.confirm_empty, true);

  const other = openTour();
  other.update((draft) => ({ ...draft, days: draft.days.slice(1) }));
  await other.publish();
  assert.deepEqual(other.confirmations, []);
  assert.equal(findRequest(other, 'tours/7/itinerary')[0].data.confirm_empty, false);
});

test('a line that is not calculated yet is published as a straight one and stays pending', async () => {
  const creator = openTour();
  creator.editLeg('10_20', { mode: 'osm_rail', geometry: '', distance: 0 });
  await creator.publish();

  assert.equal(findRequest(creator, 'tours/7')[0].data.route_legs['10_20'].mode, 'straight');
  assert.equal(creator.getDraft().legs['10_20'].mode, 'osm_rail');
});

test('the address the server chose replaces the one that was typed', async () => {
  const creator = openTour();
  creator.editSettings({ slug: 'Summer Tour' });
  const { put } = creator.server;
  creator.server.put = async (endpoint, data) => ({ ...await put(endpoint, data), slug: 'summer-tour-2' });
  await creator.publish();

  assert.equal(creator.getDraft().settings.slug, 'summer-tour-2');
  assert.equal(hasUnsavedChanges(creator.getDraft()), false);
});

test('route lines are read from the empty list PHP sends for an empty object', () => {
  assert.deepEqual(readRouteLegs([]), {});
  assert.deepEqual(readRouteLegs('[]'), {});
  assert.deepEqual(readRouteLegs(null), {});
  assert.deepEqual(readRouteLegs('{"1_2":{"mode":"straight"}}'), { '1_2': { mode: 'straight' } });
});

test('ids of new items never contain the separator of a leg key', () => {
  const ids = Array.from({ length: 50 }, createDraftId);
  assert.equal(new Set(ids).size, 50);
  assert.ok(ids.every((id) => !id.includes('_')));
});

test('a stop lands where it is dropped', () => {
  const days = [
    { id: 1, stops: [{ id: 'a' }, { id: 'b' }, { id: 'c' }] },
    { id: 2, stops: [{ id: 'd' }] },
  ];
  const order = (moved) => moved.map((day) => day.stops.map((stop) => stop.id).join(''));

  assert.deepEqual(order(moveCreatorStop(days, 'a', 1, 'c')), ['bca', 'd']);
  assert.deepEqual(order(moveCreatorStop(days, 'c', 1, 'a')), ['cab', 'd']);
  assert.deepEqual(order(moveCreatorStop(days, 'a', 1, 'end')), ['bca', 'd']);
  assert.deepEqual(order(moveCreatorStop(days, 'c', 1, 'start')), ['cab', 'd']);
  assert.deepEqual(order(moveCreatorStop(days, 'a', 2, 'd')), ['bc', 'ad']);
  assert.deepEqual(order(moveCreatorStop(days, 'a', 2, 'end')), ['bc', 'da']);
  assert.equal(moveCreatorStop(days, 'a', 1, 'a'), days);
  assert.equal(moveCreatorStop(days, 'c', 1, 'end'), days);
});

test('a stop goes step by step through the days, without the mouse', () => {
  const days = [
    { id: 1, stops: [{ id: 'a' }, { id: 'b' }] },
    { id: 2, stops: [] },
    { id: 3, stops: [{ id: 'c' }] },
  ];
  const order = (next) => next.map(({ stops }) => stops.map(({ id }) => id).join(''));
  assert.deepEqual(order(stepCreatorStop(days, 'b', -1)), ['ba', '', 'c']);
  assert.deepEqual(order(stepCreatorStop(days, 'a', 1)), ['ba', '', 'c']);
  assert.deepEqual(order(stepCreatorStop(days, 'b', 1)), ['a', 'b', 'c'], 'into an empty day');
  assert.deepEqual(order(stepCreatorStop(stepCreatorStop(days, 'b', 1), 'b', 1)), ['a', '', 'bc']);
  assert.deepEqual(order(stepCreatorStop(days, 'c', -1)), ['ab', 'c', '']);
  assert.equal(stepCreatorStop(days, 'a', -1), days, 'nothing changes at the very beginning');
  assert.equal(stepCreatorStop(days, 'c', 1), days, 'nor at the very end');
});

test('words that repeat the old time go when the time changes', () => {
  const stop = { id: 1, start_time: '11:30', end_time: '13:40', time_string: ' 11:30 - 13:40' };
  assert.deepEqual(changeStop(stop, 'start_time', '11:50'), { ...stop, start_time: '11:50', time_string: '' });
  assert.deepEqual(changeStop(stop, 'title', 'Lunch'), { ...stop, title: 'Lunch' });
  const other = { ...stop, time_string: 'by the gate' };
  assert.deepEqual(changeStop(other, 'end_time', '14:00'), { ...other, end_time: '14:00' });
  assert.deepEqual(changeStop({ id: 2 }, 'start_time', '09:00'), { id: 2, start_time: '09:00' });
});

test('a day takes its stops along when it moves', () => {
  const days = [{ id: 1, stops: [{ id: 'a' }] }, { id: 2, stops: [{ id: 'b' }] }];
  assert.deepEqual(stepCreatorDay(days, 2, -1).map(({ id, stops }) => `${id}${stops[0].id}`), ['2b', '1a']);
  assert.equal(stepCreatorDay(days, 1, -1), days);
  assert.equal(stepCreatorDay(days, 2, 1), days);
});

test('a new stop starts at the one before it, or else where the tour is', () => {
  const days = createDays();
  assert.deepEqual(getNewStopCoords(days, 1), [51, 20]);
  assert.deepEqual(getNewStopCoords([{ id: 9, stops: [] }, ...days], 9), [50, 20]);
  assert.deepEqual(getNewStopCoords([{ id: 9, stops: [] }], 9, [1, 2]), [1, 2]);
});

test('moving a stop clears calculated lines and keeps drawn ones', () => {
  const { legs, keptDrawnLine } = clearLinesOfMovedStop(readRouteLegs(createTour().route_legs), 20);
  assert.equal(legs['10_20'].geometry, '');
  assert.equal(legs['20_30'].geometry.type, 'FeatureCollection');
  assert.equal(keptDrawnLine, true);
});

test('every means of transport leads to a kind of line this site can draw', () => {
  const expected = {
    walk: ['google_walk', 'stadia_pedestrian', 'straight'],
    taxi: ['google_drive', 'stadia_auto', 'straight'],
    bus: ['google_drive', 'stadia_auto', 'straight'],
    car: ['google_drive', 'stadia_auto', 'straight'],
    train: ['osm_rail', 'osm_rail', 'osm_rail'],
    subway: ['osm_rail', 'osm_rail', 'osm_rail'],
    tram: ['osm_rail', 'osm_rail', 'osm_rail'],
    ferry: ['straight', 'straight', 'straight'],
    flight: ['straight', 'straight', 'straight'],
    other: ['straight', 'straight', 'straight'],
  };
  const sites = [{ hasGoogle: true, hasStadia: true }, { hasStadia: true }, {}];
  Object.keys(TRANSIT_MODES).forEach((transitMode) => {
    const modes = sites.map((providers) => selectBestRouteMode(transitMode, providers));
    assert.deepEqual(modes, expected[transitMode], transitMode);
    modes.forEach((mode, index) => {
      assert.ok(getRouteModeOptions(sites[index]).some(({ value }) => value === mode), `${transitMode}: ${mode}`);
    });
  });
});

test('a kind of line the site no longer offers is still shown where it is used', () => {
  assert.equal(getRouteModeOptions({}).some(({ value }) => value === 'google_drive'), false);
  assert.equal(getRouteModeOptions({}, 'google_drive').some(({ value }) => value === 'google_drive'), true);
});

test('an unknown visibility is described as closed, as the server treats it', () => {
  assert.equal(describeAudience({ visibility: 'public' }), 'Visible to everyone on the internet');
  assert.equal(describeAudience({ visibility: '' }), 'Visible to organisers');
});

const createDrawing = (points) => {
  const removed = [];
  const drawing = {
    removed,
    actionInstances: {
      draw__line: {
        lineDrawer: {
          shapeLngLats: points,
          featureData: {
            markers: new Map(points.map((point, index) => [index, { instance: { remove: () => removed.push(index) } }])),
          },
          updateFeatureSource: async () => {},
          endShape: async () => { points.length = 0; },
        },
      },
    },
  };
  return drawing;
};

test('a line that is not finished yet can be read', () => {
  const [line] = readUnfinishedShapes(createDrawing([[1, 2], [3, 4], [5, 6]]));
  assert.deepEqual(line.geometry, { type: 'LineString', coordinates: [[1, 2], [3, 4], [5, 6]] });
  assert.deepEqual(readUnfinishedShapes(createDrawing([[1, 2]])), []);
  assert.deepEqual(readUnfinishedShapes({ actionInstances: {} }), []);
});

test('an area needs three points before it can be kept', () => {
  const geoman = (shapeLngLats) => ({ actionInstances: { draw__polygon: { lineDrawer: { shapeLngLats } } } });
  assert.deepEqual(readUnfinishedShapes(geoman([[1, 2], [3, 4]])), []);
  assert.deepEqual(
    readUnfinishedShapes(geoman([[1, 2], [3, 4], [5, 6]]))[0].geometry,
    { type: 'Polygon', coordinates: [[[1, 2], [3, 4], [5, 6], [1, 2]]] },
  );
});

test('the drawing tools change the shapes and leave the texts alone', () => {
  const line = { type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates: [[24, 46], [25, 47]] } };
  const area = { type: 'Feature', properties: {}, geometry: { type: 'Polygon', coordinates: [[[24, 46], [25, 46], [25, 47], [24, 46]]] } };
  const text = createTextDrawing('Meeting point', [46.5, 24.5]);
  assert.deepEqual(text, {
    type: 'Feature',
    properties: { isText: true, text: 'Meeting point' },
    geometry: { type: 'Point', coordinates: [24.5, 46.5] },
  });

  const saved = serializeDrawings([text, line]);
  assert.deepEqual(getShapes(saved), [line]);
  assert.deepEqual(readDrawings(replaceShapes(saved, [area])), [area, text]);
  assert.deepEqual(readDrawings(replaceShapes(saved, [])), [text]);
  assert.equal(replaceShapes(serializeDrawings([line]), []), '', 'nothing is left of the last drawing');
  ['', null, '{}', '[]', 'broken'].forEach((value) => assert.deepEqual(readDrawings(value), []));

  assert.deepEqual([text, line, area].map(describeDrawing), ['Meeting point', 'Line', 'Area']);
  assert.deepEqual(getDrawingPlaces(line), [[46, 24], [47, 25]]);
  assert.deepEqual(getDrawingPlaces(text), [[46.5, 24.5]]);
});

test('the chosen drawing is deleted, even when a line was finished in the meantime', () => {
  const shape = (name) => ({ properties: { name }, geometry: { type: 'LineString', coordinates: [] } });
  const text = (name) => createTextDrawing(name, [0, 0]);
  const drawings = [shape('a'), shape('b'), text('one'), text('two')];
  const names = (list) => list.map(({ properties }) => properties.name || properties.text);
  const later = [shape('a'), shape('b'), shape('new'), text('one'), text('two')];
  assert.deepEqual(names(getDrawingRemover(drawings, 1)(later)), ['a', 'new', 'one', 'two']);
  assert.deepEqual(names(getDrawingRemover(drawings, 2)(later)), ['a', 'b', 'new', 'two']);
  assert.deepEqual(names(getDrawingRemover(drawings, 3)(drawings)), ['a', 'b', 'one']);
});

test('only the last point of an unfinished line is undone', async () => {
  const points = [[1, 2], [3, 4], [5, 6]];
  const drawing = createDrawing(points);
  await undoLastPoint(drawing);
  assert.deepEqual(points, [[1, 2], [3, 4]]);
  assert.deepEqual(drawing.removed, [2]);

  await undoLastPoint(drawing);
  await undoLastPoint(drawing);
  assert.deepEqual(points, []);
  await undoLastPoint(drawing);
});
