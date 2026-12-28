export const NOTIFICATION_KEYS = ['notify_announcements', 'notify_new_story', 'notify_mentions', 'notify_likes'];

/** Loads and saves the preferences; nothing is saved unless loading worked. */
export function createNotificationSettings({ get, put }) {
  let loaded = false;

  return {
    async load() {
      loaded = false;
      const data = await get('users/me/settings');
      if (!data || typeof data !== 'object') throw new Error('The preferences could not be read.');
      loaded = true;
      return Object.fromEntries(
        NOTIFICATION_KEYS.map((key) => [key, Number(data[key] ?? 1) ? 1 : 0]),
      );
    },
    async save(settings) {
      if (!loaded || !settings) throw new Error('Your preferences have not loaded, so nothing was changed.');
      await put('users/me/settings', settings);
    },
  };
}
