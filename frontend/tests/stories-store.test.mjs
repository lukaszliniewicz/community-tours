import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test, { after } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

import { build } from 'esbuild';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

// The store leaves out file extensions, as Vite allows, so it is bundled first.
// The map engines are only preloaded from there and need a real browser.
const bundleDirectory = fs.mkdtempSync(path.join(os.tmpdir(), 'stories-store-'));
after(() => fs.rmSync(bundleDirectory, { recursive: true }));
const bundle = path.join(bundleDirectory, 'store.mjs');
await build({
  entryPoints: [path.join(frontendRoot, 'src/store/tourStore.js')],
  bundle: true,
  format: 'esm',
  logLevel: 'error',
  outfile: bundle,
  plugins: [{
    name: 'without-map-engines',
    setup: ({ onLoad }) => onLoad({ filter: /preloadMapRuntime/ }, () => ({
      contents: 'export const preloadMapRuntime = async () => {};',
    })),
  }],
});

const TOTAL = 130;
const minutes = (count) => new Date(Date.UTC(2026, 0, 1, 0, count)).toISOString().slice(0, 19).replace('T', ' ');
const createStory = (id, extra = {}) => ({
  id, parent_id: 0, stop_id: id % 2 ? 11 : 12, content: `<p>Story ${id}</p>`, created_at: minutes(id), likes_count: 0, media: [], ...extra,
});

const createServer = () => {
  const stories = Array.from({ length: TOTAL }, (_, index) => createStory(index + 1));
  stories.push(createStory(500, { parent_id: 3, stop_id: 11 }));
  const failing = new Set();
  const missing = new Set();
  // A rail line in two pieces and one of Google's, as the plugin sends them.
  // The points are those of the example in Google's description of the format.
  const routeLines = {
    '11_12': { mode: 'osm_rail', distance: '15.94', lines: ['_p~iF~ps|U_ulLnnqC_mqNvxq`@', '_p~iF~ps|U_ulLnnqC'] },
    '12_11': { mode: 'google_drive', distance: '2.5', geometry: '_p~iF~ps|U_ulLnnqC' },
  };
  const requests = [];

  const listStories = (filter, params) => {
    const roots = stories.filter((story) => !story.parent_id && filter(story)).sort((a, b) => b.id - a.id);
    if (params.has('story')) {
      const linked = stories.find((story) => String(story.id) === params.get('story'));
      if (!linked) return { status: 404, data: { code: 'not_found', message: 'Story not found.' } };
      const rootId = linked.parent_id || linked.id;
      return { data: stories.filter((story) => story.id === rootId || story.parent_id === rootId) };
    }
    const size = Number(params.get('per_page'));
    const from = (Number(params.get('page')) - 1) * size;
    const page = roots.slice(from, from + size);
    const ids = new Set(page.map((story) => story.id));
    return {
      data: [...page, ...stories.filter((story) => ids.has(story.parent_id))].map((story) => ({ ...story })),
      hasMore: from + size < roots.length,
    };
  };

  const broken = { status: 500, data: { code: 'broken', message: 'The database is away.' } };

  // Each part of the opening is what its own route answers.
  const answerPart = (name) => {
    const route = `tours/1/${name}`;
    const { data, hasMore, status = 200 } = failing.has(route) ? broken : answer(route, new URLSearchParams({ page: '1', per_page: '50' }));
    return { body: data, status, headers: { 'X-Community-Tour-Has-More': hasMore ? '1' : '0' } };
  };

  const answer = (route, params) => {
    if (route === 'tours/1') {
      assert.equal(params.get('opening'), '1');
      return { data: {
        id: 1, name: 'Japan', can_post_story: true, can_comment: true, route_lines: routeLines,
        opening: Object.fromEntries(['itinerary', 'stories', 'attributions', 'profile'].filter((name) => !missing.has(name)).map((name) => [name, answerPart(name)])),
      } };
    }
    if (route === 'tours/1/itinerary') {
      return { data: [{ id: 1, stops: [
        { id: 11, title: 'Temple', image: 'https://cdn.test/old.jpg', cover_media: [{ url: 'old-small' }], coords: [35, 135] },
        { id: 12, title: 'Garden', image: '', coords: [35.1, 135.1] },
      ] }] };
    }
    if (route === 'tours/1/announcements') return { data: { announcements: [{ id: 1 }], recipients: 3 } };
    if (route === 'tours/1/profile') return { data: { user: { name: 'Mika' }, stories: [], bookmarks: [], pagination: {} } };
    if (route === 'tours/1/attributions') return { data: { 'https://cdn.test/old.jpg': 'Photo: Mika' } };
    if (route === 'tours/1/stories' && params.has('reported')) {
      return { data: stories.filter((story) => story.reports).map((story) => ({ ...story })) };
    }
    if (route === 'tours/1/stories') return listStories(() => true, params);
    const stop = route.match(/^stops\/(\d+)\/stories$/);
    if (stop) return listStories((story) => story.stop_id === Number(stop[1]), params);
    throw new Error(`Unexpected request: ${route}`);
  };

  return {
    failing,
    missing,
    requests,
    stories,
    fetch: async (address) => {
      const url = new URL(address);
      const route = url.pathname.replace('/wp-json/community-tour/v1/', '');
      requests.push(route + url.search);
      const { data, hasMore, status = 200 } = failing.has(route) ? broken : answer(route, url.searchParams);
      return new Response(JSON.stringify(data), {
        status,
        headers: { 'X-Community-Tour-Has-More': hasMore ? '1' : '0' },
      });
    },
  };
};

