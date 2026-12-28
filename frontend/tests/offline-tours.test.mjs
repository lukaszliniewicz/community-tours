import assert from 'node:assert/strict';
import test from 'node:test';

const ORIGIN = 'https://example.test';
const SCOPE = `${ORIGIN}/tours/`;
const PAGE = `${SCOPE}kyoto/`;
const photo = (id, { size = 'card', version = 'a' } = {}) => (
  `${ORIGIN}/wp-json/community-tour/v1/media/${id}/derivative/${size}?v=${version}&tour_id=7&ct_media_exp=1&ct_media_sig=s`
);
const media = (id, version) => ({ id, media_id: id, type: 'image', url: photo(id, { version }), card_url: photo(id, { version }), thumb_url: photo(id, { size: 'thumb', version }) });

const makeTour = ({ versions = ['a', 'a', 'a'], documents = [] } = {}) => ({
  id: 7,
  name: 'Kyoto',
  share_token: 'secret-link',
  route_lines: {},
  map_tile_url: 'https://tiles.test/{z}/{x}/{y}.png?key=tile-key',
  parsed_route_legs: { 1: {} },
  documents,
  opening: {
    itinerary: { status: 200, headers: {}, body: [{ id: 1, stops: [
      { id: 1, title: 'Temple', media: [media(101, versions[0]), media(102, versions[1])], documents: [] },
      ...(versions[2] ? [{ id: 2, title: 'Garden', media: [media(103, versions[2])], documents: [] }] : []),
    ] }] },
    stories: { status: 200, headers: { 'X-Community-Tour-Has-More': '1' }, body: [] },
  },
});

// One count for the whole file, so that no visit gets the module of another device.
let visits = 0;

/** A device that keeps its caches and cookies from one visit to the next. */
function createDevice(t) {
  const names = ['window', 'document', 'navigator', 'caches', 'fetch'];
  const before = names.map((name) => [name, Object.getOwnPropertyDescriptor(globalThis, name)]);
  t.after(() => before.forEach(([name, property]) => (
    property ? Object.defineProperty(globalThis, name, property) : delete globalThis[name]
  )));
  const set = (name, value) => Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });

  const device = { stores: new Map(), cookies: new Map(), registrations: [], requests: [], tour: makeTour(), answer: null, maxPuts: Infinity };
  const keyOf = (request) => (typeof request === 'string' ? request : request.url);
  const openCache = (name) => {
    if (!device.stores.has(name)) device.stores.set(name, new Map());
    const store = device.stores.get(name);
    return {
      match: async (request) => store.get(keyOf(request))?.clone(),
      matchAll: async () => [...store.values()].map((response) => response.clone()),
      put: async (request, response) => {
        if (store.size >= device.maxPuts) throw new DOMException('Full', 'QuotaExceededError');
        store.set(keyOf(request), response);
      },
      keys: async () => [...store.keys()].map((url) => new Request(url)),
      delete: async (request) => store.delete(keyOf(request)),
    };
  };
  set('caches', {
    open: async (name) => openCache(name),
    has: async (name) => device.stores.has(name),
    keys: async () => [...device.stores.keys()],
    delete: async (name) => device.stores.delete(name),
  });
  set('fetch', async (address) => {
    const url = String(address?.url || address);
    device.requests.push(url);
    if (device.answer) return device.answer(url);
    if (url.includes('/api/')) return Response.json(device.tour);
    return new Response(`content of ${url}`, { headers: { 'Content-Type': url.endsWith('.pdf') ? 'application/pdf' : 'image/jpeg' } });
  });

  /** Opens the tour's page: a new page has none of the last one's memory. */
  device.visit = async ({ connection, pwaEnabled = 0, saved = false, shareToken = 'secret-link', userId = 5 } = {}) => {
    device.requests = [];
    const serviceWorker = {
      getRegistrations: async () => device.registrations,
      register: async (scriptURL, { scope }) => {
        const registration = {
          scope, active: { scriptURL },
          unregister: async () => { device.registrations = device.registrations.filter((item) => item !== registration); },
        };
        device.registrations = [...device.registrations.filter((item) => item.scope !== scope), registration];
        return registration;
      },
    };
    set('navigator', { serviceWorker, connection, storage: { persist: async () => true } });
    set('document', {
      documentElement: { lang: 'en-GB' },
      get cookie() { return [...device.cookies].map(([name, value]) => `${name}=${value}`).join('; '); },
      set cookie(text) {
        const [name, value] = text.split(';')[0].split('=');
        if (/max-age=0/.test(text)) device.cookies.delete(name);
        else device.cookies.set(name, value);
      },
    });
    set('window', {
      caches: globalThis.caches,
      location: new URL(`${PAGE}?token=secret-link&stop=2`),
      communityTourData: {
        apiUrl: `${ORIGIN}/api/`, baseSlug: 'tours', googleMapsApiKey: 'maps-key', homeUrl: `${ORIGIN}/`, isLoggedIn: userId > 0,
        logoutUrl: `${ORIGIN}/wp-login.php?_wpnonce=log-out-key`, nonce: 'login-key', pwaEnabled, pwaScope: SCOPE,
        shareToken, userId, userName: 'Kim', ...(saved ? { isSavedCopy: true, nonce: '' } : {}),
      },
    });
    visits += 1;
    return import(`../src/offline/savedTours.js?visit=${visits}`);
  };
  device.saved = (id = 7) => device.stores.get(`community-tour-saved-${id}`);
  device.savedPhotos = () => [...(device.saved()?.keys() || [])].filter((url) => url.includes('ct_saved_photo')).map((url) => url.split('=')[1]).sort();
  device.photoRequests = () => device.requests.filter((url) => url.includes('/media/')).map((url) => url.match(/media\/(\d+)\/derivative\/(\w+)/).slice(1).join(':'));
  return device;
}

