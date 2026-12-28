import assert from 'node:assert/strict';
import test from 'node:test';

import { disablePush, syncPushSubscription } from '../src/components/app/pushAlerts.js';
import { htmlToPlainLines, plainLinesToHtml } from '../src/utils/htmlSafety.js';

const createBrowser = (permission = 'granted') => {
  const stored = new Map();
  const browser = { requests: [], subscription: null, created: 0 };
  const createSubscription = () => {
    browser.created += 1;
    const endpoint = `https://push.test/${browser.created}`;
    return {
      endpoint,
      toJSON: () => ({ endpoint }),
      unsubscribe: async () => { browser.subscription = null; },
    };
  };
  browser.registration = {
    active: {},
    pushManager: {
      getSubscription: async () => browser.subscription,
      subscribe: async () => { browser.subscription = createSubscription(); return browser.subscription; },
    },
  };
  globalThis.window = {
    communityTourData: { pwaEnabled: 1, vapidPublicKey: 'AAAA', apiUrl: 'https://tours.test/api/', nonce: 'n', userId: 5, isLoggedIn: 1 },
    PushManager: class {},
    Notification: { permission },
    atob: globalThis.atob,
    localStorage: {
      getItem: (key) => stored.get(key) ?? null,
      setItem: (key, value) => stored.set(key, value),
      removeItem: (key) => stored.delete(key),
    },
  };
  Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: { serviceWorker: { getRegistration: async () => browser.registration, ready: Promise.resolve(browser.registration) } },
  });
  globalThis.fetch = async (_url, { body }) => {
    browser.requests.push(JSON.parse(body));
    return new Response('{}');
  };
  return browser;
};

test('alerts stop after signing out and return only for the same person', async (t) => {
  const { fetch, window } = globalThis;
  const navigatorProperty = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
  t.after(() => {
    Object.assign(globalThis, { fetch, window });
    if (navigatorProperty) Object.defineProperty(globalThis, 'navigator', navigatorProperty);
  });
  const browser = createBrowser();
  await browser.registration.pushManager.subscribe();
  await syncPushSubscription(browser.registration, 5);
  assert.deepEqual(browser.requests, [{ endpoint: 'https://push.test/1' }]);
  await syncPushSubscription(browser.registration, 5);
  assert.equal(browser.requests.length, 1, 'the server is told once');

  await syncPushSubscription(browser.registration, 0);
  assert.equal(browser.subscription, null);
  await syncPushSubscription(browser.registration, 6);
  assert.equal(browser.subscription, null, 'somebody else gets no alerts without asking');
  await syncPushSubscription(browser.registration, 5);
  assert.equal(browser.requests.at(-1).endpoint, 'https://push.test/2');

  await disablePush();
  assert.deepEqual(browser.requests.at(-1), { action: 'unsubscribe', endpoint: 'https://push.test/2' });
  await syncPushSubscription(browser.registration, 5);
  assert.equal(browser.subscription, null, 'alerts that were turned off stay off');
});

test('a story can be edited as plain text when the editor cannot load', () => {
  assert.equal(htmlToPlainLines('<p>One &amp; two</p><p>Three<br>four</p>'), 'One & two\nThree\nfour');
  assert.equal(plainLinesToHtml('One & two\n<b>Three</b>'), '<p>One &amp; two</p><p>&lt;b&gt;Three&lt;/b&gt;</p>');
  assert.equal(plainLinesToHtml('  \n '), '');
  assert.equal(htmlToPlainLines(plainLinesToHtml('First\n\nSecond')), 'First\n\nSecond');
});
