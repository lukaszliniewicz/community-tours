import { distance } from '@turf/distance';
import { point } from '@turf/helpers';
import {
    getBestTemporalDistanceMinutes,
    getDateOrdinal,
    normalizeDateString
} from '../../utils/mediaMetadata.js';
import { formatDate, formatDayDate } from '../../utils/dayDate.js';
import { parseTimeToMinutes } from '../../utils/tourUtils.js';
import { __, _n, sprintf } from '../../i18n';

export const UNASSIGNED = 'unassigned';
export const MAX_STORY_MEDIA = 20;
const MAX_REQUEST_STORIES = 50;
const MAX_REQUEST_MEDIA = 200;
// The server stores at most 60 KiB of media details per story.
const MAX_STORY_MEDIA_BYTES = 56 * 1024;
const MAX_REQUEST_BYTES = 3.5 * 1024 * 1024;
// Previews above this total are left out of a draft, which may hold 2 MB.
const MAX_DRAFT_PREVIEW_CHARS = 1200 * 1024;
const PLACE_CLUSTER_KM = 0.5;
const CAPTURE_WINDOW_MINUTES = 15;

export const hasBatchAnnotations = (annotations) => (
    (Array.isArray(annotations?.elements) && annotations.elements.some(Boolean))
    || (Array.isArray(annotations?.paths) && annotations.paths.some(Boolean))
);

export const getMetaKey = (bucketKey) => bucketKey === 'custom' ? 'custom' : `stop-${bucketKey}`;

export const getDefaultBucketMeta = () => ({ content: '', rating: 0, expanded: false, visibility: 'tour' });

export const normalizeUploadedMedia = (media = {}, fallbackFile = {}) => {
    const mimeType = media.mime_type || fallbackFile.type || '';
    const type = media.type || (String(mimeType).startsWith('video/') ? 'video' : 'image');
    return {
        id: media.id || media.media_id || null,
        media_id: media.media_id || media.id || null,
        url: media.url || media.file_url || '',
        thumb_url: media.thumb_url || media.url || media.file_url || '',
        large_url: media.large_url || media.url || media.file_url || '',
        mime_type: mimeType,
        type,
        caption: media.caption || '',
        annotations: media.annotations || null,
        lat: media.lat ?? null,
        lng: media.lng ?? null,
        capturedDate: media.capturedDate || '',
        capturedMinutes: media.capturedMinutes ?? null,
        captureCandidates: Array.isArray(media.captureCandidates) ? media.captureCandidates : [],
        orientation: media.orientation ?? null
    };
};

export const getFingerprint = (file) => `${file.name}|${file.size}|${file.lastModified}`;

/** The draft lost the original: the photo has to be added again. */
export const isMissingFile = (file) => !file.file && !file.uploadedMedia;

export const toStoryMedia = (file) => {
    const uploaded = normalizeUploadedMedia(file.uploadedMedia);
    return {
        ...uploaded,
        lat: file.lat ?? uploaded.lat,
        lng: file.lng ?? uploaded.lng,
        capturedDate: file.capturedDate || uploaded.capturedDate,
        capturedMinutes: file.capturedMinutes ?? uploaded.capturedMinutes,
        captureCandidates: file.captureCandidates?.length ? file.captureCandidates : uploaded.captureCandidates,
        orientation: file.orientation ?? uploaded.orientation,
        caption: file.caption || '',
        annotations: hasBatchAnnotations(file.annotations) ? file.annotations : null
    };
};

export const getFilePreviewUrl = (file) => file?.objectUrl || file?.uploadedMedia?.thumb_url || file?.uploadedMedia?.url || '';

const isLocalPreview = (url) => String(url || '').startsWith('data:');

export const serializeDraftFile = (file) => {
    const uploadedMedia = file.uploadedMedia ? normalizeUploadedMedia(file.uploadedMedia, file.file) : null;
    return {
        id: file.id,
        name: file.name,
        fingerprint: file.fingerprint || '',
        uploadedMedia,
        objectUrl: isLocalPreview(file.objectUrl) ? file.objectUrl : (uploadedMedia?.thumb_url || uploadedMedia?.url || ''),
        isVideo: !!file.isVideo,
        lat: file.lat ?? null,
        lng: file.lng ?? null,
        capturedDate: file.capturedDate || '',
        capturedMinutes: file.capturedMinutes ?? null,
        captureCandidates: Array.isArray(file.captureCandidates) ? file.captureCandidates : [],
        orientation: file.orientation ?? uploadedMedia?.orientation ?? null,
        manualStopId: file.manualStopId ?? null,
        caption: file.caption || '',
        annotations: hasBatchAnnotations(file.annotations) ? file.annotations : null
    };
};