const until = async (condition) => {
  for (let tries = 0; tries < 200 && !condition(); tries += 1) await new Promise((resolve) => { setTimeout(resolve, 5); });
  assert.ok(condition(), 'the expected state was not reached');
};

let copies = 0;
const openTour = async (prepare = () => {}) => {
  const server = createServer();
  prepare(server);
  globalThis.window = {
    communityTourData: { apiUrl: 'https://example.test/wp-json/community-tour/v1/', homeUrl: 'https://example.test/', isLoggedIn: '1', nonce: 'abc123' },
    location: { search: '', pathname: '/tour/japan/', hash: '', origin: 'https://example.test', href: 'https://example.test/tour/japan/' },
  };
  globalThis.fetch = server.fetch;
  copies += 1;
  const { useTourStore } = await import(`${pathToFileURL(bundle)}?copy=${copies}`);
  await useTourStore.getState().initTour(1);
  return { server, get: useTourStore.getState };
};
const rootsOf = (stories) => stories.filter((story) => !story.parent_id);

test('every story of a tour arrives, not only the newest fifty', async () => {
  const { get } = await openTour();
  await until(() => !get().hasMoreStories && !get().loadingMoreStories && get().storyPage === 3);
  assert.equal(rootsOf(get().allTourStories).length, TOTAL);
  assert.deepEqual(get().stories[11].filter((story) => story.parent_id).map((story) => story.id), [500]);
});

test('reported stories arrive also from pages that are not loaded', async () => {
  const { get, server } = await openTour();
  await until(() => !get().hasMoreStories && !get().loadingMoreStories && get().storyPage === 3);
  server.stories.push(createStory(1000, { created_at: '2025-01-01 00:00:00', reports: [{ id: 1, reason: 'Rude' }] }));
  await get().loadReportedStories();
  assert.equal(rootsOf(get().allTourStories).length, TOTAL + 1);
  assert.equal(get().allTourStories.at(-1).reports[0].reason, 'Rude');

  server.failing.add('tours/1/stories');
  const { warn } = console;
  console.warn = () => {};
  await get().loadReportedStories();
  console.warn = warn;
  assert.equal(rootsOf(get().allTourStories).length, TOTAL + 1);
  assert.equal(get().storiesError, '');
});

test('opening a tour takes one request, whatever it shows', async () => {
  const { get, server } = await openTour((mock) => mock.stories.splice(0, TOTAL - 40));
  await until(() => get().currentUser && get().allTourStories.length > 0 && Object.keys(get().attributions).length > 0);
  await new Promise((resolve) => { setTimeout(resolve, 20); });
  assert.deepEqual(server.requests, ['tours/1?opening=1']);
  assert.equal(get().currentUser.name, 'Mika');
  assert.equal(get().attributions['https://cdn.test/old.jpg'], 'Photo: Mika');
  assert.equal(get().allStops.length, 2);
  assert.equal(get().loadingStories, false);
});

test('an itinerary that was refused or left out is an error, never an empty tour', async () => {
  const failed = await openTour((server) => server.failing.add('tours/1/itinerary'));
  assert.equal(failed.get().error, 'The database is away.');
  assert.equal(failed.get().errorStatus, 500);
  assert.equal(failed.get().itineraryLoaded, false);

  const leftOut = await openTour((server) => server.missing.add('itinerary'));
  assert.match(leftOut.get().error, /could not be loaded/);
  assert.equal(leftOut.get().itineraryLoaded, false);
});

