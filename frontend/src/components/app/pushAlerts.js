import { apiPost } from '../../api/client';
import { __ } from '../../i18n';

// Whose alerts this browser receives, as "user id:subscription address".
const OWNER_KEY = 'community-tour-push-owner';

const vapidKey = () => String(window.communityTourData?.vapidPublicKey || '').trim();

export const isPushAvailable = () => (
  Number(window.communityTourData?.pwaEnabled) === 1
  && Boolean(vapidKey())
  && Boolean(navigator.serviceWorker)
  && 'PushManager' in window
  && 'Notification' in window
);

const decodeKey = (value) => {
  const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
  const raw = window.atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, '='));
  return Uint8Array.from(raw, (character) => character.charCodeAt(0));
};

const getRegistration = async () => {
  const scope = window.communityTourData?.pwaScope || window.communityTourData?.homeUrl;
  const registration = await navigator.serviceWorker.getRegistration(scope);
  if (!registration) throw new Error(__('Alerts are not ready yet. Reload the page and try again.'));
  return registration.active ? registration : navigator.serviceWorker.ready;
};

const subscribe = (registration) => registration.pushManager.subscribe({
  userVisibleOnly: true,
  applicationServerKey: decodeKey(vapidKey()),
});

const saveSubscription = async (subscription, userId) => {
  await apiPost('push/subscribe', subscription.toJSON());
  window.localStorage.setItem(OWNER_KEY, `${userId}:${subscription.endpoint}`);
};

export async function getPushSubscription() {
  const registration = await getRegistration();
  return registration.pushManager.getSubscription();
}

export async function enablePush() {
  // Asked first, while the browser still counts this as the user's tap.
  if (await window.Notification.requestPermission() !== 'granted') {
    throw new Error(__('Notifications are blocked for this site. Allow them in your browser settings, then try again.'));
  }
  const subscription = await subscribe(await getRegistration());
  try {
    await saveSubscription(subscription, Number(window.communityTourData?.userId) || 0);
  } catch (error) {
    await subscription.unsubscribe();
    throw error;
  }
}

export async function disablePush() {
  const subscription = await getPushSubscription();
  window.localStorage.removeItem(OWNER_KEY);
  if (!subscription) return;
  const { endpoint } = subscription;
  await subscription.unsubscribe();
  // Without this the site finds out at the next alert, so a failure is harmless.
  await apiPost('push/subscribe', { action: 'unsubscribe', endpoint }).catch(() => {});
}

/**
 * Alerts name people and places, so they belong to whoever is signed in. They
 * stop on this device after signing out and return when the same person signs
 * in again. Another account that signs in here takes the subscription over.
 */
export async function syncPushSubscription(registration, userId) {
  if (!isPushAvailable() || !registration.pushManager) return;
  let subscription = await registration.pushManager.getSubscription();
  if (!userId) {
    await subscription?.unsubscribe();
    return;
  }

  const owner = window.localStorage.getItem(OWNER_KEY) || '';
  if (!subscription && owner.startsWith(`${userId}:`) && window.Notification.permission === 'granted') {
    const isActive = registration.active || await navigator.serviceWorker.ready;
    subscription = isActive && await subscribe(registration);
  }
  if (!subscription || owner === `${userId}:${subscription.endpoint}`) return;
  await saveSubscription(subscription, userId);
}
