import assert from 'node:assert/strict';
import test from 'node:test';

import { apiGet, apiGetPage, apiPost, apiPut } from '../src/api/client.js';

const json = (data, { status = 200, headers = {} } = {}) => new Response(JSON.stringify(data), {
  status,
  headers: { 'content-type': 'application/json', ...headers },
});
const staleNonce = () => json({ code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' }, { status: 403 });

const withServer = async (pageData, answer, run) => {
  const original = { window: globalThis.window, fetch: globalThis.fetch };
  const requests = [];
  globalThis.window = {
    communityTourData: { apiUrl: 'https://example.test/wp-json/community-tour/v1/', homeUrl: 'https://example.test/', ...pageData },
  };
  globalThis.fetch = async (url, options = {}) => {
    const headers = new Headers(options.headers);
    const request = {
      url: String(url),
      method: options.method || 'GET',
      nonce: headers.get('X-WP-Nonce'),
      token: headers.get('X-Community-Tour-Token'),
      body: options.body,
    };
    requests.push(request);
    return answer(request, requests.length);
  };
  try {
    return await run(requests, globalThis.window.communityTourData);
  } finally {
    Object.assign(globalThis, original);
  }
};

test('the share token goes with reads and writes, and never into an address', async () => {
  await withServer({ nonce: 'abc123', isLoggedIn: '1', shareToken: 'secret' }, () => json({ ok: true }), async (requests) => {
    await apiGet('tours/1');
    await apiPost('stops/2/stories', { content: 'Hello' });
    await apiPut('stories/3', { content: 'Hello' });
    assert.deepEqual(requests.map((request) => request.token), ['secret', 'secret', 'secret']);
    assert.ok(requests.every((request) => !request.url.includes('secret')));
  });
});

test('a cached page for anonymous visitors does not send its old nonce', async () => {
  await withServer({ nonce: 'old111', isLoggedIn: '' }, ({ nonce }) => (nonce ? staleNonce() : json([1])), async (requests) => {
    assert.deepEqual(await apiGet('tours/1/stories'), [1]);
    assert.equal(requests.length, 1);
  });
});

test('an expired nonce is renewed once and the post is sent again, whole', async () => {
  const answer = ({ nonce, url }) => {
    if (url.includes('admin-ajax.php')) return new Response('fresh99');
    return nonce === 'fresh99' ? json({ id: 5 }) : staleNonce();
  };
  await withServer({ nonce: 'old111', isLoggedIn: '1' }, answer, async (requests, pageData) => {
    assert.deepEqual(await apiPost('stops/2/stories', { content: 'Kept' }), { id: 5 });
    assert.equal(pageData.nonce, 'fresh99');
    assert.equal(requests.filter((request) => request.method === 'POST').at(-1).body, '{"content":"Kept"}');
  });
});

test('after a sign-out reading goes on, and a post is refused with an explanation', async () => {
  const answer = ({ nonce, url }) => {
    if (url.includes('admin-ajax.php')) return new Response('0', { status: 400 });
    return nonce ? staleNonce() : json([1]);
  };
  await withServer({ nonce: 'old111', isLoggedIn: '1' }, answer, async (requests) => {
    assert.deepEqual(await apiGet('tours/1/stories'), [1]);
    await assert.rejects(apiPost('stops/2/stories', { content: 'Kept' }), { code: 'signed_out', message: /signed out/ });
    assert.equal(requests.filter((request) => request.method === 'POST').length, 1);
  });
});

test('errors carry the message, status and code of the server', async () => {
  const refuse = () => json({ code: 'empty_story', message: 'Write something first.', data: { status: 400 } }, { status: 400 });
  await withServer({}, refuse, async () => {
    await assert.rejects(apiPost('stops/2/stories', {}), { message: 'Write something first.', status: 400, code: 'empty_story' });
  });
  await withServer({}, () => new Response('<h1>Bad gateway</h1>', { status: 502 }), async () => {
    await assert.rejects(apiGet('tours/1'), { status: 502, message: /502/ });
  });
  await withServer({}, () => { throw new TypeError('Failed to fetch'); }, async () => {
    await assert.rejects(apiGet('tours/1'), { status: 0, code: 'network_error', message: /could not be reached/ });
  });
});

test('query parameters survive plain permalinks', async () => {
  const pageData = { apiUrl: 'https://example.test/?rest_route=/community-tour/v1/' };
  await withServer(pageData, () => json([], { headers: { 'X-Community-Tour-Has-More': '1' } }), async (requests) => {
    assert.deepEqual(await apiGetPage('tours/1/stories?page=2&per_page=50'), { data: [], hasMore: true });
    assert.equal(requests[0].url, 'https://example.test/?rest_route=/community-tour/v1/tours/1/stories&page=2&per_page=50');
  });
});

test('a read that began before a change is not reused after it', async () => {
  let releaseRead;
  const answer = ({ method }, count) => {
    if (method === 'POST') return json({ ok: true });
    return count === 1 ? new Promise((resolve) => { releaseRead = () => resolve(json('before')); }) : json('after');
  };
  await withServer({}, answer, async () => {
    const before = apiGet('tours/1/stories');
    await apiPost('stories/3/like', {});
    assert.equal(await apiGet('tours/1/stories'), 'after');
    releaseRead();
    assert.equal(await before, 'before');
  });
});