export const serializeDraftFiles = (files = []) => {
    let previewChars = 0;
    return files.map(file => {
        const saved = serializeDraftFile(file);
        if (!isLocalPreview(saved.objectUrl)) return saved;
        previewChars += saved.objectUrl.length;
        if (previewChars <= MAX_DRAFT_PREVIEW_CHARS) return saved;
        return { ...saved, objectUrl: saved.uploadedMedia?.thumb_url || saved.uploadedMedia?.url || '' };
    });
};

export const getDraftSignature = ({ title = '', radiusMeters = 500, bucketMeta = {}, files = [], authorUser = null } = {}) => JSON.stringify({
    title: title || '',
    state: {
        version: 1,
        radiusMeters,
        bucketMeta,
        authorUser: authorUser ? { id: authorUser.id, username: authorUser.username, name: authorUser.name, avatar: authorUser.avatar } : null,
        // Previews are large and never change on their own, so they are left out.
        files: files.map(file => ({ ...serializeDraftFile(file), objectUrl: '' }))
    }
});

export const hydrateDraftFile = (file) => {
    const uploadedMedia = file.uploadedMedia ? normalizeUploadedMedia(file.uploadedMedia) : null;
    return {
        id: file.id || Math.random().toString(36).substring(2),
        name: file.name || uploadedMedia?.url?.split('/').pop() || __('Draft media'),
        fingerprint: file.fingerprint || '',
        file: null,
        uploadedMedia,
        objectUrl: isLocalPreview(file.objectUrl) ? file.objectUrl : (uploadedMedia?.thumb_url || uploadedMedia?.url || ''),
        isVideo: uploadedMedia?.type === 'video' || !!file.isVideo,
        lat: file.lat ?? null,
        lng: file.lng ?? null,
        capturedDate: file.capturedDate || '',
        capturedMinutes: file.capturedMinutes ?? null,
        captureCandidates: Array.isArray(file.captureCandidates) ? file.captureCandidates : [],
        orientation: file.orientation ?? uploadedMedia?.orientation ?? null,
        manualStopId: file.manualStopId ?? null,
        caption: file.caption || uploadedMedia?.caption || '',
        annotations: hasBatchAnnotations(file.annotations || uploadedMedia?.annotations) ? (file.annotations || uploadedMedia?.annotations) : null
    };
};

export const getStopCoordKey = (stop = {}) => {
    const lat = Number(stop.coords?.[0]);
    const lng = Number(stop.coords?.[1]);
    if (!Number.isFinite(lat) || !Number.isFinite(lng) || lat === 0) return null;
    return `${lat.toFixed(6)},${lng.toFixed(6)}`;
};

/** "24 Dec 2026, 14:05", or "24 Dec, 14:05" under a small picture. */
export const formatCaptureLabel = (file = {}, { short = false } = {}) => {
    if (!file.capturedDate) return '';
    const time = file.capturedMinutes !== null && file.capturedMinutes !== undefined
        ? ` ${String(Math.floor(file.capturedMinutes / 60)).padStart(2, '0')}:${String(file.capturedMinutes % 60).padStart(2, '0')}`
        : '';
    // Another year most likely means a wrong clock, which matters more than the hour.
    if (short && !file.capturedDate.startsWith(`${new Date().getFullYear()}-`)) return formatDate(file.capturedDate);
    const date = short ? formatDayDate({ actual_date: file.capturedDate }) : formatDate(file.capturedDate);
    return `${date}${time && `,${time}`}`;
};

export const hasFileCoordinates = (file = {}) => file.lat !== null && file.lat !== undefined && file.lng !== null && file.lng !== undefined;
export const isAutomaticallyAssignedFile = (file = {}) => file.manualStopId === null && hasFileCoordinates(file);

const getCaptureList = (file = {}) => (
    file.captureCandidates?.length
        ? file.captureCandidates
        : [{ date: file.capturedDate, minutes: file.capturedMinutes }]
).filter(candidate => candidate?.date && getDateOrdinal(candidate.date) !== null);

