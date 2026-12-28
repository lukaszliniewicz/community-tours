import {
  canonicalMediaKey,
  getLargeUrl,
  getOriginalUrl,
} from '../../utils/mediaUtils.js';
import {
  getBestTemporalDistanceMinutes,
  getDateOrdinal,
  normalizeDateString,
} from '../../utils/mediaMetadata.js';
import {
  STOP_ARCHETYPES,
  getStopAddress,
  getStopLocationDetail,
  parseTimeToMinutes,
} from '../../utils/tourUtils.js';
import { __ } from '../../i18n';

const hasAnnotations = (annotations) => (
  (Array.isArray(annotations?.elements)
    && annotations.elements.some(Boolean))
  || (Array.isArray(annotations?.paths)
    && annotations.paths.some(Boolean))
);

export const SLIDESHOW_STOP_TYPES = Object.keys(STOP_ARCHETYPES);

export const getAllSlideshowStopTypes = () => Object.fromEntries(
  SLIDESHOW_STOP_TYPES.map((type) => [type, true]),
);

export const getHighlightSlideshowStopTypes = () => Object.fromEntries(
  SLIDESHOW_STOP_TYPES.map((type) => [
    type,
    type === 'landmark' || type === 'activity',
  ]),
);

export const getStopPlaceSummary = (stop) => [
  getStopLocationDetail(stop),
  getStopAddress(stop),
].filter(Boolean).join(' · ');

export function getStoryCaptureCandidates(story = {}) {
  const candidates = [];
  const seen = new Set();
  const addCandidate = (candidate = {}) => {
    if (!candidate.date) return;
    const date = normalizeDateString(candidate.date);
    if (!date) return;
    const minutes = candidate.minutes === null
      || candidate.minutes === undefined
      ? null
      : Number(candidate.minutes);
    const normalized = {
      date,
      minutes: Number.isFinite(minutes) ? minutes : null,
    };
    const key = `${normalized.date}-${normalized.minutes ?? ''}`;
    if (seen.has(key)) return;
    seen.add(key);
    candidates.push(normalized);
  };

  (Array.isArray(story.media) ? story.media : []).forEach((media) => {
    if (Array.isArray(media.captureCandidates)) {
      media.captureCandidates.forEach(addCandidate);
    }
    if (media.capturedDate) {
      addCandidate({
        date: media.capturedDate,
        minutes: media.capturedMinutes,
      });
    }
  });

  return candidates;
}

