import assert from 'node:assert/strict';
import test from 'node:test';

import { describePeriod, getJourneyAddress, groupByDate } from '../src/features/journey/journey.js';

const stories = [
  { id: 1, date: '2027-09-14' },
  { id: 2, date: '2027-09-14' },
  { id: 3, date: '2027-09-20' },
];

test('stories stand under their dates, in the order in which they came', () => {
  assert.deepEqual(groupByDate(stories).map(({ date, items }) => [date, items.map(({ id }) => id)]), [['2027-09-14', [1, 2]], ['2027-09-20', [3]]]);
});

test('the heading names the first and the last date once', () => {
  const day = (date) => new Date(date).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
  assert.equal(describePeriod(stories), `${day('2027-09-14').replace(' 2027', '')} to ${day('2027-09-20')}`);
  assert.equal(describePeriod([{ date: '2027-12-30' }, { date: '2028-01-02' }]), `${day('2027-12-30')} to ${day('2028-01-02')}`);
  assert.equal(describePeriod(stories.slice(0, 2)), day('2027-09-14'));
  assert.equal(describePeriod([]), '');
});

test('the link to somebody\'s stories does not contain the way into the tour', () => {
  assert.equal(getJourneyAddress('https://tours.test/', 16, 'abc'), 'https://tours.test/?ct_journey=16-abc');
});
