import assert from 'node:assert/strict';
import test from 'node:test';

import {
  MAX_ANNOTATION_BYTES,
  MAX_PATH_CHARS,
  commit,
  createHistory,
  limitBytes,
  pathPoints,
  prepareForSave,
  preview,
  serverBytes,
  simplifyPath,
  translatePath,
  undo,
  wrapText,
} from '../src/features/annotator/annotationModel.js';

// A long, wobbly freehand stroke as the pen records it.
const stroke = (points, offset = 0) => Array.from({ length: points }, (_, i) => {
  const x = 100.123456 + i * 3.7;
  const y = 500.654321 + offset + Math.sin(i / 9) * 200 + Math.sin(i) * 0.4;
  return `${i ? 'L' : 'M'} ${x} ${y}`;
}).join(' ');

test('a long stroke is simplified below the server limit and keeps its ends', () => {
  const original = stroke(1000);
  assert.ok(original.length > MAX_PATH_CHARS);

  const saved = prepareForSave('0 0 4000 3000', [{ type: 'path', id: 'a', d: original }]);
  const points = pathPoints(saved.elements[0].d);
  assert.ok(saved.elements[0].d.length <= MAX_PATH_CHARS);
  assert.deepEqual(points[0], [100, 501]);
  assert.ok(Math.abs(points.at(-1)[0] - pathPoints(original).at(-1)[0]) <= 1);
  assert.ok(points.length > 50, 'the shape survives');
});

test('many strokes together stay within the size the server accepts', () => {
  const elements = Array.from({ length: 20 }, (_, i) => ({ type: 'path', id: `p${i}`, d: stroke(400, i * 20) }));
  const saved = prepareForSave('0 0 4000 3000', elements);
  assert.equal(saved.elements.length, 20);
  assert.ok(serverBytes(saved) <= MAX_ANNOTATION_BYTES);
});

test('a drawing that cannot fit is refused rather than dropped by the server', () => {
  const elements = Array.from({ length: 60 }, (_, i) => ({ type: 'textbox', id: `t${i}`, text: '旅'.repeat(160) }));
  assert.equal(prepareForSave('0 0 1000 1000', elements), null);
  assert.equal(prepareForSave('0 0 1000 1000', Array.from({ length: 81 }, () => ({ type: 'rect' }))), null);
});

test('a drawing within the limits is saved exactly as it was', () => {
  const elements = [{ type: 'path', id: 'a', d: 'M 1.5 2.5 L 3 4' }, { type: 'rect', id: 'b', x: 1, y: 2, w: 3, h: 4 }];
  assert.deepEqual(prepareForSave('0 0 10 10', elements).elements, elements);
});

test('curves from stored drawings are moved, not flattened', () => {
  assert.equal(translatePath('M 1 1 Q 2 2 3 3', 10, 0), 'M 11 1 Q 12 2 13 3');
  assert.equal(simplifyPath('M 1 1 Q 2 2 3 3'), 'M 1 1 Q 2 2 3 3');
});

test('undo takes back moves, deletions and clearing, one step at a time', () => {
  let history = createHistory([{ id: 'a', x: 0 }]);
  const before = history.present;
  history = preview(history, [{ id: 'a', x: 5 }]);
  history = preview(history, [{ id: 'a', x: 9 }]);
  history = commit(history, history.present, before);
  history = commit(history, []);

  history = undo(history);
  assert.deepEqual(history.present, [{ id: 'a', x: 9 }]);
  history = undo(history);
  assert.deepEqual(history.present, before);
  assert.equal(undo(history), history);
});

test('text is wrapped with its line breaks, and Japanese by its real width', () => {
  assert.deepEqual(wrapText('one\ntwo three', 20), ['one', 'two three']);
  assert.deepEqual(wrapText('京都の古い寺院です', 4), ['京都の古', 'い寺院で', 'す']);
});

test('text is cut at the server byte limit without splitting a character', () => {
  const cut = limitBytes('旅'.repeat(300), 500);
  assert.equal(cut, '旅'.repeat(166));
});
