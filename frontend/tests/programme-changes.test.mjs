import assert from 'node:assert/strict';
import test from 'node:test';

import { getProgrammeChanges, writeAnnouncement } from '../src/features/announcements/programmeChanges.js';

const stop = (id, title, start = '', end = '', words = '') => ({ id, title, start_time: start, end_time: end, time_string: words });
const day = (id, date, stops = [], label = '', title = '') => ({ id, title, actual_date: date, date_string: label, stops });
const tour = () => [
  day(1, '2027-09-14', [stop(10, 'Coach to Assisi', '09:00'), stop(11, 'Lunch', '', '', '12:00 - 13:00'), stop(12, 'Hotel')], '', 'Assisi'),
  day(2, '2027-09-15', [stop(20, 'Museum', '10:00', '11:30')], '', 'Perugia'),
];
const compare = (after, before = tour(), now = { today: '2027-09-14', year: '2027' }) => getProgrammeChanges(before, after, now);

test('another time is told with the old one beside it', () => {
  const after = tour();
  after[0].stops[0].start_time = '08:30';
  after[0].stops[1].time_string = '12:30 - 13:30';
  after[1].stops[0].end_time = '12:00';
  assert.deepEqual(compare(after), [
    'Coach to Assisi, 14 Sept: 08:30, not 09:00.',
    'Lunch, 14 Sept: 12:30 to 13:30, not 12:00 to 13:00.',
    'Museum, 15 Sept: until 12:00, not 11:30.',
  ]);
});

const time = (from, to) => compare([day(1, '2027-09-14', [stop(1, 'Boat', ...to)])], [day(1, '2027-09-14', [stop(1, 'Boat', ...from)])])
  .map((change) => change.replace(/^Boat, 14 Sept: |\.$/g, '')).join();

test('only the part of a time that moved is told', () => {
  assert.equal(time(['10:15', '14:00'], ['10:45', '14:00']), '10:45, not 10:15');
  assert.equal(time(['10:15', '14:00'], ['10:45', '']), '10:45, not 10:15 to 14:00');
  assert.equal(time(['10:15', '14:00'], ['10:15', '15:00']), 'until 15:00, not 14:00');
  assert.equal(time(['16:30', '16:30'], ['17:00', '17:00']), '17:00, not 16:30');
  assert.equal(time(['9:00'], ['09:00:00']), '');
  // An end that is only now known, or left open, sends nobody to the wrong place.
  assert.equal(time(['10:00'], ['10:00', '11:00']), '');
  assert.equal(time(['10:00', '11:00'], ['10:00']), '');
  assert.equal(time(['16:30', '16:30'], ['16:30', '18:00']), '');
});

test('an end on its own reads like a start in the itinerary', () => {
  assert.equal(time(['', '10:00'], ['', '10:30']), '10:30, not 10:00');
  assert.equal(time(['', '11:00'], ['10:00', '11:00']), '10:00 to 11:00, not 11:00');
  assert.equal(time(['', '11:00'], ['11:00']), '');
});