export function buildSlideshowSlides({
  activeStories = [],
  allStops = [],
  enabledStopTypes = {},
  includeStories = true,
  includeTransfers = true,
  itinerary = [],
}) {
  if (allStops.length === 0) return [];

  const generatedSlides = [];
  const seenMediaKeys = new Set();
  const rootStories = activeStories.filter(
    (story) => !story.parent_id
      || story.parent_id === '0'
      || story.parent_id === 0,
  );

  const addMediaSlides = (
    story,
    media,
    stop,
    stopTitle,
    options = {},
  ) => {
    const mediaUrl = getLargeUrl(media) || getOriginalUrl(media);
    const mediaKey = canonicalMediaKey(mediaUrl);
    if (
      !options.allowDuplicate
      && mediaKey
      && seenMediaKeys.has(mediaKey)
    ) {
      return false;
    }
    if (!options.doNotMarkSeen && mediaKey) seenMediaKeys.add(mediaKey);

    generatedSlides.push({
      type: 'media',
      story,
      media,
      stop,
      stopTitle,
      showAnnotations: false,
      showStoryText: Boolean(options.showStoryText),
    });
    if (
      !options.skipAnnotations
      && hasAnnotations(media.annotations)
    ) {
      generatedSlides.push({
        type: 'media',
        story,
        media,
        stop,
        stopTitle,
        showAnnotations: true,
      });
    }
    return true;
  };

  const addStorySlides = (story, stop, stopTitle) => {
    const mediaItems = story.media?.length > 0
      ? story.media
      : (story.photo_url
        ? [{ url: story.photo_url, type: 'image' }]
        : []);
    const hasContent = Boolean(story.content?.trim());

    if (mediaItems.length > 0) {
      // A video keeps the text on its own slide: a second slide with the same
      // video would only show it already played.
      const firstUrl = getLargeUrl(mediaItems[0]) || getOriginalUrl(mediaItems[0]);
      const textOnVideo = hasContent && (
        mediaItems[0].type === 'video' || /\.(mp4|m4v|mov|webm)(\?|$)/i.test(firstUrl || '')
      );
      if (hasContent && !textOnVideo) {
        addMediaSlides(
          story,
          mediaItems[0],
          stop,
          stopTitle,
          {
            showStoryText: true,
            allowDuplicate: true,
            doNotMarkSeen: true,
            skipAnnotations: true,
          },
        );
      }
      mediaItems.forEach((media, index) => {
        addMediaSlides(story, media, stop, stopTitle, {
          showStoryText: textOnVideo && index === 0,
        });
      });
      return;
    }

    if (hasContent) {
      generatedSlides.push({
        type: 'text',
        story,
        stop,
        stopTitle,
      });
    }
  };

  const visibleStops = allStops.filter(
    (stop) => enabledStopTypes[stop.type] !== false,
  );
  const stopSchedule = new Map();
  let absoluteStopIndex = 0;
  itinerary.forEach((day, dayIndex) => {
    const date = normalizeDateString(
      day.actual_date || day.date_string || '',
    );
    (day.stops || []).forEach((stop, stopIndex) => {
      stopSchedule.set(String(stop.id), {
        date,
        dateOrdinal: getDateOrdinal(date),
        dayIndex,
        stopIndex,
        absoluteStopIndex,
        startMinutes: parseTimeToMinutes(stop.start_time),
        endMinutes: parseTimeToMinutes(stop.end_time),
      });
      absoluteStopIndex += 1;
    });
  });

  const tourOrdinals = Array.from(stopSchedule.values())
    .map((schedule) => schedule.dateOrdinal)
    .filter((value) => value !== null && value !== undefined);
  const minTourOrdinal = tourOrdinals.length
    ? Math.min(...tourOrdinals)
    : null;
  const maxTourOrdinal = tourOrdinals.length
    ? Math.max(...tourOrdinals)
    : null;

  const getStoryMapLabel = (story) => {
    const lat = Number(story?.lat);
    const lng = Number(story?.lng);
    return Number.isFinite(lat)
      && Number.isFinite(lng)
      && (lat !== 0 || lng !== 0)
      ? __('A place on the map')
      : __('The whole tour');
  };

  const findPlacementStop = (story) => {
    if (
      minTourOrdinal === null
      || maxTourOrdinal === null
      || visibleStops.length === 0
    ) {
      return null;
    }
    const inTourCandidates = getStoryCaptureCandidates(story)
      .filter((candidate) => {
        const ordinal = getDateOrdinal(candidate.date);
        return ordinal !== null
          && ordinal >= minTourOrdinal
          && ordinal <= maxTourOrdinal;
      });
    if (!inTourCandidates.length) return null;

    let best = null;
    visibleStops.forEach((stop) => {
      const schedule = stopSchedule.get(String(stop.id));
      if (
        !schedule
        || schedule.dateOrdinal === null
        || schedule.dateOrdinal === undefined
      ) {
        return;
      }
      const distanceMinutes = getBestTemporalDistanceMinutes(
        inTourCandidates,
        schedule,
      );
      if (distanceMinutes === null) return;
      const order = schedule.absoluteStopIndex ?? 0;
      if (
        !best
        || distanceMinutes < best.distanceMinutes
        || (distanceMinutes === best.distanceMinutes && order < best.order)
      ) {
        best = { stop, distanceMinutes, order };
      }
    });
    return best;
  };

  const customStoriesByStop = new Map();
  const endCustomStories = [];
  if (includeStories) {
    rootStories
      .filter((story) => parseInt(story.stop_id, 10) === 0)
      .forEach((story) => {
        const placement = findPlacementStop(story);
        if (!placement) {
          endCustomStories.push(story);
          return;
        }
        const key = String(placement.stop.id);
        if (!customStoriesByStop.has(key)) {
          customStoriesByStop.set(key, []);
        }
        customStoriesByStop.get(key).push({
          story,
          distanceMinutes: placement.distanceMinutes,
        });
      });
  }

  customStoriesByStop.forEach((bucket) => {
    bucket.sort(
      (first, second) => first.distanceMinutes
        - second.distanceMinutes
        || new Date(first.story.created_at).getTime()
        - new Date(second.story.created_at).getTime(),
    );
  });
  endCustomStories.sort(
    (first, second) => new Date(first.created_at).getTime()
      - new Date(second.created_at).getTime(),
  );

  visibleStops.forEach((stop) => {
    generatedSlides.push({ type: 'cover', stop });

    const stopStories = rootStories
      .filter(
        (story) => parseInt(story.stop_id, 10) === parseInt(stop.id, 10),
      )
      .sort(
        (first, second) => new Date(first.created_at).getTime()
          - new Date(second.created_at).getTime(),
      );

    if (includeStories) {
      stopStories.forEach((story) => {
        addStorySlides(story, stop, stop.title);
      });

      (customStoriesByStop.get(String(stop.id)) || [])
        .forEach(({ story }) => {
          const customStop = {
            title: getStoryMapLabel(story),
            color: 'bg-slate-800',
          };
          addStorySlides(story, customStop, customStop.title);
        });
    }

    if (
      includeTransfers
      && stop.transit_to_next?.enabled
    ) {
      generatedSlides.push({
        type: 'transit',
        transit: stop.transit_to_next,
        originTitle: stop.title,
        destTitle: stop.nextStopTitle,
        stop,
      });
    }
  });

  if (includeStories) {
    endCustomStories.forEach((story) => {
      const fallbackStop = {
        title: getStoryMapLabel(story),
        color: 'bg-slate-800',
      };
      addStorySlides(story, fallbackStop, fallbackStop.title);
    });
  }

  return generatedSlides;
}
