import {
  getDistanceKm,
  getMediaCoordinates,
  getStopCoordinates,
  getStoryCoordinates,
} from '../media/mediaCoordinates.js';
import {
  getBestTemporalDistanceMinutes,
  getDateOrdinal,
} from '../../utils/mediaMetadata.js';
import { __, sprintf } from '../../i18n';

export const AUTO_STOP_RADIUS_KM = 0.5;

/** Where a story belongs, in words. */
export function getStoryPlace(story, allStops) {
  if (!Number(story.stop_id)) {
    return getStoryCoordinates(story) ? __('A place on the map') : __('The whole tour');
  }
  const stop = allStops.find((item) => Number(item.id) === Number(story.stop_id));
  return stop ? sprintf(__('Stop %1$s: %2$s'), stop.marker_label, stop.title) : __('Unknown stop');
}

export function parseTimeToMinutes(value) {
  const match = String(value || '').match(/^(\d{1,2}):(\d{2})/);
  if (!match) return null;

  const hours = Number(match[1]);
  const minutes = Number(match[2]);
  if (
    !Number.isFinite(hours)
    || !Number.isFinite(minutes)
    || hours > 23
    || minutes > 59
  ) {
    return null;
  }
  return (hours * 60) + minutes;
}

export function getCaptureCandidatesForMedia(media) {
  if (
    Array.isArray(media?.captureCandidates)
    && media.captureCandidates.length > 0
  ) {
    return media.captureCandidates;
  }
  return media?.capturedDate
    ? [{ date: media.capturedDate, minutes: media.capturedMinutes }]
    : [];
}

export function buildStopSchedule(itinerary = []) {
  const schedule = new Map();
  itinerary.forEach((day, dayIndex) => {
    const date = day.actual_date || day.date || '';
    (day.stops || []).forEach((stop, stopIndex) => {
      schedule.set(String(stop.id), {
        dateOrdinal: getDateOrdinal(date),
        dayIndex,
        stopIndex,
        startMinutes: parseTimeToMinutes(stop.start_time),
        endMinutes: parseTimeToMinutes(stop.end_time),
      });
    });
  });
  return schedule;
}

export function getAutoStoryPlacement({
  storyMedia = [],
  allStops = [],
  stopSchedule = new Map(),
}) {
  const gpsMedia = storyMedia.find((media) => getMediaCoordinates(media));

  if (gpsMedia) {
    const gpsCoordinates = getMediaCoordinates(gpsMedia);
    const captureCandidates = getCaptureCandidatesForMedia(gpsMedia);
    const candidates = allStops
      .map((stop) => {
        const stopCoordinates = getStopCoordinates(stop);
        if (!stopCoordinates) return null;

        const distanceKm = getDistanceKm(gpsCoordinates, stopCoordinates);
        if (distanceKm > AUTO_STOP_RADIUS_KM) return null;

        const schedule = stopSchedule.get(String(stop.id)) || {};
        return {
          stop,
          distanceKm,
          temporalDistance: getBestTemporalDistanceMinutes(
            captureCandidates,
            schedule,
          ),
        };
      })
      .filter(Boolean)
      .sort((first, second) => {
        const distanceDelta = first.distanceKm - second.distanceKm;
        if (Math.abs(distanceDelta) > 0.05) return distanceDelta;

        const firstTime = first.temporalDistance ?? Number.MAX_SAFE_INTEGER;
        const secondTime = second.temporalDistance ?? Number.MAX_SAFE_INTEGER;
        if (firstTime !== secondTime) return firstTime - secondTime;
        return distanceDelta;
      });

    if (candidates.length > 0) {
      const match = candidates[0];
      const usedTime = match.temporalDistance !== null
        && match.temporalDistance !== undefined;
      return {
        type: 'stop',
        stop: match.stop,
        reason: sprintf(
          usedTime ? __('A photo was taken %d m from this stop and at about its time.') : __('A photo was taken %d m from this stop.'),
          Math.round(match.distanceKm * 1000),
        ),
      };
    }

    return {
      type: 'map',
      lat: gpsCoordinates.lat,
      lng: gpsCoordinates.lng,
      reason: __('No stop is near the place where the photo was taken.'),
    };
  }

  // Photos taken long before or after the tour say nothing about its stops.
  const tourDates = [...stopSchedule.values()]
    .map((schedule) => schedule.dateOrdinal)
    .filter((ordinal) => ordinal !== null && ordinal !== undefined);
  const isDuringTour = (candidate) => {
    const ordinal = candidate?.date ? getDateOrdinal(candidate.date) : null;
    return ordinal !== null
      && ordinal >= Math.min(...tourDates) - 1
      && ordinal <= Math.max(...tourDates) + 1;
  };
  const temporalMedia = storyMedia.find(
    (media) => getCaptureCandidatesForMedia(media).some(isDuringTour),
  );
  if (temporalMedia) {
    const captureCandidates = getCaptureCandidatesForMedia(temporalMedia)
      .filter(isDuringTour);
    const candidates = allStops
      .map((stop) => {
        const schedule = stopSchedule.get(String(stop.id));
        if (
          !schedule
          || schedule.dateOrdinal === null
          || schedule.dateOrdinal === undefined
        ) {
          return null;
        }
        const temporalDistance = getBestTemporalDistanceMinutes(
          captureCandidates,
          schedule,
        );
        if (temporalDistance === null) return null;
        return { stop, schedule, temporalDistance };
      })
      .filter(Boolean)
      .sort((first, second) => {
        if (first.temporalDistance !== second.temporalDistance) {
          return first.temporalDistance - second.temporalDistance;
        }
        if ((first.schedule.dayIndex ?? 0) !== (second.schedule.dayIndex ?? 0)) {
          return (first.schedule.dayIndex ?? 0)
            - (second.schedule.dayIndex ?? 0);
        }
        return (first.schedule.stopIndex ?? 0)
          - (second.schedule.stopIndex ?? 0);
      });

    if (candidates.length > 0) {
      return {
        type: 'stop',
        stop: candidates[0].stop,
        reason: __('This stop fits the time when the photo was taken best.'),
      };
    }
  }

  return {
    type: 'tour',
    reason: storyMedia.length > 0
      ? __('The photos do not say where or when they were taken.')
      : __('There are no photos yet.'),
  };
}