test('a time in words is quoted as the organiser wrote it', () => {
  const words = (from, to) => time(['', '', from], ['', '', to]);
  assert.equal(words('2:00 - 3:30 pm', '2:30 - 4:00 pm'), '2:30 - 4:00 pm, not 2:00 - 3:30 pm');
  assert.equal(words('9 am', '9 pm'), '9 pm, not 9 am');
  assert.equal(words('9-10am', '9-11am'), '9-11am, not 9-10am');
  assert.equal(words('14.00', '15.00'), '15.00, not 14.00');
  assert.equal(words('Approx. 16:16', 'Approx. 16:40'), 'Approx. 16:40, not Approx. 16:16');
  assert.equal(words('Morning', 'Afternoon'), 'Afternoon, not Morning');
  assert.equal(words('9 in the morning', '9 in the evening'), '9 in the evening, not 9 in the morning');
  assert.equal(words('14:00 – 15:00', '14:00-15:00'), '');
  assert.equal(time(['', '', 'Morning'], ['14:00']), '14:00, not Morning');
  assert.equal(time(['09:00', '', 'meet at 08:45'], ['09:00', '11:00', 'meet at 08:15']), '09:00 - 11:00 (meet at 08:15), not 09:00 (meet at 08:45)');
  assert.equal(time(['09:00', '', 'meet at 08:45'], ['09:30', '', 'meet at 08:45']), '09:30, not 09:00');
  assert.equal(time(['09:00', '', 'by the gate'], ['09:00', '', 'by the big gate']), '');
  // The same time, moved from the words into the fields
  assert.equal(time(['', '', '2:00 - 3:30 pm'], ['14:00', '15:30']), '');
  assert.equal(time(['', '', '9:00 AM'], ['09:00']), '');
  assert.equal(time(['', '', '10-11am'], ['10:00', '12:00']), '10:00 to 12:00, not 10-11am');
  // The words of many stops repeat the two fields.
  assert.equal(time(['11:30', '13:40', '11:30 - 13:40'], ['11:50', '14:00', '11:50 - 14:00']), '11:50 to 14:00, not 11:30 to 13:40');
  assert.equal(time(['11:00', '', '11:00'], ['11:20', '', '11:20']), '11:20, not 11:00');
});

test('the same time written in another way is no change', () => {
  const after = tour();
  Object.assign(after[0].stops[1], { start_time: '12:00', end_time: '13:00', time_string: 'in the garden' });
  after[1].stops[0].title = 'National museum';
  after[1].stops[0].desc = 'New words';
  assert.deepEqual(compare(after), []);
  assert.deepEqual(compare(tour()), []);
});

test('a first time and a new stop are planning, a time that is gone is not', () => {
  const after = tour();
  after[0].stops[2].start_time = '18:00';
  after[1].stops.push(stop('new_1', 'Boat', '19:00'));
  assert.deepEqual(compare(after), []);
  after[0].stops[1].time_string = '';
  assert.deepEqual(compare(after), ['Lunch, 14 Sept: time still open, not 12:00 to 13:00.']);
  after[0].stops[1].time_string = 'Around noon';
  assert.deepEqual(compare(after), ['Lunch, 14 Sept: Around noon, not 12:00 to 13:00.']);
});

test('a stop on another day, and a day with another date', () => {
  const after = tour();
  after[1].stops.push(after[0].stops.shift());
  assert.deepEqual(compare(after), ['Coach to Assisi: 15 Sept, 09:00 instead of 14 Sept, 09:00.']);

  const moved = tour();
  moved[1].actual_date = '2027-09-16';
  assert.deepEqual(compare(moved), ['Perugia: 16 Sept, not 15 Sept.']);
  const dated = tour();
  dated[1].actual_date = '';
  assert.deepEqual(compare(tour(), dated), []);
});

