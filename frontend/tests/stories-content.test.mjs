import assert from 'node:assert/strict';
import test from 'node:test';

import { getReportedStories } from '../src/features/stories/storyFilters.js';
import {
  explainKeptPhotos,
  getPhotoReference,
  getRemovedMediaIds,
  getStoryChanges,
  hasVisibleContent,
  toLightboxData,
  withCaption,
  withNewCover,
} from '../src/features/stories/storyContent.js';
import { buildStopSchedule, getAutoStoryPlacement, getStoryDestination } from '../src/features/stories/storyLocation.js';
import { getCaptureCandidates } from '../src/utils/mediaMetadata.js';
import { canonicalMediaKey, findAttribution, isSameMedia } from '../src/utils/mediaUtils.js';
import { buildAccommodationEntries } from '../src/utils/tourUtils.js';

const photo = (id, extra = {}) => ({ type: 'image', media_id: id, url: `https://example.test/wp-json/community-tour/v1/media/${id}?sig=a${id}`, ...extra });

test('an empty editor counts as blank, a lone picture does not', () => {
  for (const blank of ['', '<p></p>', '<p>&nbsp;</p>', '<p><br></p>', '<p>\u200b </p>']) assert.equal(hasVisibleContent(blank), false);
  assert.equal(hasVisibleContent('<p>Hello</p>'), true);
  assert.equal(hasVisibleContent('<p><img src="x.jpg"></p>'), true);
});

test('a photo is named by itself, not by its position', () => {
  assert.deepEqual(getPhotoReference(photo(8)), { media_id: 8, media_url: photo(8).url });
  assert.deepEqual(getPhotoReference({ url: 'https://example.test/a.jpg' }), { media_url: 'https://example.test/a.jpg' });
});

test('a caption lands on its photo after the story was reordered, and nowhere if the photo is gone', () => {
  const story = { media: [photo(3), photo(2, { annotations: { shapes: [1] } }), photo(1)] };
  const saved = withCaption(story, { ...photo(1), url: 'https://example.test/wp-json/community-tour/v1/media/1?sig=new', caption: 'Gate' });
  assert.deepEqual(saved.map((item) => [item.media_id, item.caption]), [[3, ''], [2, ''], [1, 'Gate']]);
  assert.deepEqual(saved[1].annotations, { shapes: [1] });
  assert.throws(() => withCaption(story, { ...photo(9), caption: 'Lost' }), /no longer in the story/);
});

test('a new cover comes first and the others are kept', () => {
  assert.equal(withNewCover({ image: 'a.jpg,b.jpg' }, 'c.jpg'), 'c.jpg,a.jpg,b.jpg');
  assert.equal(withNewCover({ image: 'a.jpg,b.jpg' }, 'b.jpg'), 'b.jpg,a.jpg');
});

test('an edit sends only what was changed', () => {
  const media = [photo(1)];
  assert.deepEqual(getStoryChanges({ content: 'Old', media, stop_id: 4 }, { content: 'New', media, stop_id: 4 }), { content: 'New' });
});

test('only uploads that were taken out are named for deletion', () => {
  const signedAnew = { ...photo(2), url: 'https://example.test/wp-json/community-tour/v1/media/2?sig=new' };
  const outside = { type: 'image', url: 'https://elsewhere.test/a.jpg' };
  assert.deepEqual(getRemovedMediaIds([photo(1), photo(2), outside], [signedAnew, photo(3)]), [1]);
  assert.deepEqual(getRemovedMediaIds([photo(1)], [photo(1)]), []);
});

test('a photo that was not deleted is not called deleted', () => {
  assert.equal(explainKeptPhotos(0) + explainKeptPhotos(undefined), '');
  assert.match(explainKeptPhotos(1), /^ One photo stays/);
  assert.match(explainKeptPhotos(3), /^ 3 photos stay/);
});

test('organisers find a story by a report about it or about a reply', () => {
  const reports = [{ id: 1, reason: 'Rude' }];
  const reported = getReportedStories({
    stories: [{ id: 1 }, { id: 2, reports: [] }, { id: '3', reports }, { id: 4 }],
    replies: [{ id: 8, parent_id: '4', reports }, { id: 9, parent_id: 2, reports: [] }],
  });
  assert.deepEqual([...reported], [[3, 'Reported'], [4, 'A reply was reported']]);
});