test('encoded route lines become the lines the map draws', async () => {
  const { get } = await openTour();
  const legs = get().tourDetails.parsed_route_legs;
  assert.deepEqual(legs['11_12'], {
    mode: 'osm_rail',
    distance: '15.94',
    geometry: { type: 'MultiLineString', coordinates: [[[-120.2, 38.5], [-120.95, 40.7], [-126.453, 43.252]], [[-120.2, 38.5], [-120.95, 40.7]]] },
  });
  assert.equal(legs['12_11'].geometry, '_p~iF~ps|U_ulLnnqC');
  assert.equal(get().allStops[0].distanceToNext, 15.94);
  assert.equal(get().allStops[0].isDistanceEstimate, false);
});

test('a failed profile request does not hide the stories', async () => {
  const { get } = await openTour((server) => server.failing.add('tours/1/profile'));
  await until(() => get().allTourStories.length > 0);
  assert.equal(get().error, null);
  assert.equal(get().tourDetails.name, 'Japan');
});

test('a failed stories request says so, leaves the tour open and can be repeated', async () => {
  const { get, server } = await openTour((mock) => mock.failing.add('tours/1/stories'));
  await until(() => get().storiesError !== '');
  assert.match(get().storiesError, /database is away/);
  assert.equal(get().error, null);
  assert.equal(get().allStops.length, 2);

  server.failing.clear();
  // The button hands its click to the handler.
  await get().loadStories({ type: 'click' });
  assert.equal(get().storiesError, '');
  assert.equal(rootsOf(get().allTourStories).length, 50);
});

test('a tour that cannot be loaded reports the reason and its status', async () => {
  const { get } = await openTour((server) => server.failing.add('tours/1'));
  assert.equal(get().error, 'The database is away.');
  assert.equal(get().errorStatus, 500);
});

test('the older stories of one stop load from that stop', async () => {
  const { get } = await openTour((server) => server.failing.add('tours/1/stories'));
  await until(() => get().storiesError !== '');
  await get().loadStopStories(11);
  assert.equal(rootsOf(get().stories[11]).length, 50);
  assert.equal(get().stopStories[11].hasMore, true);
  await get().loadStopStories(11, { more: true });
  assert.equal(rootsOf(get().stories[11]).length, TOTAL / 2);
  assert.equal(get().stopStories[11].hasMore, false);
});

test('a link to an old story or to a reply in it loads the conversation', async () => {
  const { get, server } = await openTour((mock) => mock.failing.add('tours/1/stories'));
  await until(() => get().storiesError !== '');
  server.failing.clear();
  assert.equal((await get().loadStory(500)).id, 3);
  assert.deepEqual(get().allTourStories.map((story) => story.id).sort(), [3, 500]);
  assert.equal(await get().loadStory(999), null);
});

test('a change refreshes its own conversation and keeps the reader where they are', async () => {
  const { get, server } = await openTour();
  await until(() => get().storyPage === 3 && !get().loadingMoreStories);
  server.stories.find((story) => story.id === 3).content = '<p>Edited</p>';
  await get().refreshStories([3]);
  assert.equal(rootsOf(get().allTourStories).length, TOTAL);
  assert.equal(get().allTourStories.find((story) => story.id === 3).content, '<p>Edited</p>');
  assert.equal(get().storyPage, 3);

  await get().handleStoryAdded();
  assert.equal(rootsOf(get().allTourStories).length, TOTAL);
  assert.equal(get().storyPage, 3);
});

test('a story deleted elsewhere leaves the feed when it is refreshed', async () => {
  const { get, server } = await openTour();
  await until(() => get().storyPage === 3 && !get().loadingMoreStories);
  server.stories.splice(server.stories.findIndex((story) => story.id === TOTAL - 5), 1);
  await get().loadStories();
  assert.equal(get().allTourStories.some((story) => story.id === TOTAL - 5), false);
});

test('a new cover shows at once, wherever the stop is shown', async () => {
  const { get } = await openTour();
  get().setFullscreenStop(get().allStops[0]);
  get().updateStopLocally(11, { image: 'https://cdn.test/new.jpg' });
  const copies11 = [get().allStops[0], get().filteredStops[0], get().itinerary[0].stops[0], get().fullscreenStop];
  copies11.forEach((stop) => {
    assert.equal(stop.image, 'https://cdn.test/new.jpg');
    assert.deepEqual(stop.cover_media, []);
  });
});

test('an older list of announcements does not undo what an organiser has just done', async () => {
  const { get } = await openTour();
  const ids = () => get().tourDetails.announcements.map(({ id }) => id);
  await get().loadAnnouncements();
  assert.deepEqual(ids(), [1]);

  const answers = get().loadAnnouncements();
  get().addAnnouncement({ id: 2 });
  assert.equal((await answers).recipients, 3);
  assert.deepEqual(ids(), [2, 1]);

  const late = get().loadAnnouncements();
  get().removeAnnouncement(1);
  await late;
  assert.deepEqual(ids(), [2]);
});