test('the date counts, not the words shown instead of it', () => {
  const only = (...args) => [day(1, ...args)];
  const change = (from, to) => compare(only(...to), only(...from), { today: '2027-04-01', year: '2027' }).join();
  assert.equal(change(['2027-09-18', [], 'Saturday morning', 'Assisi'], ['2027-09-25', [], 'Saturday morning', 'Assisi']), 'Assisi: 25 Sept, not 18 Sept.');
  assert.equal(change(['2027-09-18', [], 'Sept 18', 'Assisi'], ['2027-09-18', [], 'Saturday, 18 Sept', 'Assisi']), '');
  assert.equal(change(['', [], 'Saturday, September 18, 2027', 'Assisi'], ['2027-09-18', [], '', 'Assisi']), '');
  assert.equal(change(['', [], 'Saturday, September 18, 2027', 'Assisi'], ['2027-09-19', [], '', 'Assisi']), 'Assisi: 19 Sept, not 18 Sept.');
  assert.equal(change(['', [], 'Saturday morning', 'Assisi'], ['', [], 'Sunday morning', 'Assisi']), 'Assisi: Sunday morning, not Saturday morning.');
  // Without a title and without a year
  assert.equal(change(['2027-09-14', []], ['2027-09-16', []]), 'Day 1: 16 Sept, not 14 Sept.');
  assert.equal(change(['', [], 'May 11', 'Assisi'], ['', [], 'Tue, 11th May', 'Assisi']), '');
  assert.equal(change(['', [], 'May 11', 'Assisi'], ['2027-05-12', [], '', 'Assisi']), 'Assisi: 12 May, not 11 May.');
  assert.equal(change(['', [], 'May 11', 'Assisi'], ['', [], 'Wednesday, May 12, 2027', 'Assisi']), 'Assisi: 12 May, not 11 May.');
  assert.equal(change(['2027-09-18', [], 'Sept 18', 'Assisi'], ['2027-09-18', [], 'Sept 19', 'Assisi']), 'Assisi: 19 Sept, not 18 Sept.');
  assert.equal(change(['2027-09-18', [], 'Sept 18', 'Assisi'], ['2027-09-19', [], 'Sept 18', 'Assisi']), 'Assisi: 19 Sept, not 18 Sept.');
  assert.equal(change(['', [], 'Maybe on day 2', 'Assisi'], ['', [], 'Surely on day 2', 'Assisi']), 'Assisi: Surely on day 2, not Maybe on day 2.');
  assert.equal(change(['2027-09-18', [], '', 'Assisi'], ['2028-09-18', [], '', 'Assisi']), 'Assisi: 18 Sept 2028, not 18 Sept 2027.');
});

test('a stop that was put into another day with the same date has not moved', () => {
  const after = tour();
  after[0] = day('new_1', '2027-09-14', after[0].stops, '', 'Assisi again');
  assert.deepEqual(compare(after), []);
  after[0].stops[0].start_time = '08:30';
  assert.deepEqual(compare(after), ['Coach to Assisi, 14 Sept: 08:30, not 09:00.']);
});

test('a stop that was deleted and made again is not cancelled', () => {
  const after = tour();
  after[1].stops = [];
  after[0].stops.push(stop('new_1', 'museum ', '10:00', '11:30'));
  assert.deepEqual(compare(after), ['museum: 14 Sept, 10:00 to 11:30 instead of 15 Sept, 10:00 to 11:30.']);
  after[0].stops.pop();
  after[1].stops = [stop('new_2', 'Museum', '10:00', '11:30')];
  assert.deepEqual(compare(after), []);

  // The one on the same day is the same one, whichever comes first.
  const twice = () => [day(1, '2027-09-14', [stop(1, 'Lunch', '12:00')]), day(2, '2027-09-15', [stop(2, 'Lunch', '12:00')])];
  const once = twice();
  once[0].stops = [];
  once[1].stops = [stop('new_3', 'Lunch', '12:30')];
  assert.deepEqual(compare(once, twice()), ['Lunch, 14 Sept, 12:00: cancelled.', 'Lunch, 15 Sept: 12:30, not 12:00.']);
});

const at = (address, detail, title = 'Boat', ...time) => ({ ...stop(1, title, ...time), location: address, custom_data: detail ? { location_detail: detail } : [] });
const place = (from, to) => compare([day(1, '2027-09-14', [at(...to)])], [day(1, '2027-09-14', [at(...from)])]).map((change) => change.replace(/^Boat, 14 Sept\. New place: |\.$/g, '')).join();

test('another address or meeting point is told, the new one in full and the old one briefly', () => {
  assert.equal(place(['Torget 5, 5014 Bergen, Norway'], ['Strandkaien 3, 5014 Bergen, Norway']), 'Strandkaien 3, 5014 Bergen, Norway instead of Torget 5');
  assert.equal(place(['Torget 5, Bergen'], ['Torget 5, Oslo']), 'Torget 5, Oslo instead of Torget 5, Bergen');
  assert.equal(place(['Hotel Norge - Wybrzeże 31/33, Warszawa'], ['Hotel Metropol - Marszałkowska 99A, Warszawa']), 'Hotel Metropol - Marszałkowska 99A, Warszawa instead of Hotel Norge');
  assert.equal(place(['Park Hotel - Torget 5, Bergen'], ['Park Hotel - Strandkaien 3, Bergen']), 'Park Hotel - Strandkaien 3, Bergen instead of Park Hotel - Torget 5');
  assert.equal(place(['5, rue de Rivoli, 75004 Paris'], ['7, rue de Rivoli, 75004 Paris']), '7, rue de Rivoli, 75004 Paris instead of 5, rue de Rivoli');
  const long = `Strandkaien ${'3 '.repeat(90)}`.trim();
  assert.equal(place(['Torget 5'], [long]), `${long} instead of Torget 5`);
  assert.equal(place(['Torget 5'], [long, 'Lobby of the big house']), `${long} (Lobby… instead of Torget 5`);
});