// A photo without location goes to a stop only when the time points at one.
export function findStopByCaptureTime({ file, allStops = [], stopSchedule = new Map() }) {
    const captures = getCaptureList(file);
    const days = new Set(captures.map(capture => getDateOrdinal(capture.date)));
    const sameDay = allStops.filter(stop => days.has(stopSchedule.get(String(stop.id))?.dateOrdinal));
    if (sameDay.length <= 1) return sameDay[0] || null;

    const atTheTime = sameDay.filter(stop => {
        const schedule = stopSchedule.get(String(stop.id));
        if (schedule.startMinutes === null && schedule.endMinutes === null) return false;
        const gap = getBestTemporalDistanceMinutes(captures, schedule);
        return gap !== null && gap <= CAPTURE_WINDOW_MINUTES;
    });
    return atTheTime.length === 1 ? atTheTime[0] : null;
}

export const getBatchDayTitle = (day = {}, dayIndex = 0) => day.title || sprintf(__('Day %s'), day.day_number || dayIndex + 1);
export const getBatchDaySubtitle = (day = {}, title = '') => {
    const date = formatDayDate(day, title);
    return date === title ? '' : date;
};

export function buildBatchStopSchedule(itinerary = []) {
    const result = new Map();
    itinerary.forEach((day, dayIndex) => {
        const date = normalizeDateString(day.actual_date || day.date_string || '');
        (day.stops || []).forEach((stop, stopIndex) => {
            result.set(String(stop.id), {
                date,
                dateOrdinal: getDateOrdinal(date),
                dayIndex,
                stopIndex,
                startMinutes: parseTimeToMinutes(stop.start_time),
                endMinutes: parseTimeToMinutes(stop.end_time)
            });
        });
    });
    return result;
}

export function findBestStopForBatchFile({
    file,
    allStops = [],
    radiusMeters = 500,
    stopSchedule = new Map()
}) {
    if (file?.lat === null || file?.lng === null) return null;
    if (!Number.isFinite(Number(file?.lat)) || !Number.isFinite(Number(file?.lng))) {
        return null;
    }

    const radiusKm = radiusMeters / 1000;
    const photoPoint = point([Number(file.lng), Number(file.lat)]);
    const candidates = allStops
        .map(stop => {
            if (!stop.coords || stop.coords[0] === 0) return null;
            const stopPoint = point([stop.coords[1], stop.coords[0]]);
            const distKm = distance(photoPoint, stopPoint);
            return distKm <= radiusKm ? { stop, distKm } : null;
        })
        .filter(Boolean)
        .sort((first, second) => first.distKm - second.distKm);

    if (!candidates.length) return null;

    const nearestDistKm = candidates[0].distKm;
    const distanceTieKm = Math.max(
        0.03,
        Math.min(0.15, radiusKm * 0.12)
    );
    const peers = candidates.filter(
        candidate => candidate.distKm - nearestDistKm <= distanceTieKm
    );
    let best = null;

    peers.forEach(({ stop, distKm }) => {
        const schedule = stopSchedule.get(String(stop.id)) || {};
        let score = -distKm * 100000;
        const temporalDistance = getBestTemporalDistanceMinutes(
            file.captureCandidates?.length
                ? file.captureCandidates
                : [{
                    date: file.capturedDate,
                    minutes: file.capturedMinutes
                }],
            schedule
        );

        if (temporalDistance !== null) {
            score += 100000 - (temporalDistance * 70);
        }
        score -= (schedule.dayIndex ?? 0) * 0.01;
        score -= (schedule.stopIndex ?? 0) * 0.001;

        if (
            !best
            || score > best.score
            || (score === best.score && distKm < best.distKm)
        ) {
            best = { stop, score, distKm };
        }
    });

    return best?.stop || null;
}