const refuseConnection = () => { throw new TypeError('Failed to fetch'); };

test('a copy has the text, one picture of each photo and the site\'s own documents, but no keys', async (t) => {
  const device = createDevice(t);
  device.tour.documents = [
    { title: 'Packing list', url: `${ORIGIN}/uploads/packing.pdf` },
    { title: 'Elsewhere', url: 'https://elsewhere.test/visa.pdf' },
  ];
  const { saveTour, useSavedCopy } = await device.visit();
  await saveTour(7);

  const { copy, error, isSaving } = useSavedCopy.getState();
  assert.equal(error, '');
  assert.equal(isSaving, false);
  assert.equal(copy.missing, 0);
  assert.ok(copy.bytes > 0);
  assert.deepEqual(device.photoRequests().sort(), ['101:card', '102:thumb', '103:card']);
  assert.equal(device.requests.some((url) => url.includes('elsewhere.test')), false);

  const page = device.saved().get(`${PAGE}?ct_saved_page=1`);
  const text = await page.clone().text();
  for (const secret of ['secret-link', 'login-key', 'log-out-key', 'maps-key', 'tile-key']) assert.equal(text.includes(secret), false, `${secret} stays out`);
  assert.equal([...device.saved().keys()].some((key) => key.includes('secret-link')), false);
  assert.deepEqual(device.registrations.map(({ active, scope }) => [active.scriptURL, scope]), [[`${ORIGIN}/?ct_pwa_file=sw&saved=1`, SCOPE]]);
});

test('the worker of a saved tour outlasts the app being switched off', async (t) => {
  const device = createDevice(t);
  await (await device.visit({ pwaEnabled: 1 })).saveTour(7);
  assert.equal(device.registrations[0].active.scriptURL, `${ORIGIN}/?ct_pwa_file=sw&saved=1`);
});

test('without a connection the copy opens, says so and uses the kept documents', async (t) => {
  const device = createDevice(t);
  device.tour.documents = [{ title: 'Packing list', url: `${ORIGIN}/uploads/packing.pdf` }];
  await (await device.visit()).saveTour(7);

  device.answer = refuseConnection;
  for (const saved of [true, false]) {
    const { openTour } = await device.visit({ saved });
    const tour = await openTour(7);
    assert.ok(Date.parse(tour.saved_at) > 0);
    assert.equal(tour.documents[0].url, `${SCOPE}?ct_saved_file=${encodeURIComponent(`${ORIGIN}/uploads/packing.pdf`)}`);
    assert.equal(tour.opening.itinerary.body[0].stops.length, 2);
  }
  const { openTour } = await device.visit();
  await assert.rejects(openTour(8), { code: 'network_error' }, 'another tour is not there');
});

