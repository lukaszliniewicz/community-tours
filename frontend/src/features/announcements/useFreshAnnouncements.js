import { useEffect } from 'react';

import { useTourStore } from '../../store/tourStore';

const MIN_INTERVAL_MS = 60_000;

/** A tour that stayed open in the background asks again when somebody returns to it, or to an alert about it. */
export function useFreshAnnouncements() {
  const isFromSite = useTourStore((state) => Boolean(state.tourDetails) && !state.savedAt);
  const loadAnnouncements = useTourStore((state) => state.loadAnnouncements);

  useEffect(() => {
    if (!isFromSite) return undefined;
    let askedAt = Date.now();
    const refresh = () => {
      if (document.visibilityState !== 'visible' || Date.now() - askedAt < MIN_INTERVAL_MS) return;
      askedAt = Date.now();
      void loadAnnouncements();
    };
    document.addEventListener('visibilitychange', refresh);
    return () => document.removeEventListener('visibilitychange', refresh);
  }, [isFromSite, loadAnnouncements]);
}
