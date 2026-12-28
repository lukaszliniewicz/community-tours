import assert from 'node:assert/strict';
import test from 'node:test';

import { createNotificationSettings } from '../src/components/app/notificationSettings.js';
import { getVisibleDocuments } from '../src/components/app/appViewModel.js';
import { createCaptionDraft } from '../src/features/media/captionDraft.js';
import { buildSlideshowSlides } from '../src/features/slideshow/slideshowModel.js';
import { formatDayDate } from '../src/utils/dayDate.js';
import { formatPlainTextMentions } from '../src/utils/mentions.js';
import { withoutStory } from '../src/utils/removeStory.js';
import { shareBaseUrl } from '../src/utils/shareUrl.js';
import { searchTour } from '../src/utils/tourSearch.js';
import { formatStopTime } from '../src/utils/tourUtils.js';

const captionData = (caption) => ({ storyId: 7, index: 0, media: [{ caption }] });

test('a caption is saved once, and only when it changed', async () => {
  const saved = [];
  const save = async (data) => saved.push(data.media[0].caption);
  const draft = createCaptionDraft();

  await draft.flush(save);
  draft.edit('Old', captionData('Ol'));
  draft.edit('Ol', captionData('Old'));
  await draft.flush(save);
  assert.deepEqual(saved, []);

  draft.edit('Old', captionData('New'));
  await draft.flush(save);
  await draft.flush(save);
  assert.deepEqual(saved, ['New']);
});

test('a caption that failed to save is reported and tried again', async () => {
  const draft = createCaptionDraft();
  draft.edit('', captionData('Kept'));
  await assert.rejects(draft.flush(async () => { throw new Error('offline'); }), /offline/);

  const saved = [];
  await draft.flush(async (data) => saved.push(data.media[0].caption));
  assert.deepEqual(saved, ['Kept']);
});

test('preferences are never written after a failed load', async () => {
  const writes = [];
  const settings = createNotificationSettings({
    get: async () => { throw new Error('offline'); },
    put: async (...args) => writes.push(args),
  });
  await assert.rejects(settings.load(), /offline/);
  await assert.rejects(settings.save({ notify_likes: 1 }), /have not loaded/);
  assert.equal(writes.length, 0);
});

test('loaded preferences keep choices that are switched off', async () => {
  const settings = createNotificationSettings({ get: async () => ({ notify_likes: '0' }), put: async () => {} });
  assert.deepEqual(await settings.load(), { notify_announcements: 1, notify_new_story: 1, notify_mentions: 1, notify_likes: 0 });
});

test('day dates are the same in every time zone and never invented', () => {
  const zone = process.env.TZ;
  try {
    for (const timeZone of ['America/New_York', 'Pacific/Kiritimati', 'Europe/London']) {
      process.env.TZ = timeZone;
      assert.equal(formatDayDate({ actual_date: '2026-04-05' }), '5 Apr', timeZone);
    }
  } finally {
    if (zone === undefined) delete process.env.TZ;
    else process.env.TZ = zone;
  }
  assert.equal(formatDayDate({ date_string: 'Day 1' }), 'Day 1');
  assert.equal(formatDayDate({ date_string: 'Kyoto 2', actual_date: '2026-04-05' }), 'Kyoto 2');
  assert.equal(formatDayDate({ actual_date: 'soon' }), '');
  assert.equal(formatDayDate({ date_string: 'Day 1' }, 'Day 1'), '');
});

test('deleting a story removes it and its replies and keeps everything else loaded', () => {
  const stories = [{ id: 1, stop_id: 5 }, { id: 2, parent_id: '1', stop_id: 5 }, { id: 3, stop_id: 5 }];
  const next = withoutStory({ allTourStories: stories, slideshowStories: stories, stories: { 5: stories } }, '1');
  assert.deepEqual(next.allTourStories, [stories[2]]);
  assert.deepEqual(next.slideshowStories, [stories[2]]);
  assert.deepEqual(next.stories[5], [stories[2]]);
});

test('a story with text and a video gives one video slide carrying the text', () => {
  const slides = buildSlideshowSlides({
    allStops: [{ id: 1, type: 'landmark' }],
    activeStories: [{ id: 2, stop_id: 1, content: 'Hello', media: [{ url: 'https://example.test/a.mp4', type: 'video' }] }],
    enabledStopTypes: { landmark: true },
  });
  const media = slides.filter((slide) => slide.type === 'media');
  assert.equal(media.length, 1);
  assert.equal(media[0].showStoryText, true);
});

test('search ignores accents, finds Japanese and single kanji, and uses thumbnails', () => {
  const stops = [{ id: 1, title: 'Kyōto &amp; Uji' }, { id: 2, title: '金閣寺' }, { id: 3, title: 'がっこう' }];
  const stories = [{ id: 9, stop_id: 2, content: '<p>Gold</p>', media: [{ url: 'https://example.test/big.jpg', thumb_url: 'https://example.test/t.jpg' }] }];
  const search = (query) => searchTour(query, stops, stories, []);

  assert.equal(search('kyoto').stops[0].stop.id, 1);
  assert.equal(search('& uji').stops[0].stop.id, 1);
  assert.equal(search('寺').stops[0].stop.id, 2);
  assert.equal(search('かっこう').stops.length, 0);
  assert.equal(search('gold').stories[0].image, 'https://example.test/t.jpg');
});

test('mentions stored by login or handle still render, before punctuation too', () => {
  const mentions = { nora: { username: 'member.4', name: 'Nora' }, 'rené': { username: 'rené', name: 'René' } };
  assert.match(formatPlainTextMentions('Thanks @nora.', mentions), /ct-mention-badge-label">Nora<\/span><\/span>\.$/);
  assert.doesNotMatch(formatPlainTextMentions('@nora', mentions), /member\.4/);
  assert.match(formatPlainTextMentions('@renéさん', mentions), /René<\/span><\/span>さん$/);
});

test('share links keep the page address and drop the view and tokens', () => {
  const url = shareBaseUrl('https://example.test/?page_id=12&token=x&stop=4&profile_token=y#a');
  assert.equal(url.toString(), 'https://example.test/?page_id=12');
});

test('travellers see public documents, and signed-in ones the rest', () => {
  const tour = { documents: [{ url: 'a' }, { url: 'b', visibility: 'logged_in' }, { title: 'no file' }] };
  assert.deepEqual(getVisibleDocuments(tour, false).map((d) => d.url), ['a']);
  assert.deepEqual(getVisibleDocuments(tour, true).map((d) => d.url), ['a', 'b']);
});

test('a time that is written twice is shown once', () => {
  assert.equal(formatStopTime('11:30', '13:40', '11:30 - 13:40'), '11:30 - 13:40');
  assert.equal(formatStopTime('11:00', '', ' 11:00 '), '11:00');
  assert.equal(formatStopTime('11:00', '', 'Morning'), '11:00 (Morning)');
  assert.equal(formatStopTime('', '', 'Morning'), 'Morning');
});