test('an address and a meeting point go together', () => {
  assert.equal(place(['Torget 5', 'The entrance'], ['Torget 5', 'The back entrance']), 'The back entrance instead of The entrance');
  assert.equal(place(['Back Lane 5', 'The entrance'], ['Back Lane 5', 'The back entrance']), 'The back entrance instead of The entrance');
  assert.equal(place(['Airport', 'Terminal 1, gate 2'], ['Airport', 'Terminal 2, gate 1']), 'Terminal 2, gate 1 instead of Terminal 1, gate 2');
  assert.equal(place(['Torget 5, Bergen', 'Platform 3'], ['Strandkaien 3, Bergen', 'Lobby']), 'Strandkaien 3, Bergen (Lobby) instead of Torget 5');
  assert.equal(place(['Hotel Norge, Bergen'], ['Torget 5, Bergen', 'Opposite Hotel Norge']), 'Torget 5, Bergen (Opposite Hotel Norge) instead of Hotel Norge');
  // The address is only a town.
  assert.equal(place(['Kyoto', 'Hotel Hana lobby'], ['Kyoto Station, Kyoto']), 'Kyoto Station, Kyoto instead of Hotel Hana lobby');
  assert.equal(place(['Kyoto', 'Hotel lobby'], ['Kyoto Station, Kyoto', 'Central gate']), 'Kyoto Station, Kyoto (Central gate) instead of Hotel lobby');
  assert.equal(place(['Hafenplatz 1, 20359 Hamburg'], ['Hamburg', 'Bus stop at the station']), 'Hamburg (Bus stop at the station) instead of Hafenplatz 1, 20359 Hamburg');
  assert.equal(place(['Kyoto', 'Hotel Hana'], ['Hotel Hana, Kyoto', 'Lobby']), '');
  assert.equal(place(['', 'The lobby'], ['', 'The second lobby']), 'The second lobby instead of The lobby');
  // Only one of them has an address.
  assert.equal(place(['', 'Hotel lobby'], ['Central Station, Bergen', 'Platform 3']), 'Central Station, Bergen (Platform 3) instead of Hotel lobby');
  assert.equal(place(['', 'Hotel lobby'], ['Central Station, Bergen']), 'Central Station, Bergen instead of Hotel lobby');
  assert.equal(place(['', 'Hotel lobby'], ['Torget 5, Bergen', 'Hotel lobby']), '');
});

test('numbers and names that look alike are other places', () => {
  assert.equal(place(['Nusfjord 62'], ['Nusfjord 58']), 'Nusfjord 58 instead of Nusfjord 62');
  assert.equal(place(['Hama 2-11-1, Tokyo'], ['Hama 2-11-2, Tokyo']), 'Hama 2-11-2, Tokyo instead of Hama 2-11-1');
  assert.equal(place(['12 Main Street, Floor 5'], ['5 Main Street, Floor 5']), '5 Main Street, Floor 5 instead of 12 Main Street');
  assert.equal(place(['Airport Terminal 1 Gate 2'], ['Airport Terminal 2 Gate 1']), 'Airport Terminal 2 Gate 1 instead of Airport Terminal 1 Gate 2');
  assert.equal(place(['1600 Main Street'], ['1700 Main Street']), '1700 Main Street instead of 1600 Main Street');
  assert.equal(place(['Nova Styles Oslo Centrum'], ['Nova Oslo Centrum']), 'Nova Oslo Centrum instead of Nova Styles Oslo Centrum');
  assert.equal(place(['ガーデン'], ['カーデン']), 'カーデン instead of ガーデン');
});

