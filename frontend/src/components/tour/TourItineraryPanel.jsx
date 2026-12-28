import React, { useEffect, useMemo, useRef, useState } from 'react';

import { apiDownload, saveBlob } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import { getCalendarOffer } from '../../features/calendar/calendar';
import { useTourStore } from '../../store/tourStore';
import { formatDayDate } from '../../utils/dayDate';
import { idsMatch } from '../../utils/idUtils';
import { buildCalendarFile, buildGpxFile, hasCalendarDates } from '../../utils/itineraryFiles';
import { shareBaseUrl } from '../../utils/shareUrl';
import { pressable } from '../../utils/keyboard';
import {
  TRANSIT_MODES,
  formatDistance,
  formatStopTime,
  getCurrentStopForTour,
  getStopAddress,
  getStopLocationDetail,
} from '../../utils/tourUtils';
import { getStopPrimaryImageUrl } from '../../utils/mediaUtils';
import Icon from '../Icon';
import { useDialog } from '../ui/useDialog';
import { getStopTextClass } from '../../utils/stopColor';
import { __, sprintf } from '../../i18n';

/** The server prepares these. */
const DOCUMENTS = [
  { format: 'pdf', mode: 'visual', icon: 'file-pdf', label: __('Print with pictures (PDF)') },
  { format: 'pdf', mode: 'compact', icon: 'file-pdf', label: __('Print without pictures (PDF)') },
  { format: 'text', mode: '', icon: 'file-lines', label: __('Plain text') },
];

/** The browser makes these from what is on screen, also without a connection. */
const FILES = {
  calendar: {
    icon: 'calendar',
    label: __('Calendar file (ICS)'),
    extension: 'ics',
    type: 'text/calendar;charset=utf-8',
    build: ({ isLoggedIn, itinerary, tourDetails }) => {
      const pageUrl = shareBaseUrl();
      const { shareToken } = window.communityTourData || {};
      // Whoever came with a share link needs it for the links in the calendar as well.
      if (shareToken && !isLoggedIn) pageUrl.searchParams.set('token', shareToken);
      return buildCalendarFile({ itinerary, pageUrl: pageUrl.href, tour: tourDetails });
    },
  },
  gpx: {
    icon: 'map-pin',
    label: __('Stops for a map app (GPX)'),
    extension: 'gpx',
    type: 'application/gpx+xml',
    build: ({ allStops, tourDetails }) => buildGpxFile({ stops: allStops, tour: tourDetails }),
  },
};

