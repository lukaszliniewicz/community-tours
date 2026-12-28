import assert from 'node:assert/strict';
import test from 'node:test';

import {
    UNASSIGNED,
    buildBatchBuckets,
    buildBatchStopSchedule,
    clearPostedText,
    describeMixedVisibility,
    getBatchReadyStats,
    hydrateDraftFile,
    listPublicParts,
    planStories,
    serializeDraftFiles,
} from '../src/components/batch-upload/batchUploadModel.js';
import { submitBatch } from '../src/components/batch-upload/submitBatch.js';
import { explainFailedPost } from '../src/features/stories/storyContent.js';
import { runUploads } from '../src/components/batch-upload/uploadRunner.js';
import { getUploadId, recallUpload, rememberUpload } from '../src/components/batch-upload/uploadCache.js';
import { checkPictureSize, checkUploadFile, isVideoFile, uploadFileChunked } from '../src/utils/uploadUtil.js';

const stops = [{ id: 10, title: 'Temple', coords: [35, 139] }, { id: 11, title: 'Garden', coords: [36, 140] }];
const itinerary = [{ actual_date: '2027-09-10', stops: [
    { id: 10, start_time: '09:00', end_time: '10:00' },
    { id: 11, start_time: '14:00', end_time: '15:00' },
] }];
const photo = (id, extra = {}) => ({
    id: String(id), name: `${id}.jpg`, file: {}, manualStopId: null, lat: 35, lng: 139,
    capturedDate: '2027-09-10', captureCandidates: [], caption: '', annotations: null, ...extra,
});
const bucketsFor = files => buildBatchBuckets({ files, allStops: stops, stopSchedule: buildBatchStopSchedule(itinerary) });
const uploaded = id => ({ id: Number(id), url: `u${id}`, type: 'image' });

/** A wizard reduced to its file list, with the real posting logic. */
function wizard(files, { failing = new Set(), post = async () => {} } = {}) {
    const state = { files, posts: [] };
    const run = () => submitBatch({
        getStories: () => planStories({ buckets: bucketsFor(state.files), bucketMeta: { 'stop-10': { content: 'Hello', rating: 4 } } }),
        upload: async ids => {
            const { failed } = await runUploads({
                items: state.files.filter(file => ids.includes(file.id)),
                upload: async item => {
                    if (failing.has(item.id)) throw new Error('No connection.');
                    return uploaded(item.id);
                },
                onUploaded: (item, media) => {
                    state.files = state.files.map(file => file.id === item.id ? { ...file, uploadedMedia: media } : file);
                },
            });
            return { failed: failed.length };
        },
        post: async batches => { await post(batches); state.posts.push(batches); },
        onPosted: ({ fileIds }) => { state.files = state.files.filter(file => !fileIds.includes(file.id)); },
    });
    return { state, run };
}

const sixty = () => Array.from({ length: 60 }, (_, index) => photo(index + 1));

test('nothing is posted while a file has failed, and a retry sends only that file', async () => {
    const failing = new Set(['7']);
    const { state, run } = wizard(sixty(), { failing });

    assert.equal((await run()).failed, 1);
    assert.equal(state.posts.length, 0);
    assert.equal(state.files.filter(file => file.uploadedMedia).length, 59);

    failing.clear();
    const result = await run();
    assert.deepEqual([result.photos, result.stories], [60, 3]);
    assert.deepEqual(state.posts[0].map(story => story.media.length), [20, 20, 20]);
    assert.deepEqual(state.posts[0].map(story => story.content), ['Hello', '', '']);
    assert.equal(state.files.length, 0);
});

test('a failed post keeps every file and its upload', async () => {
    const { state, run } = wizard(sixty(), { post: async () => { throw new Error('Too many requests.'); } });
    const result = await run();
    assert.equal(result.error.message, 'Too many requests.');
    assert.equal(state.files.length, 60);
    assert.ok(state.files.every(file => file.uploadedMedia));
});

test('large drawings split a story before the server refuses it', async () => {
    const annotations = { elements: [{ type: 'path', d: 'M 1 1 '.repeat(4000) }] };
    const { state, run } = wizard([1, 2, 3, 4].map(id => photo(id, { annotations })));
    await run();
    const sizes = state.posts.flat().map(story => JSON.stringify(story.media).length);
    assert.ok(sizes.length > 1 && sizes.every(size => size < 60 * 1024));
});

