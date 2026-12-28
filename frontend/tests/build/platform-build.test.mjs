import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const pluginRoot = path.resolve(
  path.dirname(fileURLToPath(import.meta.url)),
  '../../../wp/community-tour',
);
const assetsRoot = path.join(pluginRoot, 'assets');
const read = (file) => fs.readFileSync(path.join(assetsRoot, file), 'utf8');
const files = fs.readdirSync(assetsRoot).filter((file) => fs.statSync(path.join(assetsRoot, file)).isFile());
const manifest = JSON.parse(read('.vite/manifest.json'));

/** Every script the browser fetches before an entry can run. */
const staticClosure = (key, seen = new Set()) => {
  if (seen.has(key)) return seen;
  seen.add(key);
  (manifest[key].imports || []).forEach((dependency) => staticClosure(dependency, seen));
  return seen;
};
const closureFiles = (key) => [...staticClosure(key)].map((name) => manifest[name].file);

test('the plugin finds every entry it asks for', () => {
  const plugin = fs.readFileSync(path.join(pluginRoot, 'community-tour.php'), 'utf8');
  for (const entry of ['src/main.jsx', 'src/admin.jsx', 'src/docs-admin.jsx', 'src/style.css']) {
    assert.ok(plugin.includes(`'${entry}'`), `${entry} is looked up by the plugin`);
    assert.equal(manifest[entry]?.isEntry, true, `${entry} is built`);
    assert.ok(files.includes(manifest[entry].file));
  }
});

test('the tour does not wait on the entry that is importing it', () => {
  assert.ok(manifest['src/main.jsx'].dynamicImports.includes('src/TourApp.jsx'));
  assert.equal(staticClosure('src/TourApp.jsx').has('src/main.jsx'), false);
});

/** A built file's name without its hash, which can spell anything, "mux" included. */
const nameOf = (file) => file.replace(/-[\w-]{8}(?=\.\w+$)/, '');

test('pages do not download the map engine, players or converters up front', () => {
  for (const entry of ['src/main.jsx', 'src/admin.jsx', 'src/docs-admin.jsx', 'src/TourApp.jsx']) {
    const heavy = closureFiles(entry).filter((file) => /vendor-maplibre|geoman|heic2any|player|hls|dash/i.test(nameOf(file)));
    assert.deepEqual(heavy, [], `${entry} starts without ${heavy}`);
  }
  assert.equal(files.some((file) => /player|hls|dash\.all|mux/i.test(nameOf(file))), false);
});

test('built files find each other wherever the plugin is installed', () => {
  for (const file of files.filter((name) => /\.(js|css)$/.test(name))) {
    assert.doesNotMatch(read(file), /wp-content\/plugins/, `${file} has a fixed plugin address`);
  }
});

test('no script adds the app stylesheet to the page around a shortcode', () => {
  const stylesheet = manifest['src/style.css'].file;
  const scripts = files.filter((file) => file.endsWith('.js') && file !== 'sw.js');
  assert.deepEqual(scripts.filter((file) => read(file).includes(stylesheet)), []);
});