export function getSuggestedStopsForBatchFile({
    file = {},
    allStops = [],
    stopSchedule = new Map()
}) {
    if (
        (file.lat !== null && file.lat !== undefined)
        || (file.lng !== null && file.lng !== undefined)
    ) {
        return [];
    }
    const candidates = getCaptureList(file);
    if (!candidates.length) return [];

    const captureDays = new Set(
        candidates
            .map(candidate => getDateOrdinal(candidate.date))
            .filter(value => value !== null)
    );
    return allStops
        .map(stop => {
            const schedule = stopSchedule.get(String(stop.id));
            if (!schedule || !captureDays.has(schedule.dateOrdinal)) {
                return null;
            }
            return {
                stop,
                schedule,
                distanceMinutes: getBestTemporalDistanceMinutes(
                    candidates,
                    schedule
                )
            };
        })
        .filter(Boolean)
        .sort((first, second) => {
            const firstDistance = first.distanceMinutes
                ?? Number.MAX_SAFE_INTEGER;
            const secondDistance = second.distanceMinutes
                ?? Number.MAX_SAFE_INTEGER;
            if (firstDistance !== secondDistance) {
                return firstDistance - secondDistance;
            }
            if (
                (first.schedule.dayIndex ?? 0)
                !== (second.schedule.dayIndex ?? 0)
            ) {
                return (first.schedule.dayIndex ?? 0)
                    - (second.schedule.dayIndex ?? 0);
            }
            return (first.schedule.stopIndex ?? 0)
                - (second.schedule.stopIndex ?? 0);
        })
        .map(item => item.stop);
}

export function buildBatchStopOptionGroups({
    file = null,
    allStops = [],
    stopSchedule = new Map(),
    includeCustom = false,
    includeUnassigned = false
}) {
    const suggestedStops = file
        ? getSuggestedStopsForBatchFile({
            file,
            allStops,
            stopSchedule
        })
        : [];
    const suggestedIds = new Set(
        suggestedStops.map(stop => String(stop.id))
    );
    const remainingStops = suggestedIds.size > 0
        ? allStops.filter(stop => !suggestedIds.has(String(stop.id)))
        : allStops;
    const toStopOption = stop => ({
        value: String(stop.id),
        label: `${stop.marker_label ? `${stop.marker_label} ` : ''}${stop.title}`,
        description: stop.location || stop.location_detail || '',
        searchText: [
            stop.title,
            stop.marker_label,
            stop.location,
            stop.location_detail
        ].filter(Boolean).join(' '),
        icon: 'location-dot'
    });
    const groups = [];

    if (includeCustom) {
        groups.push({
            value: 'custom',
            label: __('A place on the map'),
            icon: 'map-pin'
        });
    }
    if (suggestedStops.length > 0) {
        groups.push({
            label: __('Visited around that time'),
            options: suggestedStops.map(toStopOption)
        });
    }
    groups.push({
        label: suggestedStops.length > 0 ? __('All stops') : __('Stops'),
        options: remainingStops.map(toStopOption)
    });
    if (includeUnassigned) {
        groups.push({
            value: 'unassigned',
            label: __('Decide later'),
            icon: 'circle-question'
        });
    }
    return groups;
}

export function buildBatchBuckets({
    files = [],
    allStops = [],
    radiusMeters = 500,
    stopSchedule = new Map()
}) {
    const result = {
        stops: {},
        custom: { files: [], content: '' },
        unassigned: { files: [] }
    };
    allStops.forEach(stop => {
        result.stops[stop.id] = { stop, files: [], content: '' };
    });

    files.forEach(file => {
        if (file.manualStopId !== null && file.manualStopId !== undefined) {
            // A place on the map needs a point; without one the photo still needs a place.
            if (file.manualStopId === 0) (hasFileCoordinates(file) ? result.custom : result.unassigned).files.push(file);
            else if (result.stops[file.manualStopId]) {
                result.stops[file.manualStopId].files.push(file);
            } else result.unassigned.files.push(file);
            return;
        }
        if (!hasFileCoordinates(file)) {
            const timed = findStopByCaptureTime({ file, allStops, stopSchedule });
            (timed ? result.stops[timed.id] : result.unassigned).files.push(file);
            return;
        }
        const bestStop = findBestStopForBatchFile({
            file,
            allStops,
            radiusMeters,
            stopSchedule
        });
        if (bestStop) result.stops[bestStop.id].files.push(file);
        else result.custom.files.push(file);
    });

    return result;
}

/** Every part of the batch in the order of the screen: what needs a place comes first. */
export const listBuckets = (buckets, allStops) => [
    { key: 'unassigned', files: buckets.unassigned.files },
    { key: 'custom', files: buckets.custom.files },
    ...allStops.map(stop => ({ key: String(stop.id), files: buckets.stops[stop.id]?.files || [] }))
];

export function buildCoordinateStopGroups(allStops = []) {
    const grouped = new Map();
    allStops.forEach(stop => {
        const key = getStopCoordKey(stop);
        if (!key) return;
        if (!grouped.has(key)) {
            grouped.set(key, { key, center: stop.coords, stops: [] });
        }
        grouped.get(key).stops.push(stop);
    });
    return Array.from(grouped.values());
}

