// Runs the real DocsEditor and the hook with the site settings against a scripted server, with a
// few lines standing in for React: enough to run state and effects and to look
// at the elements a component returns.
import assert from 'node:assert/strict';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { parseDocsMarkdown, extractMediaIds, extractMediaPlaceholders } from '../src/utils/docsMarkdown.js';

const src = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../src');

const translations = `
    export const __ = (text) => text, _x = __, _n = (one, many, count) => (count === 1 ? one : many);
    export const sprintf = (text, ...values) => text.replace(/%s|%d/g, () => values.shift());
    export const withElements = __;
  `;
const stubs = {
  '../i18n': translations,
  '../../i18n': translations,
  react: `
    const h = () => globalThis.hooks;
    const same = (a, b) => a && b && a.length === b.length && a.every((value, i) => Object.is(value, b[i]));
    export const useState = (initial) => {
      const { slots } = h(); const i = h().index++;
      if (!(i in slots)) slots[i] = { value: typeof initial === 'function' ? initial() : initial };
      const slot = slots[i];
      return [slot.value, (next) => { slot.value = typeof next === 'function' ? next(slot.value) : next; }];
    };
    export const useRef = (current) => useState({ current })[0];
    export const useMemo = (make, deps) => {
      const { slots } = h(); const i = h().index++;
      if (!slots[i] || !same(slots[i].deps, deps)) slots[i] = { deps, value: make() };
      return slots[i].value;
    };
    export const useCallback = (fn, deps) => useMemo(() => fn, deps);
    export const useEffect = (effect, deps) => {
      const { slots, effects } = h(); const i = h().index++;
      if (!slots[i] || !same(slots[i].deps, deps)) { slots[i] = { deps }; effects.push(effect); }
    };
    export default { createElement: () => null };
  `,
  'react/jsx-runtime': `
    export const Fragment = 'fragment';
    export const jsx = (type, props) => ({ type, props });
    export const jsxs = jsx;
  `,
  '../../api/client': `
    export const apiGet = (...a) => globalThis.server.get(...a);
    export const apiPost = (...a) => globalThis.server.post(...a);
    export const apiPut = async () => null;
    export const apiDelete = async () => null;
    export const apiClient = async () => null;
  `,
  '../../context/ToastContext': `
    const toast = { addToast: (message) => globalThis.toasts.push(message), confirmAction: async () => true };
    export const useToast = () => toast;
  `,
};

async function load(component) {
  const result = await build({
    entryPoints: [path.join(src, 'components/admin', component)],
    bundle: true,
    write: false,
    format: 'esm',
    jsx: 'automatic',
    plugins: [{
      name: 'stubs',
      setup(builder) {
        builder.onResolve({ filter: /.*/ }, ({ path: id, kind }) => {
          if (kind === 'entry-point' || id.endsWith('docsMarkdown')) return undefined;
          return { path: id, namespace: 'stub' };
        });
        builder.onLoad({ filter: /.*/, namespace: 'stub' }, ({ path: id }) => ({
          contents: stubs[id] ?? `
            export default function Stub() { return null; }
            export const DocsMarkdownView = Stub, PeopleField = Stub, hasAnnotations = () => false,
              convertHeicToJpeg = async (file) => file, isHeicFile = () => false, IMAGE_VIDEO_ACCEPT = '';
          `,
          loader: 'js',
        }));
      },
    }],
  });
  return (await import(`data:text/javascript,${encodeURIComponent(result.outputFiles[0].text)}`)).default;
}

console.error = () => {}; // The components log the failures scripted below.

function mount(Component, props = {}) {
  globalThis.window = { addEventListener() {}, removeEventListener() {}, location: { origin: '' } };
  globalThis.toasts = [];
  const hooks = { slots: [], effects: [], index: 0 };
  const render = async () => {
    let tree;
    for (let pass = 0; pass < 3; pass += 1) {
      globalThis.hooks = hooks;
      hooks.index = 0;
      tree = Component(props);
      hooks.effects.splice(0).forEach((effect) => effect());
      await new Promise((resolve) => setImmediate(resolve));
    }
    return tree;
  };
  return render;
}

function find(node, matches) {
  if (Array.isArray(node)) return node.flatMap((child) => find(child, matches));
  if (!node?.props) return [];
  return [...(matches(node) ? [node] : []), ...find(node.props.children, matches)];
}
const text = (node) => (Array.isArray(node) ? node.map(text).join('') : node?.props ? text(node.props.children) : String(node || ''));
const button = (tree, label) => find(tree, (node) => node.type === 'button' && text(node).trim() === label)[0];
const textarea = (tree) => find(tree, (node) => node.type === 'textarea')[0];

