import React, { useMemo, useState } from 'react';

import { useTourStore } from '../../store/tourStore';
import { getUniqueStopImageUrls, isVideoUrl, splitImageUrls } from '../../utils/mediaUtils';
import Attribution from '../Attribution';
import Icon from '../Icon';
import { __ } from '../../i18n';

export default function AppLoadingScreen({ showLoading, fadeLoading }) {
  const progress = useTourStore((state) => state.progress);
  const tourDetails = useTourStore((state) => state.tourDetails);
  const allStops = useTourStore((state) => state.allStops);
  const attributions = useTourStore((state) => state.attributions);
  const [isIconMissing, setIsIconMissing] = useState(false);
  const loadingStopImages = useMemo(
    () => getUniqueStopImageUrls(allStops, 5),
    [allStops],
  );

  if (!showLoading && fadeLoading) return null;

  const chosenUrls = splitImageUrls(tourDetails?.loading_bg_url);
  const backgroundUrls = chosenUrls.length > 0 ? chosenUrls : loadingStopImages;

  return (
    <div className={`fixed inset-0 z-[9999] bg-slate-900 flex flex-col items-center justify-center transition-opacity duration-700 overflow-hidden ${fadeLoading ? 'opacity-0' : 'opacity-100'}`}>
      <div className={`absolute inset-0 z-0 transition-opacity duration-500 ${tourDetails ? 'opacity-100' : 'opacity-0'}`}>
        {isVideoUrl(backgroundUrls[0]) ? (
          <video autoPlay muted playsInline className="w-full h-full object-cover opacity-60">
            <source src={backgroundUrls[0]} />
          </video>
        ) : backgroundUrls.length > 0 ? (
          backgroundUrls.map((url, index, urls) => (
            <div
              key={`${url}-${index}`}
              className={`absolute inset-0 w-full h-full ${urls.length > 1 ? 'animate-slideshow' : ''}`}
              style={urls.length > 1
                ? { animationDelay: `${index * 4}s`, opacity: 0 }
                : {}}
            >
              <img
                src={url}
                alt=""
                onError={(event) => { event.currentTarget.style.visibility = 'hidden'; }}
                className="w-full h-full object-cover opacity-60"
              />
              <Attribution url={url} attributions={attributions} />
            </div>
          ))
        ) : (
          <div className="absolute inset-0 w-full h-full bg-slate-900 flex items-center justify-center">
            <Icon name="map-location-dot" className="text-[150px] text-slate-800 opacity-50" />
          </div>
        )}
      </div>
      <div role="status" className="relative z-10 flex flex-col items-center justify-center bg-slate-900/40 backdrop-blur-xl border border-white/10 p-12 rounded-full shadow-[0_0_50px_rgba(0,0,0,0.5)] w-80 h-80">
        {tourDetails ? (
          tourDetails.loading_icon_url === 'none' ? null : (
            tourDetails.loading_icon_url && !isIconMissing ? (
              <img
                src={tourDetails.loading_icon_url}
                alt=""
                onError={() => setIsIconMissing(true)}
                className="w-20 h-20 object-contain drop-shadow-[0_0_15px_rgba(255,255,255,0.4)] animate-pulse mb-6"
              />
            ) : (
              <Icon name="map-location-dot" className="mb-6 animate-pulse text-7xl text-white drop-shadow-[0_0_15px_rgba(255,255,255,0.4)]" />
            )
          )
        ) : (
          <Icon name="map-location-dot" className="mb-6 animate-pulse text-7xl text-white/50" />
        )}
        <h2 className="text-white text-lg font-bold mb-5 text-center leading-tight line-clamp-3">
          {tourDetails?.name || __('Loading the tour…')}
        </h2>
        <div className="w-48 h-1.5 bg-slate-800/80 rounded-full overflow-hidden shadow-inner">
          <div
            className="h-full bg-red-500 transition-all duration-300 ease-out"
            style={{ width: `${progress}%` }}
          />
        </div>
        {tourDetails && <p className="mt-4 text-sm text-slate-300">{__('Loading the tour…')}</p>}
      </div>
    </div>
  );
}

