import assert from 'node:assert/strict';
import test from 'node:test';

import { isNavigationKey } from '../src/utils/keyboard.js';
import { buildNavigationSearch, parseNavigationSearch } from '../src/utils/navigationState.js';

/** Enough of a browser: going back takes a moment, and popstate runs capture listeners first. */
const createBrowser = (search = '') => {
  const listeners = { true: [], false: [] };
  const entries = [{ state: null, search }];
  let index = 0;
  const location = {
    pathname: '/tour/japan/',
    hash: '',
    get search() { return entries[index].search; },
    get href() { return `https://example.test/tour/japan/${entries[index].search}`; },
  };
  const readSearch = (address) => new URL(address, 'https://example.test').search;
  const history = {
    get state() { return entries[index].state; },
    pushState(state, _title, address) {
      entries.splice(index + 1);
      entries.push({ state, search: readSearch(address) });
      index += 1;
    },
    replaceState(state, _title, address) {
      entries[index] = { state, search: readSearch(address) };
    },
    go(steps) {
      setTimeout(() => {
        index = Math.max(0, Math.min(entries.length - 1, index + steps));
        let stopped = false;
        const event = { stopImmediatePropagation: () => { stopped = true; } };
        [...listeners.true, ...listeners.false].forEach((listener) => { if (!stopped) listener(event); });
      }, 1);
    },
  };
  return {
    entries,
    get index() { return index; },
    back: () => history.go(-1),
    window: {
      history,
      location,
      addEventListener: (type, listener, capture = false) => type === 'popstate' && listeners[Boolean(capture)].push(listener),
      removeEventListener: () => {},
    },
  };
};

const settle = () => new Promise((resolve) => { setTimeout(resolve, 30); });

let copies = 0;
const openTour = async (search = '') => {
  const browser = createBrowser(search);
  globalThis.window = browser.window;
  copies += 1;
  const layers = await import(`../src/utils/historyLayers.js?copy=${copies}`);
  const view = { activeStep: 7, fullscreenStopId: null, fullscreenTour: false, tourFullscreenTab: 'overview', activeGlobalStoryId: null };
  layers.connectView({
    getSearch: (current) => buildNavigationSearch(current, view),
    show: (reached) => {
      const target = parseNavigationSearch(reached);
      Object.assign(view, {
        fullscreenStopId: target.stop,
        fullscreenTour: Boolean(target.story || target.view === 'tour'),
        activeGlobalStoryId: target.story,
        ...(target.story ? { tourFullscreenTab: 'stories' } : {}),
        ...(target.tab ? { tourFullscreenTab: target.tab } : {}),
      });
    },
  });
  const change = (values) => {
    Object.assign(view, values);
    layers.syncHistory();
  };
  const open = (onClose = () => layers.closeDialog(dialog)) => {
    const dialog = layers.createDialog();
    dialog.onClose = onClose;
    layers.openDialog(dialog);
    return dialog;
  };
  await settle();
  return { ...layers, browser, change, open, view };
};

test('a search result opens and stays open, and Back returns to the map', async () => {
  const tour = await openTour();
  const search = tour.open();
  await settle();

  // What picking a result does: the view opens in the same moment as the search closes.
  tour.change({ fullscreenStopId: '12' });
  tour.closeDialog(search);
  await settle();
  assert.equal(tour.view.fullscreenStopId, '12');
  assert.equal(tour.browser.window.location.search, '?stop=12');

  tour.browser.back();
  await settle();
  assert.equal(tour.view.fullscreenStopId, null);
  assert.equal(tour.browser.index, 0);
});

test('Back closes one layer at a time', async () => {
  const tour = await openTour();
  tour.change({ fullscreenStopId: '12' });
  const closed = [];
  const stories = tour.open(() => { closed.push('stories'); tour.closeDialog(stories); });
  const photo = tour.open(() => { closed.push('photo'); tour.closeDialog(photo); });
  await settle();

  tour.browser.back();
  await settle();
  assert.deepEqual(closed, ['photo']);
  assert.equal(tour.view.fullscreenStopId, '12');

  tour.browser.back();
  await settle();
  assert.deepEqual(closed, ['photo', 'stories']);
  assert.equal(tour.view.fullscreenStopId, '12');

  tour.browser.back();
  await settle();
  assert.equal(tour.view.fullscreenStopId, null);
});

test('closing a layer with its own button leaves nothing behind in the history', async () => {
  const tour = await openTour();
  const dialog = tour.open();
  await settle();
  assert.equal(tour.browser.index, 1);
  tour.closeDialog(dialog);
  await settle();
  assert.equal(tour.browser.index, 0);
  assert.equal(tour.hasOpenDialog(), false);
});

test('a dialog that stays open keeps its place, so that the next Back asks again', async () => {
  const tour = await openTour();
  let asked = 0;
  tour.open(() => { asked += 1; });
  await settle();
  tour.browser.back();
  await settle();
  tour.browser.back();
  await settle();
  assert.equal(asked, 2);
  assert.equal(tour.browser.index, 1);
});

test('the stop in focus on the map survives a dialog', async () => {
  const tour = await openTour('?step=7');
  const dialog = tour.open();
  await settle();
  tour.closeDialog(dialog);
  await settle();
  assert.equal(tour.view.activeStep, 7);
  assert.equal(tour.browser.window.location.search, '?step=7');
});

test('moving from stop to stop does not fill the history', async () => {
  const tour = await openTour();
  tour.change({ fullscreenStopId: '12' });
  tour.change({ fullscreenStopId: '13' });
  tour.change({ fullscreenStopId: '14' });
  assert.equal(tour.browser.index, 1);
  tour.browser.back();
  await settle();
  assert.equal(tour.view.fullscreenStopId, null);
});

test('the token in the address of a private tour is kept throughout', async () => {
  const tour = await openTour('?token=abc');
  tour.change({ fullscreenStopId: '12' });
  assert.equal(tour.browser.window.location.search, '?token=abc&stop=12');
});

const press = (key, target, extra = {}) => ({ key, target, composedPath: () => [target], ...extra });
const element = (selectors, extra = {}) => ({ closest: (list) => (selectors.some((one) => list.includes(one)) ? {} : null), ...extra });

test('arrow keys move between stops only when nobody is typing', () => {
  const page = element([]);
  assert.equal(isNavigationKey(press('ArrowRight', page)), true);
  assert.equal(isNavigationKey(press('a', page)), false);
  assert.equal(isNavigationKey(press('ArrowRight', element(['input']))), false);
  assert.equal(isNavigationKey(press('ArrowRight', element([], { isContentEditable: true }))), false);
  assert.equal(isNavigationKey(press('ArrowRight', page, { altKey: true })), false);
  assert.equal(isNavigationKey(press('ArrowRight', page, { defaultPrevented: true })), false);

  // From inside a shadow root the event only names the host element.
  const editor = element([], { isContentEditable: true });
  assert.equal(isNavigationKey(press('ArrowRight', page, { composedPath: () => [editor, page] })), false);
});
