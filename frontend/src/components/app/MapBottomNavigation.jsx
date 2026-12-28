import React from 'react';

import { useTourStore } from '../../store/tourStore';
import { idsMatch } from '../../utils/idUtils';
import Icon from '../Icon';
import { getEnabledViews } from './appViewModel';
import { __, _n, sprintf } from '../../i18n';

export default function MapBottomNavigation({ layout, setLayout }) {
  const filteredStops = useTourStore((state) => state.filteredStops);
  const activeStep = useTourStore((state) => state.activeStep);
  const defaultFocusedStep = useTourStore((state) => state.defaultFocusedStep);
  const setActiveStep = useTourStore((state) => state.setActiveStep);
  const itinerary = useTourStore((state) => state.itinerary);
  const tourDetails = useTourStore((state) => state.tourDetails);

  if (layout !== 'map-only') return null;

  const enabledViews = getEnabledViews(tourDetails);
  const activeIndex = filteredStops.findIndex((item) => idsMatch(item.id, activeStep));
  const defaultFocusedIndex = activeIndex === -1
    ? filteredStops.findIndex((item) => idsMatch(item.id, defaultFocusedStep))
    : -1;
  const currentIndex = activeIndex !== -1 ? activeIndex : defaultFocusedIndex;
  const activeStop = currentIndex !== -1 ? filteredStops[currentIndex] : null;
  const activeDay = activeStop
    ? itinerary.find((day) => idsMatch(day.id, activeStop.day_id))
    : null;

  const goTo = (index) => setActiveStep(filteredStops[index].id);
  const step = 'flex min-h-12 min-w-20 items-center justify-center gap-1.5 rounded-xl px-2 text-sm font-bold text-indigo-700 transition-colors hover:bg-indigo-50 disabled:text-slate-400';

  return (
    <nav aria-label={__('Stops')} className="absolute bottom-8 left-4 right-4 z-[1000] mx-auto max-w-sm rounded-2xl border border-slate-200 bg-white/95 p-2 shadow-2xl md:bottom-6 md:left-1/2 md:right-auto md:w-96 md:-translate-x-1/2">
      <div className="flex items-center justify-between">
        <button type="button" onClick={() => goTo(currentIndex - 1)} disabled={currentIndex <= 0} className={step}>
          <Icon name="chevron-left" /> {__('Previous')}
        </button>
        <p className="min-w-0 px-1 text-center text-sm leading-tight text-slate-600">
          {activeDay && <span className="block">{sprintf(__('Day %s'), activeDay.day_number ?? '')}</span>}
          <span className="block font-bold text-slate-800">
            {currentIndex === -1
              ? sprintf(_n('%d stop', '%d stops', filteredStops.length), filteredStops.length)
              : sprintf(__('Stop %1$s of %2$s'), currentIndex + 1, filteredStops.length)}
          </span>
        </p>
        <button
          type="button"
          onClick={() => goTo(currentIndex + 1)}
          disabled={currentIndex >= filteredStops.length - 1}
          className={step}
        >
          {__('Next')} <Icon name="chevron-right" />
        </button>
      </div>
      {enabledViews.includes('timeline') && (
        <button
          type="button"
          onClick={() => setLayout('timeline')}
          className="mt-1 flex min-h-11 w-full items-center justify-center rounded-xl bg-indigo-50 text-sm font-bold text-indigo-800 transition-colors hover:bg-indigo-100"
        >
          <Icon name="list" className="mr-2" /> {__('Day by day')}
        </button>
      )}
    </nav>
  );
}