test('photos are set aside, matched by time, or kept as needing a place', () => {
    const noPlace = { lat: null, lng: null };
    const buckets = bucketsFor([
        photo('aside', { manualStopId: UNASSIGNED }),
        photo('timed', { ...noPlace, captureCandidates: [{ date: '2027-09-10', minutes: 14 * 60 + 20 }] }),
        photo('between', { ...noPlace, captureCandidates: [{ date: '2027-09-10', minutes: 12 * 60 }] }),
        photo('video', { ...noPlace, capturedDate: '' }),
    ]);
    assert.deepEqual(buckets.stops[11].files.map(file => file.id), ['timed']);
    assert.deepEqual(buckets.unassigned.files.map(file => file.id), ['aside', 'between', 'video']);
});

test('photos away from the stops become one story per place and day', () => {
    const buckets = bucketsFor([
        photo('a', { lat: 10, lng: 10 }),
        photo('b', { lat: 10.001, lng: 10 }),
        photo('c', { lat: 20, lng: 20 }),
        photo('d', { lat: 10, lng: 10, capturedDate: '2027-09-11' }),
    ]);
    const planned = planStories({ buckets });
    assert.deepEqual(planned.map(story => [story.lat, story.files.length]), [[10, 2], [20, 1], [10, 1]]);
    assert.equal(getBatchReadyStats({ buckets }).readyStoryCount, 3);
});

test('a saved draft keeps a preview that shows after it is reopened', () => {
    const file = photo(1, { objectUrl: 'data:image/jpeg;base64,AAAA', uploadedMedia: uploaded(1) });
    const [saved] = serializeDraftFiles([file]);
    assert.equal(hydrateDraftFile(saved).objectUrl, 'data:image/jpeg;base64,AAAA');
});

test('a finished upload is remembered after a reload, for that person only', () => {
    const stored = new Map();
    globalThis.window = {
        communityTourData: { userId: 1 },
        localStorage: { getItem: key => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value) },
    };
    rememberUpload(5, 'a.jpg|1|2', uploaded(1));
    assert.equal(recallUpload(5, 'a.jpg|1|2').id, 1);
    window.communityTourData.userId = 2;
    assert.equal(recallUpload(5, 'a.jpg|1|2'), null);
    assert.equal(getUploadId('a.jpg|1|2'), getUploadId('a.jpg|1|2'));
    assert.match(getUploadId('a.jpg|1|2'), /^[a-z0-9]{1,64}$/);
    delete globalThis.window;
});

const answer = (status, body, headers = {}) => new Response(JSON.stringify(body), { status, headers });

async function upload(answers) {
    const sent = [];
    const original = globalThis.fetch;
    globalThis.window = { communityTourData: { apiUrl: 'https://tours.test/api/', nonce: 'old', userId: 5, isLoggedIn: 1, shareToken: 'share' } };
    globalThis.fetch = async (url, { body, headers } = {}) => {
        if (!body) return new Response('fresh12345');
        sent.push([body.get('chunk_index'), body.get('upload_id'), headers, url]);
        const next = answers.shift();
        if (next instanceof Error) throw next;
        return next;
    };
    try {
        const file = new File([new Uint8Array(5 * 1024 * 1024)], 'a.jpg', { type: 'image/jpeg' });
        const media = await uploadFileChunked(file, 1, null, { metadata: {} });
        return { media, sent };
    } finally {
        globalThis.fetch = original;
        delete globalThis.window;
    }
}

test('an upload waits out a dropped connection and a rate limit, and resumes', async () => {
    const { media, sent } = await upload([
        new TypeError('offline'),
        answer(200, { complete: false, next_index: 1 }),
        answer(429, { code: 'rate_limited', data: { status: 429 } }, { 'Retry-After': '1' }),
        answer(409, { code: 'unexpected_upload_chunk', data: { next_index: 2 } }),
        answer(200, { complete: true, id: 9, url: '/m/9', mime_type: 'image/jpeg' }),
    ]);
    assert.equal(media.id, 9);
    assert.deepEqual(sent.map(([index]) => index), ['0', '0', '1', '1', '2']);
    assert.equal(new Set(sent.map(([, id]) => id)).size, 1);
});

test('an upload carries the share token, and renews a security token that ran out', async () => {
    const { media, sent } = await upload([
        answer(200, { complete: false, next_index: 1 }),
        answer(403, { code: 'rest_cookie_invalid_nonce' }),
        answer(200, { complete: true, id: 9, url: '/m/9', mime_type: 'image/jpeg' }),
    ]);
    assert.equal(media.id, 9);
    assert.deepEqual(sent.map(([, , headers]) => headers['X-WP-Nonce']), ['old', 'old', 'fresh12345']);
    assert.ok(sent.every(([, , headers, url]) => headers['X-Community-Tour-Token'] === 'share' && url === 'https://tours.test/api/upload'));
});

