import React from 'react';

import Icon from '../../components/Icon';
import { formatDayDate } from '../../utils/dayDate';
import { getStopPrimaryImageUrl } from '../../utils/mediaUtils';
import {
  formatStopTime,
  getStopAddress,
  getStopLocationDetail,
  STOP_ARCHETYPES,
} from '../../utils/tourUtils';
import { __, sprintf, withElements } from '../../i18n';

const getStopDayMeta = (item, dayById) => {
  const day = dayById?.get(parseInt(item?.day_id, 10));
  if (!day) return '';
  const dayLabel = day.day_number ? sprintf(__('Day %s'), day.day_number) : '';
  const dayContext = formatDayDate(day, dayLabel) || day.title || '';
  return [dayLabel, dayContext].filter(Boolean).join(', ');
};

export default function StopMapCard({
  item,
  groupStops = [],
  setActiveStep,
  setStoryModalItem,
  canOpenStories,
  storyCount,
  loadingStories,
  setFullscreenStop,
  formatTextWithMentions,
  dayById,
  onClose,
}) {
  if (!item) return null;

  const dayMeta = getStopDayMeta(item, dayById);
  const timeMeta = formatStopTime(item.start_time, item.end_time, item.time_string);
  const placeSummary = [getStopLocationDetail(item), getStopAddress(item)]
    .filter(Boolean)
    .join(' · ');
  const primaryImageUrl = getStopPrimaryImageUrl(item, 'card');

  return (
    <div className="ct-native-map-popup-card relative overflow-hidden rounded-2xl border border-white/50 bg-white/95 shadow-[0_8px_30px_rgb(0,0,0,0.16)] backdrop-blur-xl w-[min(300px,calc(100vw-3rem))] sm:w-[450px]">
      {onClose && (
        <button
          type="button"
          onClick={onClose}
          aria-label={__('Close')}
          title={__('Close')}
          className="absolute right-1.5 top-1.5 z-20 flex h-11 w-11 items-center justify-center rounded-full bg-slate-900/75 text-white hover:bg-slate-900"
        >
          <Icon name="xmark" className="text-lg" />
        </button>
      )}
      {groupStops.length > 1 && (
        <div className="flex max-w-full gap-1 overflow-x-auto border-b border-slate-100 bg-slate-50/95 py-2 pl-2 pr-14">
          {groupStops.map((stop) => (
            <button
              key={stop.id}
              type="button"
              onClick={() => setActiveStep(stop.id)}
              aria-current={String(stop.id) === String(item.id) || undefined}
              className={`h-11 min-w-11 shrink-0 rounded-full px-3 text-sm font-bold transition-colors ${
                String(stop.id) === String(item.id)
                  ? 'bg-indigo-600 text-white'
                  : 'bg-white text-slate-600 hover:bg-indigo-50 hover:text-indigo-700'
              }`}
            >
              {stop.marker_label || stop.sort_order || stop.title}
            </button>
          ))}
        </div>
      )}
      <div className="flex flex-col sm:flex-row">
        <button
          type="button"
          className="group relative flex h-28 shrink-0 cursor-pointer items-center justify-center overflow-hidden bg-slate-200 text-left sm:h-auto sm:w-2/5"
          onClick={() => setFullscreenStop(item)}
          aria-label={item.title ? sprintf(__('Open %s details'), item.title) : __('Open stop details')}
        >
          {primaryImageUrl ? (
            <img
              src={primaryImageUrl}
              className="absolute inset-0 h-full w-full object-cover transition-transform duration-500 group-hover:scale-105"
              alt=""
              loading="lazy"
              decoding="async"
            />
          ) : (
            <Icon
              name={STOP_ARCHETYPES[item.type]?.icon || 'image'}
              className="text-5xl text-slate-600 opacity-50"
            />
          )}
          <span className="absolute inset-0 bg-gradient-to-t from-slate-900/90 to-transparent pointer-events-none sm:bg-gradient-to-r sm:from-slate-900/30 sm:to-transparent" />
          <span className="absolute inset-x-4 bottom-3 line-clamp-2 text-lg font-bold leading-tight text-white drop-shadow-md sm:hidden">
            {item.title}
          </span>
        </button>
        <div className="flex flex-col justify-center p-4 sm:w-3/5 sm:p-5">
          {(dayMeta || timeMeta) && (
            <div className={`mb-1 flex min-w-0 max-w-full items-start text-sm font-bold text-indigo-700 ${groupStops.length > 1 ? '' : 'sm:pr-8'}`}>
              <Icon name="calendar-days" className="mr-1 mt-0.5 shrink-0" />
              {[dayMeta, timeMeta].filter(Boolean).join(', ')}
            </div>
          )}
          <button
            type="button"
            className="mb-1 hidden w-fit text-left text-lg font-extrabold leading-tight text-slate-800 transition-colors hover:text-indigo-600 sm:block"
            onClick={() => setFullscreenStop(item)}
          >
            {item.title}
          </button>
          {placeSummary && (
            <div className="mb-2 flex items-start text-sm text-slate-600">
              <Icon name="map-pin" className="mr-1.5 mt-0.5 text-slate-600" />
              {placeSummary}
            </div>
          )}
          {item.desc && (
            <div
              className="rich-text-content line-clamp-2 text-sm leading-relaxed text-slate-700 sm:line-clamp-4"
              dangerouslySetInnerHTML={{
                __html: formatTextWithMentions(item.desc, item.mentions),
              }}
            />
          )}
          <div className="mt-3 flex gap-2">
            <button
              type="button"
              onClick={() => setFullscreenStop(item)}
              className="flex min-h-11 flex-1 items-center justify-center whitespace-nowrap rounded-lg bg-indigo-600 px-2 text-sm font-bold text-white hover:bg-indigo-700"
            >
              {__('Open stop')}
            </button>
            {canOpenStories && (
              <button
                type="button"
                onClick={() => setStoryModalItem(item)}
                className="flex min-h-11 flex-1 items-center justify-center whitespace-nowrap rounded-lg border border-indigo-200 bg-indigo-50 px-2 text-sm font-bold text-indigo-800 hover:bg-indigo-100"
              >
                {sprintf(__('Stories (%s)'), loadingStories ? '…' : storyCount)}
              </button>
            )}
            {item.gmaps && (
              <a
                href={item.gmaps}
                target="_blank"
                rel="noreferrer"
                aria-label={__('Google Maps')}
                title={__('Google Maps')}
                className="flex min-h-11 shrink-0 items-center justify-center whitespace-nowrap rounded-lg border border-slate-300 bg-white px-3 text-sm font-bold text-slate-700 hover:bg-slate-100 sm:flex-1 sm:px-2"
              >
                <Icon name="map-location-dot" className="mr-1.5 hidden sm:inline" /> <span className="mr-1 hidden sm:inline">Google</span>Maps
              </a>
            )}
          </div>
        </div>
      </div>
    </div>
  );
}
