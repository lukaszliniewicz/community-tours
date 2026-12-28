import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import polyline from '@mapbox/polyline';

import { buildCalendarFile, buildGpxFile, hasCalendarDates } from '../src/utils/itineraryFiles.js';

const tour = { id: 7, name: 'Kyoto; temples, tea' };
const now = new Date('2026-12-27T10:00:00.000Z');
const pageUrl = 'https://example.test/tours/kyoto/';
const stop = (id, title, more = {}) => ({ id, title, coords: [35, 135], ...more });

const readCalendar = (itinerary, about = { pageUrl, tour }) => {
  const text = buildCalendarFile({ itinerary, now, ...about });
  const lines = text.replace(/\r\n /g, '').split('\r\n');
  const events = [];
  for (const line of lines) {
    if (line === 'BEGIN:VEVENT') events.push({});
    else if (events.length && line && !line.startsWith('END:')) {
      const colon = line.indexOf(':');
      events.at(-1)[line.slice(0, colon)] = line.slice(colon + 1);
    }
  }
  return { events, text };
};

test('a calendar has every dated day, and every stop with a time', () => {
  const { events, text } = readCalendar([
    {
      id: 1, day_number: 1, title: 'Arrival', actual_date: '2027-12-31',
      stops: [
        stop(11, 'Station', { start_time: '09:00', end_time: '10:30', address: 'Main St 1', desc: '<p>Bring &amp; carry;\\ all</p>' }),
        stop(12, 'Free time'),
        stop(13, 'Night walk', { start_time: '23:15', end_time: '00:45' }),
        stop(14, 'Dinner', { start_time: '19:00' }),
      ],
    },
    { id: 2, title: 'Not dated yet', actual_date: '', stops: [stop(21, 'Somewhere', { start_time: '08:00' })] },
  ]);

  assert.deepEqual(events.map(({ SUMMARY }) => SUMMARY), ['Kyoto\\; temples\\, tea\\, Day 1: Arrival', 'Station', 'Night walk', 'Dinner']);
  const [day, station, night, dinner] = events;
  assert.equal(day['DTSTART;VALUE=DATE'], '20271231');
  assert.equal(day['DTEND;VALUE=DATE'], '20280101', 'an all-day entry ends on the next day, also at new year');
  assert.equal(day.TRANSP, 'TRANSPARENT');
  assert.match(day.DESCRIPTION, /Station\\nFree time\\n/);
  // No time zone: nine o'clock is nine o'clock where the tour is.
  assert.equal(station.DTSTART, '20271231T090000');
  assert.equal(station.DTEND, '20271231T103000');
  assert.equal(station.URL, 'https://example.test/tours/kyoto/?stop=11');
  assert.equal(night.DTEND, '20280101T004500', 'after midnight is the next day');
  assert.equal('DTEND' in dinner, false, 'no end is invented');
  assert.equal(new Set(events.map(({ UID }) => UID)).size, 4);
  assert.ok(text.endsWith('END:VCALENDAR\r\n'));
});

// tests/calendar.php reads the same cases, so that the file and the calendar that updates itself stay alike.
test('with a time zone the entries are moments, as in the calendar that updates itself', () => {
  const cases = JSON.parse(readFileSync(new URL('../../wp/community-tour/tests/support/calendar-cases.json', import.meta.url), 'utf8'));
  const { events } = readCalendar(cases.itinerary, { pageUrl: cases.tour.url, tour: cases.tour });
  assert.deepEqual(events.map(({ DTSTAMP, ...event }) => event), cases.entries);

  const startIn = (timezone, date) => readCalendar(
    [{ id: 1, actual_date: date, stops: [stop(1, 'Coach', { start_time: '08:30' })] }],
    { pageUrl, tour: { ...tour, timezone } },
  ).events[1].DTSTART;
  assert.equal(startIn('Asia/Tokyo', '2027-01-01'), '20261231T233000Z', 'the day before in UTC');
  assert.equal(startIn('America/New_York', '2027-03-14'), '20270314T123000Z', 'on the morning when the clocks change');
  assert.equal(startIn('+05:30', '2027-09-14'), '20270914T030000Z');
  for (const unknown of ['UTC', '+00:00', '', undefined, 'Mars/Base']) assert.equal(startIn(unknown, '2027-09-14'), '20270914T083000', `${unknown}`);
});

test('a long description ends with three dots and never inside a character', () => {
  const describe = (desc) => readCalendar([{ id: 1, actual_date: '2027-09-14', stops: [stop(1, 'Talk', { start_time: '08:30', desc })] }]).events[1].DESCRIPTION.split('\\n')[0];
  assert.equal(describe('👣'.repeat(600)), '👣'.repeat(600));
  assert.equal(describe('👣'.repeat(601)), `${'👣'.repeat(599)}…`);
});

test('long lines are folded by bytes and never through a character', () => {
  const title = '京都の庭園と茶室を歩く午後の散策'.repeat(6);
  const { events, text } = readCalendar([{ id: 1, actual_date: '2027-09-14', stops: [stop(1, title, { start_time: '9:05' })] }]);
  for (const line of text.split('\r\n')) assert.ok(new TextEncoder().encode(line).length <= 75, line);
  assert.equal(events[1].SUMMARY, title);
  assert.equal(events[1].DTSTART, '20270914T090500');
});

test('a calendar is offered only where days have a date', () => {
  assert.equal(hasCalendarDates([{ actual_date: '' }, { date_string: 'Tuesday' }]), false);
  assert.equal(hasCalendarDates([{}, { actual_date: '2027-09-14' }]), true);
  assert.equal(hasCalendarDates([]), false);
});

test('a GPX file has the stops with a place, and the lines of the route', () => {
  const text = buildGpxFile({
    now,
    tour: {
      ...tour,
      parsed_route_legs: {
        '1-2': { mode: 'google_drive', geometry: polyline.encode([[35, 135], [35.5, 135.5]], 5) },
        '2-3': { mode: 'custom_draw', geometry: { type: 'MultiLineString', coordinates: [[[135, 35], [136, 36]], [[1, 2]]] } },
        '3-4': { mode: 'google_transit', geometry: '' },
        '4-5': { mode: '' },
      },
    },
    stops: [
      stop(1, 'Tea <&> "house"', { marker_label: '1.1', address: 'Gion\u0007' }),
      stop(2, 'No place', { coords: [0, 0] }),
      stop(3, 'Nothing', { coords: null }),
      stop(4, 'Text place', { coords: ['34.5', '-120.25'] }),
    ],
  });
  assert.deepEqual([...text.matchAll(/<wpt lat="([^"]+)" lon="([^"]+)">/g)].map(([, lat, lon]) => [lat, lon]), [['35', '135'], ['34.5', '-120.25']]);
  assert.ok(text.includes('<name>1.1 Tea &#60;&#38;&#62; &#34;house&#34;</name>'));
  assert.equal(text.includes('\u0007'), false);
  assert.deepEqual([...text.matchAll(/<trkseg>(.*?)<\/trkseg>/g)].map(([, points]) => points), [
    '<trkpt lat="35" lon="135"/><trkpt lat="35.5" lon="135.5"/>',
    '<trkpt lat="35" lon="135"/><trkpt lat="36" lon="136"/>',
  ]);
  assert.equal(buildGpxFile({ now, stops: [], tour }).includes('<trk>'), false);
});