test('a failed load offers a retry and nothing that could save', async () => {
  const DocsEditor = await load('DocsEditor.jsx');
  let fail = true;
  globalThis.server = {
    get: async () => {
      if (fail) throw new Error('Offline');
      return { markdown: '# Stored', revision: 'r1', media: [] };
    },
    post: async () => assert.fail('nothing may be saved'),
  };
  const render = mount(DocsEditor);
  let tree = await render();
  assert.equal(textarea(tree), undefined);
  assert.equal(button(tree, 'Save'), undefined);

  fail = false;
  button(tree, 'Try again').props.onClick();
  tree = await render();
  assert.equal(textarea(tree).props.value, '# Stored');
});

test('a stale save keeps the typed text and sends the loaded revision', async () => {
  const DocsEditor = await load('DocsEditor.jsx');
  const sent = [];
  globalThis.server = {
    get: async () => ({ markdown: 'old', revision: 'r1', media: [] }),
    post: async (_endpoint, body) => {
      sent.push(body);
      throw Object.assign(new Error('Someone else saved'), { status: 409 });
    },
  };
  const render = mount(DocsEditor);
  textarea(await render()).props.onChange({ target: { value: 'mine' } });
  button(await render(), 'Save').props.onClick();
  const tree = await render();
  assert.equal(sent[0].base_revision, 'r1');
  assert.equal(textarea(tree).props.value, 'mine');
  assert.ok(button(tree, 'Save mine over it'));
});

test('settings can only be changed once they have loaded, and only changes are sent', async () => {
  const useSiteSettings = await load('useSiteSettings.js');
  let fail = true;
  const sent = [];
  globalThis.server = {
    get: async (endpoint) => {
      if (fail) throw new Error('Offline');
      return endpoint === 'settings' ? { stadia_server_api_key: 'secret', tour_base_slug: 'trips', docs_heading: 'Help' } : [];
    },
    post: async (_endpoint, body) => {
      sent.push(body);
      return { success: true, tour_base_slug: body.create_directory_page ? 'tours' : body.tour_base_slug ?? 'journeys' };
    },
  };
  const render = mount(useSiteSettings);
  (await render()).load();
  let settings = await render();
  assert.deepEqual([settings.draft, settings.error], [null, 'Offline']);

  fail = false;
  settings.load();
  (await render()).change({ tour_base_slug: 'journeys' });
  (await render()).save();
  await render();
  assert.deepEqual(sent, [{ tour_base_slug: 'journeys' }]);

  (await render()).change({ tour_creators: [{ id: 7, name: 'Anna' }] });
  (await render()).save();
  await render();
  assert.deepEqual(sent[1], { tour_creators: [7] }, 'people go to the server as numbers');

  (await render()).change({ docs_heading: 'Typed' });
  (await render()).save({ create_directory_page: true });
  settings = await render();
  assert.deepEqual([settings.draft.tour_base_slug, settings.draft.docs_heading, settings.saved.docs_heading], ['tours', 'Typed', 'Help'], 'a button that saves at once keeps what was typed elsewhere');

  settings.save();
  settings.change({ docs_heading: 'Typed on' });
  settings = await render();
  assert.deepEqual([settings.draft.docs_heading, settings.saved.docs_heading], ['Typed on', 'Typed'], 'and so does the time while it is saved');

  settings.accept({ directory_page_id: 5 });
  assert.equal((await render()).draft.directory_page_id, 5, 'what was saved elsewhere arrives in the form');
});

test('placeholder ids and quoted captions are read as the server reads them', () => {
  assert.deepEqual(extractMediaIds('{{media:Intro_Map}} {{media:step-}} {{media:a--b}}'), ['intro_map', 'step', 'a-b']);
  assert.equal(extractMediaPlaceholders('{{media:a | caption="Tap | swipe" | alt="x"}}')[0].caption, 'Tap | swipe');
});

test('numbering continues, quotes join and comments stay hidden', () => {
  const { blocks } = parseDocsMarkdown('1. One\n\n{{media:a}}\n\n2. Two\n\n> a\n> b\n\n<!-- hidden\n{"x":1}\n-->');
  assert.deepEqual(blocks.map((block) => block.type), ['list', 'media', 'list', 'quote']);
  assert.equal(blocks[2].start, 2);
  assert.equal(blocks[3].text, 'a b');
});