test('a refusal by the site is never covered up by the copy', async (t) => {
  const device = createDevice(t);
  await (await device.visit()).saveTour(7);
  device.answer = () => Response.json({ code: 'forbidden', message: 'No.' }, { status: 403 });
  const { openTour } = await device.visit();
  await assert.rejects(openTour(7), { status: 403 });
});

test('the copy opens when the site cannot answer, or not in time', async (t) => {
  const device = createDevice(t);
  await (await device.visit()).saveTour(7);
  for (const status of [429, 500, 503]) {
    device.answer = () => new Response('Busy', { status });
    const { openTour } = await device.visit();
    assert.ok((await openTour(7)).saved_at, `after ${status}`);
    await assert.rejects(openTour(8), { status }, 'without a copy the error is shown');
  }

  let answer;
  device.answer = () => new Promise((resolve) => { answer = resolve; });
  const { openTour } = await device.visit();
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const opening = openTour(7);
  for (let turn = 0; turn < 20; turn += 1) await new Promise(setImmediate);
  t.mock.timers.tick(10000);
  assert.ok((await opening).saved_at, 'after a connection that hangs');
  answer(Response.json(device.tour));
});

test('without a connection a copy opens only for the person who used the site here last', async (t) => {
  // The page of a copy always carries the name of its owner, so only the site's cookie can tell.
  for (const [cookie, opens] of [[undefined, true], ['5', true], ['0', false], ['0-new', false], ['6-new', false], ['5-new', true]]) {
    const device = createDevice(t);
    await (await device.visit()).saveTour(7);
    if (cookie) device.cookies.set('ct_device_user', cookie);
    device.answer = refuseConnection;
    const { openTour } = await device.visit({ saved: true });
    if (opens) assert.ok((await openTour(7)).saved_at, `last user ${cookie}`);
    else await assert.rejects(openTour(7), `last user ${cookie}`);
    assert.equal(Boolean(device.saved()), opens);
  }
});

test('a copy goes when the tour is closed to its owner, and not for any other refusal', async (t) => {
  const forbidden = { code: 'forbidden', status: 403 };
  const cases = [
    ['deleted', {}, { code: 'not_found', status: 404 }, false],
    ['closed to its owner', { shareToken: '' }, forbidden, false],
    ['the link was withdrawn', {}, forbidden, false],
    ['opened without the link', { visit: { shareToken: '' } }, forbidden, true],
    ['the login has run out', { visit: { userId: 0 } }, forbidden, true],
    ['a firewall', {}, { code: '', status: 403 }, true],
    ['the plugin is being replaced', {}, { code: 'rest_no_route', status: 404 }, true],
  ];
  for (const [name, { shareToken = 'secret-link', visit = {} }, error, stays] of cases) {
    const device = createDevice(t);
    await (await device.visit({ shareToken })).saveTour(7);
    const { forgetIfClosed } = await device.visit({ shareToken, ...visit });
    await forgetIfClosed(7, error);
    assert.equal(Boolean(device.saved()), stays, name);
  }
});

test('a protected document is found again although its address is signed anew', async (t) => {
  const device = createDevice(t);
  const file = (signature) => `${ORIGIN}/wp-json/community-tour/v1/media/9/original?tour_id=7&ct_media_exp=${signature}&ct_media_sig=s${signature}`;
  device.tour.documents = [{ title: 'Map', url: file(1) }];
  await (await device.visit()).saveTour(7);
  const { openTour, refreshCopy, useSavedCopy } = await device.visit();
  await refreshCopy(7, { ...makeTour(), documents: [{ title: 'Map', url: file(2) }] });
  assert.deepEqual(device.requests, [], 'nothing is loaded again');
  assert.equal(useSavedCopy.getState().copy.missing, 0);
  device.answer = refuseConnection;
  assert.ok((await openTour(7)).documents[0].url.startsWith(`${SCOPE}?ct_saved_file=`));
});

test('downloads leave room for the others on the same Wi-Fi', async (t) => {
  const device = createDevice(t);
  const starts = [];
  device.answer = (url) => {
    if (url.includes('/api/')) return Response.json(device.tour);
    starts.push(Date.now());
    return new Response('x', { headers: { 'Content-Type': 'image/jpeg' } });
  };
  await (await device.visit()).saveTour(7);
  assert.equal(starts.length, 3);
  assert.ok(starts[2] - starts[0] >= 380, `${starts[2] - starts[0]} ms for three`);
});