test('a place that is written in another way or more precisely is the same', () => {
  assert.equal(place(['Hamburg'], ['Hafenstraße 5, 20359 Hamburg']), '');
  assert.equal(place(['Hafenstraße 5, 20359 Hamburg'], ['Hamburg']), '');
  assert.equal(place(['Lipowa 2, 00-001 Lipno, Poland'], ['Karczma - Lipowa 2, Lipno, Poland']), '');
  assert.equal(place(['Torget 5 Bergen'], ['Torget 5, Bergen']), '');
  assert.equal(place(['Kōmyō Kaikan - 2-chōme-11-1 Hama, Tokyo'], ['Komyo Kaikan, Hama 2-chome-11-1 (Tokyo)']), '');
  assert.equal(place(['浜町５丁目２４ 55'], ['浜町5丁目24, 55']), '');
  assert.equal(place(['Hotel Norge, Lobby'], ['Hotel Norge', 'Lobby']), '');
  assert.equal(place(['Hotel Norge', 'Lobby'], ['Hotel Norge, Lobby']), '');
  assert.equal(place(['Hotel Norge', 'lobby '], ['Hotel Norge', 'Lobby.']), '');
  // A first place is planning, and one that was taken out leaves nothing to tell.
  assert.equal(place([''], ['Torget 5', 'Lobby']), '');
  assert.equal(place(['Torget 5', 'Lobby'], ['Torget 5']), '');
  assert.equal(place(['Torget 5', 'Lobby'], ['']), '');
});

test('a new place goes with a new time or day, and is told once for several stops', () => {
  const days = (address, start = '19:00') => [
    day(1, '2027-09-14', [{ ...at(address, '', 'Hotel', '18:00'), id: 1 }, { ...at(address, '', 'Dinner', start), id: 2 }]),
    day(2, '2027-09-15', [{ ...at(address, '', 'Hotel'), id: 3 }]),
  ];
  assert.deepEqual(compare(days('Strandkaien 3'), days('Torget 5')), ['Hotel, 14 Sept, 15 Sept; Dinner, 14 Sept. New place: Strandkaien 3 instead of Torget 5.']);
  assert.deepEqual(compare(days('Strandkaien 3', '20:00'), days('Torget 5')), [
    'Hotel, 14 Sept, 15 Sept. New place: Strandkaien 3 instead of Torget 5.',
    'Dinner, 14 Sept: 20:00, not 19:00. New place: Strandkaien 3 instead of Torget 5.',
  ]);
  const moved = days('Torget 5');
  moved[1].stops.push({ ...moved[0].stops.pop(), location: 'Strandkaien 3' });
  assert.deepEqual(compare(moved, days('Torget 5')), ['Dinner: 15 Sept, 19:00 instead of 14 Sept, 19:00. New place: Strandkaien 3 instead of Torget 5.']);
  assert.deepEqual(compare(days('Strandkaien 3'), days('Torget 5'), { today: '2027-09-16' }), []);

  const busy = (address) => [day(1, '2027-09-14', Array.from({ length: 30 }, (_, index) => ({ ...at(address, '', `Session ${index + 1}`), id: index + 1 })))];
  assert.deepEqual(compare(busy('Strandkaien 3'), busy('Torget 5')), ['Session 1, 14 Sept, and 29 more stops (see the itinerary). New place: Strandkaien 3 instead of Torget 5.']);
});

test('days are numbered when they have no date', () => {
  const plain = () => tour().map((item) => ({ ...item, actual_date: null }));
  const after = plain();
  after[1].stops.push(after[0].stops.shift());
  assert.deepEqual(compare(after, plain()), ['Coach to Assisi: Day 2, 09:00 instead of Day 1, 09:00.']);
  assert.deepEqual(compare(plain().reverse(), plain()), ['Assisi: Day 2, not Day 1.', 'Perugia: Day 1, not Day 2.']);
});

