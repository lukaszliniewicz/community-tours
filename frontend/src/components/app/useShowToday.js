import { useTourStore } from '../../store/tourStore';
import { idsMatch } from '../../utils/idUtils';
import { getCurrentStopForTour } from '../../utils/tourUtils';

/** Goes to the stop of this moment. Null before and after the tour, when there is none. */
export function useShowToday() {
  const filteredStops = useTourStore((state) => state.filteredStops);
  const itinerary = useTourStore((state) => state.itinerary);
  const setActiveStep = useTourStore((state) => state.setActiveStep);
  const setStopTypeFilter = useTourStore((state) => state.setStopTypeFilter);
  const tourDetails = useTourStore((state) => state.tourDetails);

  if (getCurrentStopForTour(itinerary, tourDetails) === null) return null;
  return () => {
    const stop = getCurrentStopForTour(itinerary, tourDetails);
    if (!stop) return;
    if (!filteredStops.some((item) => idsMatch(item.id, stop.id))) setStopTypeFilter('all');
    setActiveStep(stop.id);
  };
}