test('an answer without the days does not replace a good copy', async (t) => {
  const device = createDevice(t);
  await (await device.visit()).saveTour(7);
  const broken = makeTour();
  broken.opening.itinerary = { status: 500, headers: {}, body: null };
  const { refreshCopy } = await device.visit();
  await refreshCopy(7, broken);
  device.answer = refuseConnection;
  const { openTour } = await device.visit();
  assert.equal((await openTour(7)).opening.itinerary.body[0].stops.length, 2);
});

test('another member never sees the copy, and an expired login keeps it as it was', async (t) => {
  const device = createDevice(t);
  await (await device.visit()).saveTour(7);

  const visitor = await device.visit({ userId: 0 });
  await visitor.refreshCopy(7, makeTour({ versions: ['a', 'a', null] }));
  assert.deepEqual(device.savedPhotos(), ['101', '102', '103'], 'what a visitor sees does not replace it');
  assert.ok(visitor.useSavedCopy.getState().copy);

  const other = await device.visit({ userId: 6 });
  await other.refreshCopy(7, makeTour());
  assert.equal(device.saved(), undefined);
  assert.equal(other.useSavedCopy.getState().copy, null);
});

test('an update fetches only what has changed and drops what is gone', async (t) => {
  const device = createDevice(t);
  await (await device.visit()).saveTour(7);
  const { refreshCopy } = await device.visit();
  await refreshCopy(7, makeTour({ versions: ['turned', 'a', null] }));
  assert.deepEqual(device.photoRequests(), ['101:card']);
  assert.deepEqual(device.savedPhotos(), ['101', '102']);

  const onMobileData = await device.visit({ connection: { type: 'cellular' } });
  await onMobileData.refreshCopy(7, makeTour({ versions: ['turned', 'b', 'b'] }));
  assert.deepEqual(device.photoRequests(), [], 'pictures wait for Wi-Fi');
  assert.equal(onMobileData.useSavedCopy.getState().copy.missing, 1);
});

test('nothing is kept from a tour that nobody has saved', async (t) => {
  const device = createDevice(t);
  const { refreshCopy } = await device.visit();
  await refreshCopy(7, makeTour());
  assert.equal(device.stores.size, 0);
  assert.equal(device.requests.length, 0);
});

test('a photo that fails is counted, and a full device says so', async (t) => {
  const device = createDevice(t);
  device.answer = (url) => {
    if (url.includes('/api/')) return Response.json(device.tour);
    return url.includes('/102/') ? new Response('', { status: 404 }) : new Response('x', { headers: { 'Content-Type': 'image/jpeg' } });
  };
  const first = await device.visit();
  await first.saveTour(7);
  assert.equal(first.useSavedCopy.getState().copy.missing, 1);
  await first.forgetTour(7);
  assert.equal(device.stores.size, 0);
  assert.equal(device.registrations.length, 0, 'the worker goes with the last copy');

  device.maxPuts = 2;
  const second = await device.visit();
  await second.saveTour(7);
  assert.match(second.useSavedCopy.getState().error, /no more room/);
  assert.equal(second.useSavedCopy.getState().copy.missing, 2);
});

test('the worker is limited to the tours, and an older one elsewhere is removed', async (t) => {
  const device = createDevice(t);
  await device.visit({ pwaEnabled: 1 });
  const stray = (scriptURL, scope) => {
    const registration = { scope, active: { scriptURL }, unregister: async () => { device.registrations = device.registrations.filter((item) => item !== registration); } };
    return registration;
  };
  device.registrations = [stray(`${ORIGIN}/?ct_pwa_file=sw`, `${ORIGIN}/`), stray(`${ORIGIN}/network-sw.js`, `${ORIGIN}/`)];
  const { startTourWorker } = await import('../src/offline/tourWorker.js');
  await startTourWorker();
  assert.deepEqual(device.registrations.map(({ active, scope }) => [active.scriptURL, scope]), [
    [`${ORIGIN}/network-sw.js`, `${ORIGIN}/`],
    [`${ORIGIN}/?ct_pwa_file=sw`, SCOPE],
  ]);
});