export function buildBatchStopDayGroups({
    allStops = [],
    itinerary = []
}) {
    const stopById = new Map(
        allStops.map(stop => [String(stop.id), stop])
    );
    const usedStopIds = new Set();
    const groups = [];

    itinerary.forEach((day, dayIndex) => {
        const stops = [];
        (day.stops || []).forEach(dayStop => {
            const stop = stopById.get(String(dayStop.id)) || dayStop;
            if (!stop?.id || usedStopIds.has(String(stop.id))) return;
            usedStopIds.add(String(stop.id));
            stops.push(stop);
        });
        if (!stops.length) return;

        const title = getBatchDayTitle(day, dayIndex);
        groups.push({
            key: `day-${day.id ?? dayIndex}-${dayIndex}`,
            title,
            subtitle: getBatchDaySubtitle(day, title),
            stops
        });
    });

    const remainingStops = allStops.filter(
        stop => !usedStopIds.has(String(stop.id))
    );
    if (remainingStops.length) {
        groups.push({
            key: groups.length ? 'other-stops' : 'all-stops',
            title: groups.length ? __('Other stops') : __('Stops'),
            subtitle: groups.length ? __('On no day of the itinerary') : '',
            stops: remainingStops
        });
    }
    return groups;
}

export function getBatchStopFileCounts(buckets = { stops: {} }) {
    return Object.fromEntries(
        Object.entries(buckets.stops || {})
            .map(([stopId, bucket]) => [stopId, bucket.files.length])
    );
}

export function getBatchDayGroupStats({
    stopDayGroups = [],
    buckets = { stops: {} },
    bucketMeta = {}
}) {
    const stats = {};
    stopDayGroups.forEach(group => {
        let photoCount = 0;
        let autoPhotoCount = 0;
        let storyDetailCount = 0;
        group.stops.forEach(stop => {
            const filesForStop = buckets.stops[stop.id]?.files || [];
            const meta = bucketMeta[getMetaKey(stop.id)]
                || getDefaultBucketMeta();
            photoCount += filesForStop.length;
            autoPhotoCount += filesForStop
                .filter(file => file.manualStopId === null).length;
            if (
                filesForStop.length > 0
                || String(meta.content || '').trim()
            ) {
                storyDetailCount += 1;
            }
        });
        stats[group.key] = {
            photoCount,
            autoPhotoCount,
            storyDetailCount
        };
    });
    return stats;
}

// Photos away from every stop: one story for each place and day.
export function clusterByPlaceAndDay(files = []) {
    const clusters = [];
    files.forEach(file => {
        const located = hasFileCoordinates(file);
        const date = file.capturedDate || '';
        const match = clusters.find(cluster => (
            cluster.date === date
            && cluster.located === located
            && (!located || distance(
                point([Number(cluster.lng), Number(cluster.lat)]),
                point([Number(file.lng), Number(file.lat)])
            ) <= PLACE_CLUSTER_KM)
        ));
        if (match) match.files.push(file);
        else clusters.push({ date, located, lat: file.lat ?? null, lng: file.lng ?? null, files: [file] });
    });
    return clusters;
}

const chunk = (items, size) => {
    const chunks = [];
    for (let index = 0; index < items.length; index += size) chunks.push(items.slice(index, index + size));
    return chunks;
};

/**
 * Text and rating leave with the story that carried them. The visibility stays,
 * so photos still waiting for the same stop do not become public.
 */
export const clearPostedText = (bucketMeta = {}, metaKeys = []) => Object.fromEntries(
    Object.entries(bucketMeta).map(([key, meta]) => [
        key,
        metaKeys.includes(key) ? { ...meta, content: '', rating: 0 } : meta
    ])
);