export function buildStopSelectOptions(stops = []) {
  return stops.map((stop) => ({
    value: String(stop.id),
    label: `${stop.marker_label ? `${stop.marker_label} - ` : ''}${stop.title}`,
    description: stop.location || stop.location_detail || '',
    searchText: [
      stop.title,
      stop.marker_label,
      stop.location,
      stop.location_detail,
    ].filter(Boolean).join(' '),
    icon: 'location-dot',
  }));
}

export function buildStoryLocationOptions(stops = [], includeNoStop = false, hasMapPoint = true) {
  const options = [];
  if (includeNoStop) {
    options.push(hasMapPoint
      ? {
        value: '0',
        label: __('A place on the map'),
        description: __('Show the story at its own point on the map.'),
        icon: 'map-pin',
      }
      : {
        value: '0',
        label: __('The whole tour'),
        description: __('The story belongs to no stop.'),
        icon: 'map-pin',
      });
  }
  options.push({
    label: __('Stops'),
    options: buildStopSelectOptions(stops),
  });
  return options;
}

/** The place chosen for a new story, in words. */
export function describePlacement({ allStops, auto, hasPhotos, placement }) {
  const nameStop = (stop) => (stop.marker_label ? sprintf(__('Stop %1$s: %2$s'), stop.marker_label, stop.title) : stop.title);
  if (placement.mode === 'stop') {
    const stop = allStops.find((item) => Number(item.id) === Number(placement.stopId));
    return stop ? nameStop(stop) : __('Choose a place');
  }
  if (placement.mode === 'map') return placement.point?.name || __('A place on the map');
  if (placement.mode === 'auto' && !hasPhotos) return __('Where the photos were taken');
  if (placement.mode === 'auto' && auto.type === 'stop') return nameStop(auto.stop);
  if (placement.mode === 'auto' && auto.type === 'map') return __('Where the photo was taken');
  return __('The whole tour');
}

/**
 * Where a new story is posted.
 *
 * @param item What the composer was opened for: a stop, a point on the map, or the tour.
 * @param placement The choice made for a story that was not started from a stop: { mode, stopId, point }.
 * @param auto The result of getAutoStoryPlacement.
 */
export function getStoryDestination({ auto, item, placement, tourId }) {
  const toStop = (stopId) => ({ endpoint: `stops/${stopId}/stories`, coordinates: {} });
  const toMap = ({ lat, lng }) => ({
    endpoint: `tours/${tourId}/stories`,
    coordinates: { lat: Number(lat), lng: Number(lng) },
  });

  if (item.isCustomLocation) return toMap(item.latlng);
  if (!item.generalTourStory) return toStop(item.id);

  if (placement.mode === 'stop') {
    if (!(Number(placement.stopId) > 0)) throw new Error(__('Choose a place for the story first.'));
    return toStop(placement.stopId);
  }
  if (placement.mode === 'map') {
    if (!placement.point) throw new Error(__('Choose a place on the map first.'));
    return toMap(placement.point);
  }
  if (placement.mode === 'auto' && auto.type === 'stop') return toStop(auto.stop.id);
  if (placement.mode === 'auto' && auto.type === 'map') return toMap(auto);
  return { endpoint: `tours/${tourId}/stories`, coordinates: {} };
}
