import React, { useMemo } from 'react';

import { useTourStore } from '../../store/tourStore';
import { getHeroImages } from '../../utils/mediaUtils';
import { shareBaseUrl } from '../../utils/shareUrl';
import { formatDistance } from '../../utils/tourUtils';
import InlineTitle from '../InlineTitle';
import LinkCopyMenu from '../LinkCopyMenu';
import HeroImages from '../stop/HeroImages';
import { __, _n, sprintf } from '../../i18n';
import ViewBar, { viewBarButton } from '../ui/ViewBar';

const HERO_IMAGE_LIMIT = 5;

export default function TourFullscreenHeader({ inlineEdit, onClose }) {
  const allStops = useTourStore((state) => state.allStops);
  const attributions = useTourStore((state) => state.attributions);
  const canEdit = useTourStore((state) => state.canEdit);
  const dayCount = useTourStore((state) => state.itinerary.length);
  const totalDistance = useTourStore((state) => state.totalDistance);
  const tourDetails = useTourStore((state) => state.tourDetails);
  const images = useMemo(
    () => getHeroImages(allStops, attributions, HERO_IMAGE_LIMIT),
    [allStops, attributions],
  );

  return (
    <>
      <ViewBar onBack={onClose} backLabel={__('Back to the map')}>
        <LinkCopyMenu
          buttonClassName={viewBarButton}
          iconClassName="text-lg"
          menuAlign="right"
          buildUrl={() => {
            const url = shareBaseUrl();
            url.searchParams.set('view', 'tour');
            return url;
          }}
        />
      </ViewBar>

      <div className="w-full lg:w-2/5 min-w-0 min-h-[40vh] lg:min-h-0 lg:h-full relative flex flex-col shrink-0 overflow-hidden lg:border-r lg:border-slate-200 z-10">
        <HeroImages images={images} alt="" fallbackIcon="map-location-dot" />
        <div className="pointer-events-none absolute inset-0 bg-gradient-to-t from-slate-900 via-slate-900/40 to-transparent" />

        <div className="relative z-10 mt-auto p-6 lg:p-10 flex flex-col">
          <p className="mb-3 text-base font-semibold text-white">
            {sprintf(_n('%d day', '%d days', dayCount), dayCount)}, {sprintf(_n('%d stop', '%d stops', allStops.length), allStops.length)}
            {totalDistance > 0 && (
              <>, {formatDistance(totalDistance, tourDetails?.route_mode === 'straight')}</>
            )}
          </p>
          <InlineTitle canEdit={canEdit} edit={inlineEdit} name={__('Tour title')} editLabel={__('Edit tour title')} title={tourDetails.name} />
        </div>
      </div>
    </>
  );
}