/** The stories the current arrangement will become, before any upload. */
export function planStories({ buckets, bucketMeta = {} }) {
    const stories = [];
    const add = (metaKey, stopId, groups) => {
        const meta = bucketMeta[metaKey] || getDefaultBucketMeta();
        const content = String(meta.content || '');
        const parts = groups.flatMap(group => chunk(group.files, MAX_STORY_MEDIA).map(files => ({ ...group, files })));
        if (!parts.length && content.trim()) parts.push({ files: [], lat: null, lng: null });
        parts.forEach((part, index) => {
            stories.push({
                metaKey,
                stop_id: stopId,
                lat: stopId === 0 ? part.lat ?? null : null,
                lng: stopId === 0 ? part.lng ?? null : null,
                // Text and rating belong to the first of the split stories.
                content: index === 0 ? content : '',
                rating: index === 0 ? Math.max(0, Math.min(5, parseInt(meta.rating, 10) || 0)) : 0,
                visibility: meta.visibility === 'participants_only' ? 'participants_only' : 'tour',
                files: part.files
            });
        });
    };

    Object.entries(buckets.stops).forEach(([stopId, bucket]) => {
        add(getMetaKey(stopId), Number(stopId), bucket.files.length ? [{ files: bucket.files }] : []);
    });
    add('custom', 0, clusterByPlaceAndDay(buckets.custom.files));
    return stories;
}

/** What a story puts in front of everyone: its files, or its text when it has none. */
export const listPublicParts = (stories) => stories
    .filter(story => story.visibility !== 'participants_only')
    .flatMap(story => (story.files.length ? story.files.map(file => file.id) : [story.metaKey]));

/**
 * "Only for participants" belongs to a stop, so a photo moved away from it loses
 * the mark. Says who will see what, or nothing when no stop is marked.
 */
export function describeMixedVisibility(stories, bucketMeta = {}) {
    const isMarked = Object.values(bucketMeta).some(meta => meta?.visibility === 'participants_only');
    const open = stories.filter(story => story.visibility !== 'participants_only').length;
    if (!isMarked || !open) return '';

    const count = (number) => sprintf(_n('%d story', '%d stories', number), number);
    const closed = stories.length - open;
    return closed
        /* translators: each %s is a number of stories, such as "2 stories" */
        ? sprintf(__('%1$s only for participants, and %2$s for everyone who can open the tour.'), count(closed), count(open))
        : sprintf(_n(
            'You marked a stop "Only for participants", but nothing will be posted there. Everyone who can open the tour will see this story.',
            'You marked a stop "Only for participants", but nothing will be posted there. Everyone who can open the tour will see these %d stories.',
            open
        ), open);
}

// PHP escapes slashes and non-ASCII characters, so stored JSON is longer.
export const storedBytes = (value) => {
    const json = JSON.stringify(value);
    return json.length
        + (json.match(/\//g)?.length || 0)
        + (json.match(/[\u0080-\uffff]/g)?.length || 0) * 5;
};

/**
 * Turn planned stories, whose files are all uploaded, into requests the server
 * accepts. Each request records what it posts so that can leave the wizard.
 */
export function buildStoryRequests(stories, toMedia) {
    const requests = [];
    let request = null;
    let requestMedia = 0;
    let requestBytes = 0;

    const push = (story, media, fileIds, first) => {
        const batch = {
            stop_id: story.stop_id,
            lat: story.lat,
            lng: story.lng,
            content: first ? story.content : '',
            rating: first ? story.rating : 0,
            visibility: story.visibility,
            media
        };
        const bytes = storedBytes(batch);
        if (
            !request
            || request.batches.length >= MAX_REQUEST_STORIES
            || requestMedia + media.length > MAX_REQUEST_MEDIA
            || requestBytes + bytes > MAX_REQUEST_BYTES
        ) {
            request = { batches: [], fileIds: [], metaKeys: [] };
            requests.push(request);
            requestMedia = 0;
            requestBytes = 0;
        }
        request.batches.push(batch);
        request.fileIds.push(...fileIds);
        if (first) request.metaKeys.push(story.metaKey);
        requestMedia += media.length;
        requestBytes += bytes;
    };

    stories.forEach(story => {
        let media = [];
        let fileIds = [];
        let bytes = 0;
        let first = true;
        story.files.forEach(file => {
            const item = toMedia(file);
            const itemBytes = storedBytes(item) + 1;
            if (media.length && bytes + itemBytes > MAX_STORY_MEDIA_BYTES) {
                push(story, media, fileIds, first);
                first = false;
                media = [];
                fileIds = [];
                bytes = 0;
            }
            media.push(item);
            fileIds.push(file.id);
            bytes += itemBytes;
        });
        push(story, media, fileIds, first);
    });
    return requests;
}

export function getBatchReadyStats({
    buckets = { stops: {}, custom: { files: [] } },
    bucketMeta = {}
}) {
    const stories = planStories({ buckets, bucketMeta });
    return {
        readyPhotoCount: stories.reduce((total, story) => total + story.files.length, 0),
        readyStoryCount: stories.length
    };
}