function ExportMenu() {
  const calendarOffer = useTourStore(getCalendarOffer);
  const itinerary = useTourStore((state) => state.itinerary);
  const savedAt = useTourStore((state) => state.savedAt);
  const setShowCalendarDialog = useTourStore((state) => state.setShowCalendarDialog);
  const tourId = useTourStore((state) => state.tourDetails.id);
  const { addToast } = useToast();
  const [isOpen, setIsOpen] = useState(false);
  const [isExporting, setIsExporting] = useState(false);
  const menuRef = useRef(null);
  const close = () => setIsOpen(false);
  useDialog(menuRef, close, { open: isOpen });

  const download = async ({ format, mode }) => {
    close();
    setIsExporting(true);
    try {
      const query = new URLSearchParams({ format, ...(mode ? { mode } : {}) });
      await apiDownload(`tours/${tourId}/export-doc?${query}`, {
        fallbackFilename: `tour-${tourId}.${format === 'pdf' ? 'pdf' : 'txt'}`,
      });
    } catch (error) {
      addToast(sprintf(__('The itinerary could not be downloaded. %s'), error.message), 'error');
    } finally {
      setIsExporting(false);
    }
  };

  const saveFile = ({ build, extension, type }) => {
    close();
    const state = useTourStore.getState();
    saveBlob(new Blob([build(state)], { type }), `${state.tourDetails.slug || `tour-${tourId}`}.${extension}`);
  };
  // A calendar needs dates, and the server cannot prepare a document without a connection.
  const choices = [
    ...(calendarOffer ? [{
      icon: 'calendar-plus',
      label: __('Add to my calendar'),
      onClick: () => {
        close();
        setShowCalendarDialog(true);
      },
    }] : []),
    ...(savedAt ? [] : DOCUMENTS.map((choice) => ({ ...choice, onClick: () => download(choice) }))),
    ...[hasCalendarDates(itinerary) && FILES.calendar, FILES.gpx]
      .filter(Boolean)
      .map((choice) => ({ ...choice, onClick: () => saveFile(choice) })),
  ];

  return (
    <div className="relative">
      <button
        type="button"
        aria-haspopup="menu"
        aria-expanded={isOpen}
        disabled={isExporting}
        onClick={() => setIsOpen(!isOpen)}
        className="flex min-h-11 items-center rounded-lg border border-slate-200 bg-white px-4 text-sm font-bold text-slate-700 shadow-sm transition-colors hover:bg-slate-50 disabled:opacity-60"
      >
        <Icon name={isExporting ? 'circle-notch' : 'download'} className={`mr-2 ${isExporting ? 'animate-spin' : ''}`} />
        {isExporting ? __('Preparing...') : __('Download')}
      </button>
      {isOpen && (
        <>
          <div className="fixed inset-0 z-40" onClick={close} />
          <div ref={menuRef} role="menu" aria-label={__('Download')} tabIndex={-1} className="absolute right-0 z-50 mt-2 w-64 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xl outline-none">
            {choices.map((choice) => (
              <button
                key={choice.label}
                type="button"
                role="menuitem"
                onClick={choice.onClick}
                className="block min-h-11 w-full px-4 text-left text-sm font-bold text-slate-700 transition-colors hover:bg-indigo-50 hover:text-indigo-700"
              >
                <Icon name={choice.icon} className="mr-2 text-slate-600" /> {choice.label}
              </button>
            ))}
          </div>
        </>
      )}
    </div>
  );
}

function TransitToNext({ stop }) {
  const transit = stop.transit_to_next;
  if (transit?.enabled) {
    return (
      <div className="flex items-start ml-0 sm:ml-4 my-2 relative">
        <div className="hidden sm:block w-1 h-full bg-slate-200 absolute left-[9px] top-0 -z-10 rounded-full" />
        <div className="ml-0 sm:ml-10 bg-slate-50 border border-slate-200 rounded-xl p-3 w-full shadow-sm text-sm">
          <div className="flex items-center text-slate-700 font-bold mb-1">
            <div className="w-6 h-6 rounded-full bg-slate-200 flex items-center justify-center mr-2 shadow-sm shrink-0 text-slate-600">
              <Icon
                name={TRANSIT_MODES[transit.mode]?.icon || 'arrow-right'}
                className="text-xs"
              />
            </div>
            <span>{TRANSIT_MODES[transit.mode]?.label || __('Transit')}</span>
            {transit.duration && (
              <span className="ml-auto text-slate-700 bg-slate-200/60 px-2 py-0.5 rounded-md text-xs">
                {transit.duration}
              </span>
            )}
          </div>
          {(transit.provider || transit.identifier) && (
            <div className="ml-8 text-sm text-slate-600 mb-1">
              {transit.provider} {transit.identifier}
            </div>
          )}
          {transit.notes && (
            <div className="ml-8 text-sm text-slate-600 mt-1.5">
              {transit.notes}
            </div>
          )}
        </div>
      </div>
    );
  }

  if (stop.distanceToNext > 0.05) {
    return (
      <div className="flex items-center ml-9 my-1 h-8">
        <div className="w-0.5 h-full bg-slate-200" />
        <div className="ml-4 text-xs font-medium text-slate-700 bg-slate-100 px-2.5 py-1 rounded-full flex items-center border border-slate-200">
          <Icon name="route" className="mr-1.5 opacity-70" />
          {formatDistance(stop.distanceToNext, stop.isDistanceEstimate)}
        </div>
      </div>
    );
  }

  return <div className="h-6 ml-9 w-0.5 bg-slate-200" />;
}