test('a link to a photo that is not there any more opens the last one', () => {
  assert.equal(toLightboxData({ id: 1, media: [photo(1), photo(2)] }, 9).index, 1);
  assert.equal(toLightboxData({ id: 1, media: [] }), null);
});

test('credits are found although every answer signs the address anew', () => {
  const first = 'https://example.test/wp-json/community-tour/v1/media/7?expires=1&sig=aaa';
  const second = 'https://example.test/?rest_route=%2Fcommunity-tour%2Fv1%2Fmedia%2F7&expires=2&sig=bbb';
  assert.equal(canonicalMediaKey(first), canonicalMediaKey(second));
  assert.equal(findAttribution({ [canonicalMediaKey(first)]: 'Photo: Mika' }, { url: second }), 'Photo: Mika');
  assert.equal(isSameMedia(photo(7), { url: second }), true);
  assert.equal(isSameMedia(photo(7), photo(70)), false);
});

const stops = [
  { id: 1, title: 'Temple', coords: [35, 135] },
  { id: 2, title: 'Garden', coords: [35.5, 135.5] },
];
const stopSchedule = buildStopSchedule([
  { actual_date: '2026-04-10', stops: [stops[0]] },
  { actual_date: '2026-04-11', stops: [stops[1]] },
]);
const placeByDate = (capturedDate) => getAutoStoryPlacement({
  allStops: stops,
  stopSchedule,
  storyMedia: [{ type: 'image', url: 'a.jpg', capturedDate, capturedMinutes: 600 }],
});

test('a photo is placed by its date only when it was taken during the tour', () => {
  assert.equal(placeByDate('2026-04-11').stop?.id, 2);
  assert.equal(placeByDate('2021-08-02').type, 'tour');
});

test('the time a photo was edited is used only when nothing better is known', () => {
  const dates = (metadata) => getCaptureCandidates(metadata, 'Asia/Tokyo').map((candidate) => candidate.date);
  assert.deepEqual(dates({ DateTimeOriginal: '2026:04:10 09:00:00', ModifyDate: '2026:04:11 20:00:00' }), ['2026-04-10']);
  assert.deepEqual(dates({ ModifyDate: '2026:04:11 20:00:00' }), ['2026-04-11']);
});

test('a story is posted to the chosen place, or refused with the reason', () => {
  const auto = { type: 'tour' };
  const general = { generalTourStory: true };
  const goesTo = (item, placement, found = auto) => getStoryDestination({ auto: found, item, placement, tourId: 9 });
  assert.equal(goesTo({ id: 5 }, { mode: 'auto' }).endpoint, 'stops/5/stories');
  assert.equal(goesTo(general, { mode: 'stop', stopId: '4' }).endpoint, 'stops/4/stories');
  assert.deepEqual(goesTo(general, { mode: 'map', point: { lat: '1.5', lng: '2.5' } }), {
    endpoint: 'tours/9/stories', coordinates: { lat: 1.5, lng: 2.5 },
  });
  assert.deepEqual(goesTo(general, { mode: 'auto' }), { endpoint: 'tours/9/stories', coordinates: {} });
  const photoAtStop = { type: 'stop', stop: { id: 7 } };
  assert.equal(goesTo(general, { mode: 'auto' }, photoAtStop).endpoint, 'stops/7/stories');
  // Whoever chose "The whole tour" keeps it, wherever the photos were taken.
  assert.deepEqual(goesTo(general, { mode: 'tour' }, photoAtStop), { endpoint: 'tours/9/stories', coordinates: {} });
  assert.throws(() => goesTo(general, { mode: 'stop', stopId: '' }), /Choose a place/);
  assert.throws(() => goesTo(general, { mode: 'map', point: null }), /Choose a place on the map/);
});

const hotel = (id, title) => ({ id, title, type: 'accommodation', location: `${title} street 1` });

test('every place to stay is listed, wherever it stands in the day', () => {
  const entries = buildAccommodationEntries([
    { id: 1, actual_date: '2026-04-10', stops: [hotel(1, 'Inn'), { id: 2, title: 'Temple', type: 'landmark' }] },
    { id: 2, actual_date: '2026-04-11', stops: [hotel(3, 'Inn'), hotel(4, 'Ryokan')] },
    { id: 3, actual_date: '2026-04-12', stops: [] },
    { id: 4, actual_date: '2026-04-13', stops: [hotel(5, 'Inn')] },
  ]);
  assert.deepEqual(entries.map((entry) => entry.stops.map((stop) => stop.id)), [[1, 3], [4], [5]]);
});