test('a cancelled stop is told only if people could be waiting there', () => {
  const after = tour();
  after[0].stops = after[0].stops.filter(({ id }) => id === 10);
  assert.deepEqual(compare(after), ['Lunch, 14 Sept, 12:00 to 13:00: cancelled.']);
  assert.deepEqual(compare([tour()[0]]), ['Museum, 15 Sept, 10:00 to 11:30: cancelled.']);
});

test('nobody hears about what is over', () => {
  const after = tour();
  after[0].stops[0].start_time = '08:30';
  after[1].stops[0].start_time = '10:15';
  assert.deepEqual(compare(after, tour(), { today: '2027-09-15' }), ['Museum, 15 Sept: 10:15, not 10:00.']);
  assert.deepEqual(compare(after, tour(), { today: '2027-09-16' }), []);

  // Without dates, the last dated day or the year of the tour decides.
  const undate = (days, ids) => days.map((item) => (ids.includes(item.id) ? { ...item, actual_date: null, date_string: 'A day' } : item));
  assert.equal(compare(undate(after, [1]), undate(tour(), [1]), { today: '2027-09-15' }).length, 2);
  assert.deepEqual(compare(undate(after, [1]), undate(tour(), [1]), { today: '2027-09-16' }), []);
  assert.equal(compare(undate(after, [1, 2]), undate(tour(), [1, 2]), { today: '2027-12-31', year: '2027' }).length, 2);
  assert.deepEqual(compare(undate(after, [1, 2]), undate(tour(), [1, 2]), { today: '2028-01-01', year: '2027' }), []);
  assert.equal(compare(undate(after, [1, 2]), undate(tour(), [1, 2]), { today: '2028-01-01', year: '' }).length, 2);
  // Only the first day has a date, or MySQL's way of saying that there is none.
  assert.equal(compare(undate(after, [2]), undate(tour(), [2]), { today: '2027-09-15', year: '2027' }).length, 1);
  // New Year's Day of a tour of 2027 may be in 2028, so words without a year are never over before the year is.
  assert.equal(compare([day(1, '', [stop(1, 'Boat', '10:00')], 'Jan 2')], [day(1, '', [stop(1, 'Boat', '09:00')], 'Jan 2')], { today: '2027-12-30', year: '2027' }).length, 1);
  const zero = (days) => days.map((item) => ({ ...item, actual_date: '0000-00-00' }));
  assert.equal(compare(zero(after), zero(tour())).length, 2);
});

test('one change is the announcement, several are a list, and the rest is counted', () => {
  assert.equal(writeAnnouncement(['A.']), 'A.');
  assert.equal(writeAnnouncement(['A.', 'B.']), 'The programme has changed:\n• A.\n• B.');
  const many = writeAnnouncement(Array.from({ length: 40 }, (_, index) => `Stop ${index + 1}, 14 Sept: 10:00, not 09:00.`));
  assert.ok(many.length <= 500 && many.length > 440, String(many.length));
  assert.match(many, /^The programme has changed:\n• Stop 1, .*\n• Stop 2, /);
  const listed = many.split('\n').filter((line) => line.startsWith('• ')).length;
  assert.ok(many.endsWith(`\nAnd ${40 - listed} more. Please look at the itinerary.`));

  const wordy = 'x'.repeat(501);
  assert.equal(writeAnnouncement([wordy]), 'The programme has changed. Please look at the itinerary.');
  assert.equal(writeAnnouncement([wordy, 'A.']), 'The programme has changed. Please look at the itinerary.');

  const long = tour();
  long[0].stops[0].title = 'A very long name '.repeat(20);
  const before = tour();
  before[0].stops[0].title = long[0].stops[0].title;
  Object.assign(long[0].stops[0], { start_time: '09:00', time_string: `at 07:00 ${'or so '.repeat(60)}` });
  const [change] = compare(long, before);
  assert.ok(change.length < 300 && change.includes('…, 14 Sept: 09:00 (at 07:00 or so'));
});