export default function TourItineraryPanel({ onOpenStop }) {
  const formatTextWithMentions = useTourStore((state) => state.formatTextWithMentions);
  const itinerary = useTourStore((state) => state.itinerary);
  const tourDetails = useTourStore((state) => state.tourDetails);
  const currentStopId = useMemo(
    () => getCurrentStopForTour(itinerary, tourDetails)?.id ?? null,
    [itinerary, tourDetails],
  );
  const currentStopRef = useRef(null);

  // Once per visit: later changes to the tour must not move the page.
  useEffect(() => {
    const frame = window.requestAnimationFrame(() => {
      currentStopRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
    return () => window.cancelAnimationFrame(frame);
  }, []);

  return (
    <div className="max-w-3xl mx-auto space-y-6 sm:space-y-8">
      <div className="flex justify-between items-center mb-2">
        <h2 className="text-2xl font-bold text-slate-800">{__('Itinerary')}</h2>
        <ExportMenu />
      </div>

      {itinerary.map((day, dayIndex) => (
        <div
          key={day.id || dayIndex}
          className="relative pl-1 sm:pl-6 sm:border-l-2 border-indigo-100 pb-4"
        >
          <div className="absolute -left-[9px] top-0 hidden w-4 h-4 rounded-full bg-indigo-500 border-4 border-slate-50 sm:block" />
          <h3 className="text-lg sm:text-xl font-bold text-slate-800 mb-1 flex items-baseline gap-2 flex-wrap">
            {formatDayDate(day, day.title) && (
              <span className="text-indigo-700">{formatDayDate(day, day.title)}</span>
            )}
            {day.title && <span>{day.title}</span>}
          </h3>
          {day.description && (
            <div
              className="rich-text-content mb-4 text-sm text-slate-600"
              dangerouslySetInnerHTML={{ __html: formatTextWithMentions(day.description, day.mentions) }}
            />
          )}

          <div className="mt-4 relative">
            {(day.stops || []).map((stop, stopIndex) => {
              const primaryImage = getStopPrimaryImageUrl(stop, 'thumb');
              const time = formatStopTime(
                stop.start_time,
                stop.end_time,
                stop.time_string,
              );
              const locationSummary = [
                getStopLocationDetail(stop),
                getStopAddress(stop),
              ].filter(Boolean).join(' · ');
              return (
                <React.Fragment key={stop.id || stopIndex}>
                  <div
                    ref={idsMatch(stop.id, currentStopId) ? currentStopRef : null}
                    {...pressable(() => onOpenStop(stop), stop.title)}
                    className="bg-white border border-slate-200 rounded-xl p-3 sm:p-4 flex items-center gap-3 sm:gap-4 cursor-pointer hover:border-indigo-300 hover:shadow-md transition-all group relative z-10"
                  >
                    <div className={`w-10 h-10 rounded-full ${stop.color} ${getStopTextClass(stop.color)} flex items-center justify-center text-sm tracking-tight leading-none font-bold shrink-0 shadow-sm`}>
                      {stop.marker_label || stop.sort_order}
                    </div>
                    {primaryImage && (
                      <img
                        src={primaryImage}
                        alt={stop.title}
                        loading="lazy"
                        decoding="async"
                        className="w-10 h-10 sm:w-12 sm:h-12 rounded-full object-cover shrink-0 border border-slate-200 shadow-sm group-hover:scale-105 transition-transform"
                      />
                    )}
                    <div className="flex-1 min-w-0">
                      {time && (
                        <div className="text-sm font-bold text-indigo-700 mb-0.5 flex items-center">
                          <Icon name="clock" className="mr-1.5" />{time}
                        </div>
                      )}
                      <div className="font-bold leading-snug text-slate-800 group-hover:text-indigo-700 transition-colors line-clamp-2">
                        {stop.title}
                      </div>
                      {locationSummary && (
                        <div className="text-sm text-slate-600 truncate">
                          {locationSummary}
                        </div>
                      )}
                    </div>
                    <Icon name="chevron-right" className="text-slate-500 group-hover:text-indigo-700 shrink-0 ml-1 sm:ml-2" />
                  </div>
                  <TransitToNext stop={stop} />
                </React.Fragment>
              );
            })}
          </div>
        </div>
      ))}
    </div>
  );
}