test('borders and shadows have their defaults inside a shadow root', () => {
  // Browsers ignore @property there, so the plain declarations must always apply.
  const css = read(manifest['src/style.css'].file);
  const defaults = css.match(/@layer properties\s*\{([\s\S]*?)--tw-border-style:\s*solid/);
  assert.ok(defaults, 'the stylesheet sets a default border style');
  assert.doesNotMatch(defaults[1], /@supports/);
});

const builtPage = (assetsUrl) => ({
  script: assetsUrl + manifest['src/main.jsx'].file,
  style: assetsUrl + manifest['src/style.css'].file,
});

/** Runs the built worker as WordPress serves it and installs it against a pretend site. */
async function installWorker(assetsUrl, siteUrl) {
  const listeners = {};
  const stores = new Map();
  const requested = [];
  const site = { answer: null };
  const key = (request) => (typeof request === 'string' ? request : request.url);
  const openCache = (name) => {
    if (!stores.has(name)) stores.set(name, new Map());
    const store = stores.get(name);
    return {
      match: async (request) => store.get(key(request)),
      put: async (request, response) => { store.set(key(request), response); },
      keys: async () => [...store.keys()].map((url) => new Request(url)),
      delete: async (request) => store.delete(key(request)),
    };
  };
  const scope = {
    URL, Request, Response, Headers, Promise, console, clearTimeout, location: new URL(`${siteUrl}?ct_pwa_file=sw`),
    // Waiting for a slow site takes seconds. Here it takes none.
    setTimeout: (callback, delay) => setTimeout(callback, Math.min(delay, 20)),
    registration: { scope: `${siteUrl}tour/` },
    addEventListener: (type, listener) => { (listeners[type] ||= []).push(listener); },
    caches: {
      open: async (name) => openCache(name),
      keys: async () => [...stores.keys()],
      delete: async (name) => stores.delete(name),
      match: async (request) => [...stores.values()].map((store) => store.get(key(request))).find(Boolean)?.clone(),
    },
    fetch: async (request) => {
      const url = key(request);
      requested.push(url);
      if (site.answer) return site.answer(url);
      const file = url.startsWith(assetsUrl) ? url.slice(assetsUrl.length).split('?')[0] : null;
      return file && files.includes(file)
        ? new Response(read(file), { status: 200 })
        : new Response('Not found', { status: 404 });
    },
    clients: { claim: async () => {} },
  };
  scope.self = scope;
  scope.globalThis = scope;
  scope.ExtendableEvent = class {};
  scope.FetchEvent = class extends scope.ExtendableEvent {};
  const context = vm.createContext(scope);
  vm.runInContext(`self.COMMUNITY_TOUR_ASSETS = ${JSON.stringify(assetsUrl)};\nself.COMMUNITY_TOUR_PAGE = ${JSON.stringify(builtPage(assetsUrl))};\n${read('sw.js')}`, context);

  const run = async (type) => {
    const waiting = [];
    const event = Object.assign(new scope.ExtendableEvent(), { type, waitUntil: (promise) => waiting.push(promise) });
    listeners[type].forEach((listener) => listener(event));
    // A listener may add work while an earlier promise is settling.
    for (let index = 0; index < waiting.length; index += 1) await waiting[index];
  };
  /** What the page gets for a request, or undefined where the worker stays out of it. */
  const ask = async (url, { destination = '', mode = 'cors' } = {}) => {
    const request = Object.defineProperties(new Request(url), { destination: { value: destination }, mode: { value: mode } });
    let answer;
    const waiting = [];
    const event = Object.assign(new scope.FetchEvent(), { type: 'fetch', request, waitUntil: (promise) => waiting.push(promise), respondWith: (promise) => { answer = promise; } });
    listeners.fetch.forEach((listener) => listener(event));
    const response = await answer;
    await Promise.all(waiting);
    return response;
  };
  return { ask, run, requested, site, stores };
}

for (const [name, siteUrl, plugins] of [
  ['at the root of a domain', 'https://example.test/', 'wp-content/plugins/community-tour/'],
  ['in a subdirectory with a renamed plugin folder', 'https://example.test/blog/', 'wp-content/plugins/tours-renamed/'],
]) {
  test(`the service worker installs for a site ${name}`, async () => {
    const assetsUrl = `${siteUrl}${plugins}assets/`;
    const worker = await installWorker(assetsUrl, siteUrl);
    worker.stores.set('community-tour-api-cache', new Map());
    worker.stores.set('another-plugin', new Map());

    await worker.run('install');
    assert.ok(worker.requested.length > 20);
    assert.deepEqual(worker.requested.filter((url) => !url.startsWith(assetsUrl)), []);
    for (const file of closureFiles('src/main.jsx')) {
      assert.ok(worker.requested.some((url) => url.startsWith(assetsUrl + file)), `${file} is available offline`);
    }

    await worker.run('activate');
    assert.equal(worker.stores.has('community-tour-api-cache'), false, 'old private responses are removed');
    assert.equal(worker.stores.has('another-plugin'), true, 'other caches are left alone');
  });
}

const SITE = 'https://example.test/';
const ASSETS = `${SITE}wp-content/plugins/community-tour/assets/`;
const TOUR = `${SITE}tour/spring/`;
const PHOTO = `${SITE}wp-json/community-tour/v1/media/3/derivative/`;
const offline = () => { throw new TypeError('Failed to fetch'); };
const navigate = (worker, url) => worker.ask(url, { mode: 'navigate', destination: 'document' });

async function installWithSavedTour() {
  const worker = await installWorker(ASSETS, SITE);
  await worker.run('install');
  worker.stores.set('community-tour-saved-7', new Map([
    [`${TOUR}?ct_saved_page=1`, Response.json({ language: 'en-GB', title: 'Spring <tour>', tourId: '7', settings: { apiUrl: `${SITE}wp-json/community-tour/v1/`, userName: '</script><b>Kim' } })],
    [`${SITE}?ct_saved_photo=3`, new Response('saved photo', { headers: { 'X-Photo-Edition': 'card:a' } })],
    [`${SITE}tour/?ct_saved_file=${encodeURIComponent(`${SITE}uploads/list.pdf`)}`, new Response('saved file')],
  ]));
  worker.requested.length = 0;
  return worker;
}

test('a saved tour opens without a connection, with files that the worker keeps', async () => {
  const worker = await installWithSavedTour();
  worker.site.answer = offline;
  const html = await (await navigate(worker, `${TOUR}?token=abc&stop=2`)).text();
  const { script, style } = builtPage(ASSETS);
  assert.ok(html.includes(`<script type="module" src="${script}">`) && html.includes(`<link rel="stylesheet" href="${style}">`));
  assert.ok(html.includes('data-tour-id="7"') && html.includes('"isSavedCopy":true'));
  assert.ok(html.includes('<title>Spring &#60;tour&#62;</title>'));
  assert.equal(html.includes('</script><b>'), false, 'a name cannot end the script');
  const kept = [...worker.stores.values()].flatMap((store) => [...store.keys()]);
  for (const file of [script, style]) assert.ok(kept.some((url) => url.startsWith(file)), `${file} is kept`);
});

test('the saved tour steps in only when the site cannot answer', async () => {
  const worker = await installWithSavedTour();
  for (const status of [200, 403, 404]) {
    worker.site.answer = () => new Response('from the site', { status });
    assert.equal(await (await navigate(worker, TOUR)).text(), 'from the site', `status ${status}`);
  }
  for (const answer of [() => new Response('', { status: 429 }), () => new Response('', { status: 502 }), () => new Promise(() => {})]) {
    worker.site.answer = answer;
    assert.match(await (await navigate(worker, TOUR)).text(), /isSavedCopy/);
  }
  worker.site.answer = offline;
  await assert.rejects(async () => navigate(worker, `${SITE}tour/another/`), /Failed to fetch/);
});

test('the copy of a deleted tour goes, and a page that is missing for another reason leaves it', async () => {
  for (const [code, status, stays] of [['forbidden', 403, true], ['rest_no_route', 404, true], ['not_found', 404, false]]) {
    const worker = await installWithSavedTour();
    worker.site.answer = (url) => (url === `${SITE}wp-json/community-tour/v1/tours/7`
      ? Response.json({ code }, { status })
      : new Response('no such page', { status: 404 }));
    assert.equal(await (await navigate(worker, TOUR)).text(), 'no such page');
    assert.equal(worker.stores.has('community-tour-saved-7'), stays, code);
  }
});

test('a saved photo spares a download, and stands in for its other sizes', async () => {
  const worker = await installWithSavedTour();
  const show = async (url) => (await worker.ask(url, { destination: 'image' })).text();
  worker.site.answer = () => new Response('from the site');
  assert.equal(await show(`${PHOTO}card?v=a&ct_media_sig=new`), 'saved photo');
  assert.deepEqual(worker.requested, []);
  assert.equal(await show(`${PHOTO}card?v=turned`), 'from the site');
  assert.equal(await show(`${PHOTO}hero?v=a`), 'from the site');
  worker.site.answer = offline;
  assert.equal(await show(`${PHOTO}hero?v=a`), 'saved photo');
  await assert.rejects(show(`${PHOTO.replace('/3/', '/4/')}card?v=a`));
});

test('a saved document opens, and its address leads nowhere but to the site', async () => {
  const worker = await installWithSavedTour();
  const open = (url) => navigate(worker, `${SITE}tour/?ct_saved_file=${encodeURIComponent(url)}`);
  worker.site.answer = offline;
  assert.equal(await (await open(`${SITE}uploads/list.pdf`)).text(), 'saved file');
  assert.equal((await open(`${SITE}uploads/other.pdf`)).headers.get('Location'), `${SITE}uploads/other.pdf`);
  worker.site.answer = () => new Response('the page of the site');
  assert.equal(await (await open('https://elsewhere.test/')).text(), 'the page of the site');
});