test('a refused file fails at once with the server message', async () => {
    await assert.rejects(upload([answer(413, { message: 'This picture is too large.' })]), /too large/);
});

test('cancelling and being signed out stop the queue', async () => {
    const run = await runUploads({
        items: [{ id: 'a' }, { id: 'b' }, { id: 'c' }],
        concurrency: 1,
        upload: async () => { throw Object.assign(new Error('Signed out.'), { fatal: true }); },
    });
    assert.equal(run.failed.length, 3);

    const controller = new AbortController();
    controller.abort();
    const stopped = await runUploads({ items: [{ id: 'a' }], signal: controller.signal, upload: async () => ({}) });
    assert.equal(stopped.cancelled, true);
    assert.equal(stopped.results.size, 0);
});

test('files the server would refuse are named when they are added', () => {
    assert.match(checkUploadFile({ name: 'a.svg', size: 10 }), /type of file/);
    assert.match(checkUploadFile({ name: 'a.mp4', size: 65 * 1024 * 1024 }), /64 MB/);
    assert.equal(checkUploadFile({ name: 'IMG.JPG', size: 10 }), '');
});

test('photos left after a partly posted batch keep their visibility', () => {
    const meta = {
        'stop-10': { content: 'Hello', rating: 4, visibility: 'participants_only' },
        'stop-11': { content: 'Later', rating: 2, visibility: 'tour' },
    };
    const left = clearPostedText(meta, ['stop-10']);
    assert.deepEqual(left['stop-10'], { content: '', rating: 0, visibility: 'participants_only' });
    assert.deepEqual(left['stop-11'], meta['stop-11']);

    const [story] = planStories({ buckets: bucketsFor([photo(1)]), bucketMeta: left });
    assert.equal(story.visibility, 'participants_only');
});

test('phone panoramas are accepted, and a video without a type is still a video', () => {
    assert.equal(checkPictureSize({ width: 16382, height: 3800 }), '');
    assert.match(checkPictureSize({ width: 17000, height: 100 }), /too big/);
    assert.equal(isVideoFile({ name: 'clip.MOV', type: '' }), true);
    assert.equal(isVideoFile({ name: 'IMG.JPG', type: 'image/jpeg' }), false);
});

test('a photo moved out of a stop for participants is not posted publicly without a word', () => {
    const marked = { 'stop-10': { content: '', rating: 0, visibility: 'participants_only' } };
    const plan = files => planStories({ buckets: bucketsFor(files), bucketMeta: marked });
    const at = stopId => ({ manualStopId: stopId });

    assert.equal(describeMixedVisibility(plan([photo(1, at(10))]), marked), '');
    assert.equal(describeMixedVisibility(plan([photo(1, at(11))]), {}), '');
    assert.equal(
        describeMixedVisibility(plan([photo(1, at(10)), photo(2, at(11))]), marked),
        '1 story only for participants, and 1 story for everyone who can open the tour.'
    );
    assert.match(describeMixedVisibility(plan([photo(1, at(11))]), marked), /nothing will be posted there.*will see this story\.$/);
    assert.deepEqual(listPublicParts(plan([photo(1, at(10)), photo(2, at(11))])), ['2']);
});

test('nothing is uploaded or posted when the question before it is declined', async () => {
    for (const answers of [[false], [true, false]]) {
        const calls = [];
        const files = [photo(1)];
        const result = await submitBatch({
            getStories: () => planStories({ buckets: bucketsFor(files) }),
            approve: async () => answers.shift(),
            upload: async () => { calls.push('upload'); files[0] = { ...files[0], uploadedMedia: uploaded('1') }; return { failed: 0 }; },
            post: async () => { calls.push('post'); },
            onPosted: () => {},
        });
        assert.equal(result.declined, true);
        assert.ok(!calls.includes('post'));
    }
});

test('a photo without a point cannot be "on the map", so it still needs a place', () => {
    const buckets = bucketsFor([photo(1, { manualStopId: 0, lat: null, lng: null }), photo(2, { manualStopId: 0 })]);
    assert.deepEqual(buckets.unassigned.files.map(file => file.id), ['1']);
    assert.deepEqual(buckets.custom.files.map(file => file.id), ['2']);
});

test('a story without an answer from the site is not called unposted', () => {
    assert.match(explainFailedPost({ code: 'network_error', status: 0 }), /did not confirm your story/);
    assert.match(explainFailedPost({ status: 502 }, 'reply'), /did not confirm your reply/);
    assert.equal(explainFailedPost({ status: 403, message: 'No.' }), 'Your story was not posted. No.');
    assert.equal(explainFailedPost(new Error('Choose a place first.')), 'Your story was not posted. Choose a place first.');
});
