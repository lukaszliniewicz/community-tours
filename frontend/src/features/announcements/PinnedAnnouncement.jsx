import React, { useEffect, useState } from 'react';

import Icon from '../../components/Icon';
import { useTourStore } from '../../store/tourStore';
import { formatDateTime } from '../../utils/dayDate';
import { hide, isPinned, readHidden } from './announcements';
import { __, _n, sprintf } from '../../i18n';

/** What the organisers want everybody to see first. It opens the list, and can be closed on this device. */
export default function PinnedAnnouncement({ className = '' }) {
  const announcements = useTourStore((state) => state.tourDetails?.announcements);
  const setFullscreenTour = useTourStore((state) => state.setFullscreenTour);
  const setTourFullscreenTab = useTourStore((state) => state.setTourFullscreenTab);
  const [hidden, setHidden] = useState(readHidden);
  const [now, setNow] = useState(Date.now);

  // One that ends while the tour is open leaves by itself.
  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 60_000);
    return () => clearInterval(timer);
  }, []);

  const pinned = (announcements || []).filter((item) => isPinned(item, now) && !hidden.includes(item.id));
  const [latest] = pinned;
  const others = pinned.length - 1;

  return (
    <div aria-live="polite" className={`w-full ${className}`}>
      {latest && (
        <section aria-label={__('Announcement')} className="pointer-events-auto flex w-full items-start rounded-2xl border border-amber-400 bg-amber-100 text-left text-slate-900 shadow-lg md:max-w-md">
          <button
            type="button"
            onClick={() => {
              setTourFullscreenTab('overview');
              setFullscreenTour(true);
            }}
            className="flex min-w-0 flex-1 gap-3 rounded-l-2xl py-3 pl-4 text-left"
          >
            <Icon name="bullhorn" className="mt-0.5 shrink-0 text-lg text-amber-800" />
            <span className="min-w-0">
              <span className="line-clamp-3 whitespace-pre-line break-words text-base font-bold leading-snug md:line-clamp-4">{latest.message}</span>
              <span className="mt-1 block text-sm text-slate-700">
                {[latest.author_name, formatDateTime(latest.created_at)].filter(Boolean).join(', ')}
                {others > 0 && <span className="block font-bold text-indigo-800">{sprintf(_n('%d more', '%d more', others), others)}</span>}
              </span>
            </span>
          </button>
          <button
            type="button"
            onClick={() => setHidden(hide(latest.id))}
            aria-label={__('Close this announcement')}
            title={__('Close')}
            className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-slate-700 transition-colors hover:bg-amber-200"
          >
            <Icon name="xmark" className="text-lg" />
          </button>
        </section>
      )}
    </div>
  );
}
