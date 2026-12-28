import assert from 'node:assert/strict';
import test from 'node:test';

import { shareLink } from '../src/utils/shareLink.js';

/** A browser reduced to what sharing touches. */
function browser({ touch, share }) {
    const log = [];
    globalThis.window = {
        isSecureContext: true,
        matchMedia: () => ({ matches: touch }),
        prompt: () => { log.push('prompt'); return ''; },
    };
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: {
            clipboard: { writeText: async text => { log.push(`copied ${text}`); } },
            ...(share ? { share: async data => { log.push(data); await share(); } } : {}),
        },
    });
    return log;
}
const refuse = name => () => { throw Object.assign(new Error(name), { name }); };
const link = 'https://tours.test/tour/?stop=3';

test('a phone opens its share sheet, a computer copies', async () => {
    const phone = browser({ touch: true, share: () => {} });
    assert.equal(await shareLink(Promise.resolve(link), 'Garden, Spring tour'), 'shared');
    assert.deepEqual(phone, [{ title: 'Garden, Spring tour', url: link }]);

    for (const options of [{ touch: false, share: () => {} }, { touch: true }]) {
        const log = browser(options);
        assert.equal(await shareLink(Promise.resolve(link)), 'copied');
        assert.deepEqual(log, [`copied ${link}`]);
    }
});

test('closing the share sheet copies nothing, and a refused one falls back to copying', async () => {
    const closed = browser({ touch: true, share: refuse('AbortError') });
    assert.equal(await shareLink(link), 'cancelled');
    assert.equal(closed.length, 1);

    const late = browser({ touch: true, share: refuse('NotAllowedError') });
    assert.equal(await shareLink(link), 'copied');
    assert.equal(late.at(-1), `copied ${link}`);
});

test('a link that could not be made is reported, not shared', async () => {
    const log = browser({ touch: true, share: () => {} });
    await assert.rejects(shareLink(Promise.reject(new Error('Access links are not available.'))), /not available/);
    assert.deepEqual(log, []);
});
