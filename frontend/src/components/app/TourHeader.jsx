import React from 'react';

import PinnedAnnouncement from '../../features/announcements/PinnedAnnouncement';
import { useTourStore } from '../../store/tourStore';
import { formatDistance } from '../../utils/tourUtils';
import { shareBaseUrl } from '../../utils/shareUrl';
import Icon from '../Icon';
import LinkCopyMenu from '../LinkCopyMenu';
import { useShowToday } from './useShowToday';
import { useTourSharing } from './useTourSharing';
import { __, _n, sprintf } from '../../i18n';

export default function TourHeader({
  layout,
  onShare,
  onOpenCreator,
  showLoading,
}) {
  const activeStep = useTourStore((state) => state.activeStep);
  const allStops = useTourStore((state) => state.allStops);
  const canEdit = useTourStore((state) => state.canEdit);
  const filteredStops = useTourStore((state) => state.filteredStops);
  const itinerary = useTourStore((state) => state.itinerary);
  const stopTypeFilter = useTourStore((state) => state.stopTypeFilter);
  const savedAt = useTourStore((state) => state.savedAt);
  const setFullscreenTour = useTourStore((state) => state.setFullscreenTour);
  const totalDistance = useTourStore((state) => state.totalDistance);
  const tourDetails = useTourStore((state) => state.tourDetails);
  const visibleStopCount = stopTypeFilter === 'all'
    ? allStops.length
    : filteredStops.length;
  const { canShareStories, canShareTour } = useTourSharing();
  const showToday = useShowToday();
  // A phone has no room for these beside the card of a stop. Its menu has them too.
  const isCardOpen = layout === 'map-only' && activeStep !== null && activeStep !== undefined;

  const summary = [
    sprintf(_n('%d day', '%d days', itinerary.length), itinerary.length),
    sprintf(_n('%d stop', '%d stops', visibleStopCount), visibleStopCount),
  ].join(', ');
  const pill = 'pointer-events-auto inline-flex min-h-11 items-center rounded-full border border-white/50 bg-white/95 px-4 text-sm font-bold text-slate-800 shadow-lg transition-colors hover:bg-white';

  return (
    <div className={`absolute inset-x-4 top-4 z-[99999] flex flex-col items-start gap-2 pointer-events-none transition-opacity duration-700 md:left-6 md:right-auto md:top-6 md:max-w-[min(28rem,calc(100vw-30rem))] ${showLoading ? 'opacity-0' : 'opacity-100'}`}>
      <button
        type="button"
        onClick={() => setFullscreenTour(true)}
        className="pointer-events-auto w-[calc(100%-10.5rem)] min-w-0 rounded-2xl border border-white/50 bg-white/95 px-4 py-2 text-left shadow-lg transition-colors hover:bg-white md:w-fit"
      >
        <h1 className="truncate text-sm font-bold leading-tight text-slate-800 md:line-clamp-2 md:whitespace-normal md:text-2xl">
          {tourDetails?.name || __('Tour')}
        </h1>
        <span className="mt-0.5 flex items-center text-xs font-semibold text-slate-600 md:mt-1 md:text-sm">
          <span className="truncate">
            {summary}
            {totalDistance > 0 && (
              <span className="hidden md:inline">, {formatDistance(totalDistance, tourDetails?.route_mode === 'straight')}</span>
            )}
          </span>
          <Icon name="circle-info" className="ml-1.5 shrink-0 text-indigo-600" />
        </span>
      </button>
      <div className={`flex w-max gap-2 ${isCardOpen ? 'max-md:hidden' : ''}`}>
        {showToday && (
          <button type="button" onClick={showToday} className={pill}>
            <Icon name="calendar-day" className="mr-2 text-indigo-600" /> {__('Today')}
          </button>
        )}
        {/* With one thing to share there is nothing to choose. */}
        {canShareTour && !canShareStories && (
          <LinkCopyMenu accessOnly buildUrl={() => shareBaseUrl()} buttonClassName={pill} iconClassName="mr-2 text-indigo-600" buttonLabel={__('Share')} />
        )}
        {canShareTour && canShareStories && (
          <button type="button" onClick={onShare} className={pill}>
            <Icon name="share-nodes" className="mr-2 text-indigo-600" /> {__('Share')}
          </button>
        )}
        {canEdit && (
          <button type="button" onClick={onOpenCreator} className={`${pill} max-md:hidden`}>
            <Icon name="pen-to-square" className="mr-2 text-indigo-600" /> {__('Edit this tour')}
          </button>
        )}
      </div>
      {!savedAt && layout !== 'slideshow' && <PinnedAnnouncement className={isCardOpen ? 'max-md:hidden' : ''} />}
    </div>
  );
}
