import assert from 'node:assert/strict';
import test from 'node:test';

import { getAppleLink, getCalendarAddress, getCalendarOffer, getGoogleLink, readDevice } from '../src/features/calendar/calendar.js';

const now = new Date('2027-09-14T20:00:00Z');
const day = (date, ...times) => ({ actual_date: date, stops: times.map((start_time) => ({ start_time })) });
const offer = (itinerary, more = {}) => getCalendarOffer({ canEdit: false, itinerary, savedAt: null, tourDetails: { timezone: 'Europe/Oslo' }, ...more }, now);

test('a calendar that updates itself is offered until the last day is over', () => {
  assert.equal(offer([day('2027-09-13'), day('2027-09-14', '09:00')]), 'ready');
  assert.equal(offer([day('2027-09-13', '09:00')]), '', 'a finished tour has nothing to update');
  assert.equal(offer([day('2027-09-14')], { tourDetails: { timezone: 'Asia/Tokyo' } }), '', 'in Tokyo it is tomorrow already');
  assert.equal(offer([day(''), day('0000-00-00', '09:00'), {}]), '', 'a calendar needs dates');
  assert.equal(offer([]), '');
  assert.equal(offer([day('2027-09-14')], { savedAt: '2027-09-01T00:00:00Z' }), '', 'not from the copy on this device');
});

test('times need the time zone of the tour, and only organisers are told so', () => {
  const tourDetails = { timezone: 'UTC' };
  const timed = [day('2027-09-15', '', '09:00')];
  assert.equal(offer(timed, { tourDetails }), '');
  assert.equal(offer(timed, { canEdit: true, tourDetails }), 'needs-time-zone');
  assert.equal(offer(timed, { canEdit: true }), 'ready');
  assert.equal(offer([day('2027-09-15', '', 'morning')], { tourDetails }), 'ready', 'whole days are the same everywhere');
  assert.equal(offer([day('', '09:00'), day('2027-09-15')], { tourDetails }), 'ready', 'a day without a date is not in the calendar');
});

test('every calendar gets the address in the form it understands', () => {
  const address = getCalendarAddress('https://example.test/', 16, 'aB3');
  assert.equal(address, 'https://example.test/?ct_calendar=16-aB3.ics');
  assert.equal(getCalendarAddress('https://example.test/', 14), 'https://example.test/?ct_calendar=14.ics');
  assert.equal(getAppleLink(address), 'webcal://example.test/?ct_calendar=16-aB3.ics');
  const google = new URL(getGoogleLink(address));
  assert.equal(google.host, 'calendar.google.com');
  assert.equal(google.searchParams.get('cid'), 'webcal://example.test/?ct_calendar=16-aB3.ics');
});

test('each device is offered what works there', () => {
  const devices = {
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15': [true, false, true],
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15': [true, false, false],
    'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36': [false, true, true],
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36': [false, false, false],
  };
  for (const [userAgent, expected] of Object.entries(devices)) {
    const { hasAppleCalendar, isAndroid, isPhone } = readDevice(userAgent);
    assert.deepEqual([hasAppleCalendar, isAndroid, isPhone], expected, userAgent);
  }
});
