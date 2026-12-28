import assert from 'node:assert/strict';
import test from 'node:test';

import { getPinChoices, hide, isPinned, readHidden, splitLinks } from '../src/features/announcements/announcements.js';

test('an announcement stays at the top until its time is over', () => {
  const now = Date.parse('2026-12-27T10:00:00Z');
  assert.equal(isPinned({ pinned_until: null }, now), true);
  assert.equal(isPinned({ pinned_until: '2026-12-27T10:00:01Z' }, now), true);
  assert.equal(isPinned({ pinned_until: '2026-12-27T10:00:00Z' }, now), false);
});

test('the choices end at midnight on this device, also over the turn of the year', () => {
  const choices = getPinChoices(new Date(2026, 11, 31, 22, 15));
  assert.deepEqual(choices.map(({ id, label }) => [id, label]), [
    ['tonight', 'Tonight'],
    ['tomorrow', 'Tomorrow night, 1 Jan 2027'],
    ['week', 'The end of 7 Jan 2027'],
    ['deleted', 'I delete it'],
  ]);
  assert.deepEqual(choices.map(({ until }) => until?.getTime()), [
    new Date(2026, 11, 31, 23, 59, 59).getTime(),
    new Date(2027, 0, 1, 23, 59, 59).getTime(),
    new Date(2027, 0, 7, 23, 59, 59).getTime(),
    undefined,
  ]);
});

test('web addresses become links without the punctuation around them', () => {
  const links = (text) => splitLinks(text).filter(({ isLink }) => isLink).map(({ text: url }) => url);
  assert.deepEqual(links('Meet at https://maps.test/?q=1%2C2. Not (https://a.test/b), please'), ['https://maps.test/?q=1%2C2', 'https://a.test/b']);
  assert.deepEqual(links('No javascript:alert(1), no http:// and no maps.test'), []);
  const text = 'First\nhttps://a.test/x\nlast <b>';
  assert.equal(splitLinks(text).map((part) => part.text).join(''), text);
  assert.deepEqual(splitLinks(undefined), []);
});

test('a closed announcement stays closed on this device', (t) => {
  const before = Object.getOwnPropertyDescriptor(globalThis, 'localStorage');
  t.after(() => (before ? Object.defineProperty(globalThis, 'localStorage', before) : delete globalThis.localStorage));
  const values = new Map();
  const use = (storage) => Object.defineProperty(globalThis, 'localStorage', { configurable: true, value: storage });
  use({ getItem: (key) => values.get(key) ?? null, setItem: (key, value) => values.set(key, value) });

  assert.deepEqual(readHidden(), []);
  hide(4);
  hide(7);
  assert.deepEqual(hide(4), [7, 4]);
  assert.deepEqual(readHidden(), [7, 4]);
  for (let id = 100; id < 160; id += 1) hide(id);
  assert.equal(readHidden().length, 50);
  values.set('ct_hidden_announcements', '{"not":"a list"}');
  assert.deepEqual(readHidden(), []);

  const refuse = () => { throw new Error('No storage'); };
  use({ getItem: refuse, setItem: refuse });
  assert.deepEqual(hide(9), [9]);
});
