import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import test from 'node:test';

import { getStopFilterOptions } from '../src/components/app/appViewModel.js';
import { formatCaptureLabel, listBuckets } from '../src/components/batch-upload/batchUploadModel.js';
import { describePlacement } from '../src/features/stories/storyLocation.js';
import { getLoginUrl, getLogoutUrl } from '../src/utils/accountLinks.js';
import { formatDate, formatDateTime } from '../src/utils/dayDate.js';
import { getDocsTracks } from '../src/utils/docsMarkdown.js';
import { getStopTextClass } from '../src/utils/stopColor.js';

test('every date reads the same, whatever the language of the browser', () => {
  assert.equal(formatDate('2026-12-24'), '24 Dec 2026');
  assert.equal(formatDate(new Date(2027, 8, 1, 23, 30)), '1 Sept 2027');
  assert.equal(formatDate('in spring'), 'in spring');
  assert.equal(formatDate(''), '');
  assert.equal(formatDateTime(new Date(2026, 11, 24, 9, 5)), '24 Dec 2026, 09:05');
});

test('logging in and out comes back to the stop that was open', () => {
  const here = 'https://example.test/tour/spring/?stop=4&view=stop';
  globalThis.window = {
    location: new URL(here),
    communityTourData: {
      loginUrl: 'https://example.test/login/?lang=en',
      logoutUrl: 'https://example.test/wp-login.php?action=logout&_wpnonce=abc',
    },
  };
  try {
    const login = new URL(getLoginUrl());
    assert.equal(login.pathname, '/login/');
    assert.equal(login.searchParams.get('lang'), 'en');
    assert.equal(login.searchParams.get('redirect_to'), here);
    const logout = new URL(getLogoutUrl());
    assert.equal(logout.searchParams.get('_wpnonce'), 'abc');
    assert.equal(logout.searchParams.get('redirect_to'), here);

    window.communityTourData = { homeUrl: 'https://example.test/blog/' };
    assert.equal(new URL(getLoginUrl()).pathname, '/blog/wp-login.php');
    assert.equal(getLogoutUrl(), '', 'a page that names no way out offers none');
  } finally {
    delete globalThis.window;
  }
});

test('the filter offers every kind of stop under the name the organiser gave it', () => {
  const options = getStopFilterOptions({ stop_type_labels: { meal: 'Eating together' } });
  assert.deepEqual(options.slice(0, 2).map((option) => option.label), ['All stops', 'Highlights']);
  assert.equal(options.find((option) => option.id === 'meal').label, 'Eating together');
  assert.equal(options.find((option) => option.id === 'accommodation').label, 'Accommodation');
});

test('the story form says where the story will go', () => {
  const allStops = [{ id: 7, marker_label: '2.1', title: 'Gorge' }, { id: 8, title: 'Inn' }];
  const says = (placement, auto = { type: 'tour' }, hasPhotos = true) => describePlacement({ allStops, auto, hasPhotos, placement });
  assert.equal(says({ mode: 'auto' }, undefined, false), 'Where the photos were taken');
  assert.equal(says({ mode: 'auto' }), 'The whole tour');
  assert.equal(says({ mode: 'auto' }, { type: 'stop', stop: allStops[0] }), 'Stop 2.1: Gorge');
  assert.equal(says({ mode: 'auto' }, { type: 'map' }), 'Where the photo was taken');
  assert.equal(says({ mode: 'tour' }, { type: 'stop', stop: allStops[0] }), 'The whole tour');
  assert.equal(says({ mode: 'stop', stopId: '8' }), 'Inn');
  assert.equal(says({ mode: 'stop', stopId: '99' }), 'Choose a place');
  assert.equal(says({ mode: 'map', point: { lat: 1, lng: 2, name: 'Old mill' } }), 'Old mill');
});

test('a batch lists what needs a place first, then the stops as the tour visits them', () => {
  const buckets = { unassigned: { files: ['x'] }, custom: { files: [] }, stops: { 2: { files: ['b'] }, 10: { files: ['a'] } } };
  assert.deepEqual(listBuckets(buckets, [{ id: 10 }, { id: 2 }, { id: 5 }]), [
    { key: 'unassigned', files: ['x'] },
    { key: 'custom', files: [] },
    { key: '10', files: ['a'] },
    { key: '2', files: ['b'] },
    { key: '5', files: [] },
  ]);
});

test('a photo from another year shows the year, because its clock is probably wrong', () => {
  const thisYear = `${new Date().getFullYear()}-06-03`;
  assert.equal(formatCaptureLabel({ capturedDate: thisYear, capturedMinutes: 545 }, { short: true }), '3 Jun, 09:05');
  assert.equal(formatCaptureLabel({ capturedDate: '2009-01-01', capturedMinutes: 0 }, { short: true }), '1 Jan 2009');
  assert.equal(formatCaptureLabel({ capturedDate: '2009-01-01', capturedMinutes: 0 }), '1 Jan 2009, 00:00');
  assert.equal(formatCaptureLabel({}, { short: true }), '');
});

test('the help page offers a tab for organisers only when there is text for them', () => {
  const travellers = { markdown: '# For travellers and visitors\n\nOpen a tour.' };
  assert.deepEqual(getDocsTracks([travellers]), ['viewer']);
  assert.deepEqual(getDocsTracks([travellers, { markdown: '# For organisers\n\nCreate a tour.' }]), ['viewer', 'creator']);
  assert.deepEqual(getDocsTracks([{ markdown: '# Viewer / Participant\n\nA\n\n# Creator / Admin\n\nB' }]), ['viewer', 'creator']);
  assert.deepEqual(getDocsTracks([{ markdown: '# Welcome\n\nHello.' }]), []);
  assert.deepEqual(getDocsTracks([{ markdown: '# Contact the organisers\n\nA phone number.' }]), []);
});

test('the number of a stop can be read on every day colour', () => {
  assert.equal(getStopTextClass('bg-indigo-600'), 'text-white');
  ['amber', 'emerald', 'lime', 'sky'].forEach((colour) => {
    assert.equal(getStopTextClass(`bg-${colour}-500`), 'text-slate-900', colour);
  });
});

// Screens for administrators at a desk, which nobody opens on a tour.
const OFFICE_SCREENS = ['admin.jsx', 'components/admin/AdminDashboard.jsx', 'components/admin/TourManager.jsx'];

test('no text is smaller than 13 px', () => {
  const src = new URL('../src/', import.meta.url);
  const files = readdirSync(src, { recursive: true })
    .map((name) => name.replaceAll('\\', '/'))
    .filter((name) => name.endsWith('.jsx') && !OFFICE_SCREENS.includes(name));
  assert.ok(files.length > 80, 'the screens were found');

  const small = files.flatMap((name) => (
    [...readFileSync(new URL(name, src), 'utf8').matchAll(/text-\[(\d+(?:\.\d+)?)(px|rem)\]/g)]
      .filter(([, size, unit]) => Number(size) * (unit === 'rem' ? 16 : 1) < 13)
      .map(([found]) => `${name}: ${found}`)
  ));
  assert.deepEqual(small, []);
  assert.match(readFileSync(new URL('style.css', src), 'utf8'), /--text-xs:\s*(?:13px|0\.8125rem)/);
});

test('an embedded tour lies above the page around it', () => {
  const css = readFileSync(new URL('../src/style.css', import.meta.url), 'utf8');
  assert.match(css, /:host\(#community-tour-root\) \{\s*z-index: 1000;\s*\}/);
});
