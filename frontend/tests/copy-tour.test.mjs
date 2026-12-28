import assert from 'node:assert/strict';
import test from 'node:test';

import { prepareTourCopy } from '../src/utils/copyTour.js';

const exported = (days, stops = []) => ({
  format_version: 2, tour: { name: 'Old', year: '2025', description: 'Kept' }, days, stops, media: [{ id: 1 }], stories: [{ id: 1 }], story_likes: [{ id: 1 }],
});

test('a copy keeps the distance between its days, across months and leap days', () => {
  const copy = prepareTourCopy(exported([
    { id: 2, actual_date: '2025-03-01', date_string: 'Day 2' },
    { id: 1, actual_date: '2025-02-27', date_string: '2025-02-27' },
    { id: 3, actual_date: '0000-00-00', date_string: 'Rest day' },
  ], [
    { id: 1, custom_data: '{"accommodation_check_in":"2025-02-27","accommodation_check_out":"","room":"12"}' },
    { id: 2, custom_data: '[]' },
    { id: 3, custom_data: 'not json' },
  ]), { firstDate: '2028-02-27', name: 'New' });

  assert.deepEqual(copy.days.map(({ actual_date, date_string }) => [actual_date, date_string]), [['2028-02-29', 'Day 2'], ['2028-02-27', ''], ['0000-00-00', 'Rest day']]);
  assert.deepEqual(copy.stops[0].custom_data, { accommodation_check_in: '2028-02-27', accommodation_check_out: '', room: '12' });
  assert.deepEqual(copy.stops.slice(1).map(({ custom_data }) => custom_data), ['[]', 'not json']);
  assert.deepEqual([copy.tour.name, copy.tour.year, copy.tour.description], ['New', '2028', 'Kept']);
  assert.deepEqual([copy.media, copy.stories, copy.story_likes], [[], [], []], 'what the old group posted stays with it');
});

test('dates written in words are read, and a tour without any gets one for each day', () => {
  const inWords = prepareTourCopy(exported([{ date_string: 'Tuesday, September 9, 2025' }, { date_string: 'Wednesday, September 10, 2025' }]), { firstDate: '2027-09-14', name: 'New' });
  assert.deepEqual(inWords.days.map(({ actual_date, date_string }) => [actual_date, date_string]), [['2027-09-14', ''], ['2027-09-15', '']]);
  const without = prepareTourCopy(exported([{ date_string: 'Day 1' }, { date_string: '' }]), { firstDate: '2027-12-31', name: 'New' });
  assert.deepEqual(without.days.map(({ actual_date }) => actual_date), ['2027-12-31', '2028-01-01']);
});

test('without a new first day the dates stay as they are', () => {
  const days = [{ actual_date: '2025-02-27', date_string: 'x' }];
  const copy = prepareTourCopy(exported(days), { name: 'New' });
  assert.deepEqual(copy.days, days);
  assert.equal(copy.tour.year, '2025');
});
