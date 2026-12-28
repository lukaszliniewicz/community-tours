import React, { useRef, useSyncExternalStore } from 'react';

import PinnedAnnouncement from '../../features/announcements/PinnedAnnouncement';
import { useTimelineHeight } from '../../features/map/useTimelineHeight';
import { useTourStore } from '../../store/tourStore';
import { formatDateTime } from '../../utils/dayDate';
import Icon from '../Icon';
import { __, sprintf } from '../../i18n';

const subscribe = (onChange) => {
  window.addEventListener('online', onChange);
  window.addEventListener('offline', onChange);
  return () => {
    window.removeEventListener('online', onChange);
    window.removeEventListener('offline', onChange);
  };
};
const readOnline = () => navigator.onLine;

/** Takes the place of the map while the tour is read from the copy on this device. */
export default function SavedCopyPanel({ layout }) {
  const savedAt = useTourStore((state) => state.savedAt);
  const setFullscreenTour = useTourStore((state) => state.setFullscreenTour);
  const setTourFullscreenTab = useTourStore((state) => state.setTourFullscreenTab);
  const isOnline = useSyncExternalStore(subscribe, readOnline);
  const ref = useRef(null);
  const timelineHeight = useTimelineHeight(ref, layout);

  return (
    <div ref={ref} style={{ bottom: timelineHeight }} className="absolute inset-x-0 top-0 flex flex-col overflow-y-auto bg-slate-200 px-4 pb-4 pt-20 md:pt-28">
      <PinnedAnnouncement className="mx-auto mb-4 max-w-md" />
      <section aria-label={__('Saved copy')} className="m-auto w-full max-w-md text-center">
        <h2 className="text-lg font-bold text-slate-800">{sprintf(__('Saved copy, %s'), formatDateTime(savedAt))}</h2>
        <p role="status" className="mt-1 text-sm text-slate-700">
          {isOnline
            ? __('The website did not answer when you opened the tour. There may be changes since then.')
            : __('You have no connection. There may be changes since then, and the map is missing.')}
        </p>
        <div className="mt-3 flex flex-wrap justify-center gap-2">
          <button
            type="button"
            onClick={() => {
              setTourFullscreenTab('itinerary');
              setFullscreenTour(true);
            }}
            className="flex min-h-11 items-center rounded-full bg-indigo-600 px-5 text-sm font-bold text-white transition-colors hover:bg-indigo-700"
          >
            <Icon name="calendar" className="mr-2" /> {__('Whole itinerary')}
          </button>
          <button type="button" onClick={() => window.location.reload()} className="flex min-h-11 items-center rounded-full border border-slate-300 bg-white px-5 text-sm font-bold text-slate-700 transition-colors hover:bg-slate-100">
            <Icon name="rotate-right" className="mr-2" /> {__('Try to connect')}
          </button>
        </div>
      </section>
    </div>
  );
}
