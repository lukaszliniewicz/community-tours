import { formatStopTime } from '../../../utils/tourUtils.js';
import { __ } from '../../../i18n';

export const calculateDistance = (coord1, coord2) => {
    if (!coord1 || !coord2 || (coord1[0] === 0 && coord1[1] === 0) || (coord2[0] === 0 && coord2[1] === 0)) return 0;
    const R = 6371; // Earth radius in km
    const dLat = (coord2[0] - coord1[0]) * Math.PI / 180;
    const dLon = (coord2[1] - coord1[1]) * Math.PI / 180;
    const a = Math.sin(dLat/2) * Math.sin(dLat/2) + Math.cos(coord1[0] * Math.PI / 180) * Math.cos(coord2[0] * Math.PI / 180) * Math.sin(dLon/2) * Math.sin(dLon/2);
    return R * (2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a))); 
};

export const FALLBACK_TIMEZONES = [
    'UTC', 'Europe/London', 'Europe/Warsaw', 'Europe/Berlin', 'Europe/Paris', 'Europe/Rome',
    'Asia/Tokyo', 'Asia/Seoul', 'Asia/Shanghai', 'Asia/Singapore', 'Australia/Sydney',
    'America/New_York', 'America/Chicago', 'America/Denver', 'America/Los_Angeles'
];

export const getTimezoneOptions = (currentTimezone) => {
    let zones = FALLBACK_TIMEZONES;
    if (typeof Intl !== 'undefined' && typeof Intl.supportedValuesOf === 'function') {
        try {
            zones = Intl.supportedValuesOf('timeZone');
        } catch (e) {}
    }
    return currentTimezone && !zones.includes(currentTimezone) ? [currentTimezone, ...zones] : zones;
};

const ROUTE_MODES = [
    { value: 'straight', label: __('Straight line') },
    { value: 'google_drive', label: __('By car (Google)'), provider: 'google' },
    { value: 'google_walk', label: __('On foot (Google)'), provider: 'google' },
    { value: 'google_bicycle', label: __('By bicycle (Google)'), provider: 'google' },
    { value: 'google_transit', label: __('By public transport (Google)'), provider: 'google' },
    { value: 'stadia_auto', label: __('By car (Stadia)'), provider: 'stadia' },
    { value: 'stadia_pedestrian', label: __('On foot (Stadia)'), provider: 'stadia' },
    { value: 'stadia_bicycle', label: __('By bicycle (Stadia)'), provider: 'stadia' },
    { value: 'osm_rail', label: __('Along the railway'), provider: 'openstreetmap' },
    { value: 'custom_draw', label: __('Drawn by hand') },
    { value: 'file_import', label: __('From a file') }
];

const DRAWN_MODES = ['custom_draw', 'file_import'];

export const isGeneratedRouteMode = (mode) => Boolean(ROUTE_MODES.find(({ value }) => value === mode)?.provider);

/**
 * The kinds of line this site can offer, and the current one even if it cannot.
 */
export function getRouteModeOptions({ hasGoogle = false, hasStadia = false } = {}, currentMode = '') {
    const providers = { google: hasGoogle, stadia: hasStadia, openstreetmap: true };
    return ROUTE_MODES.filter(({ value, provider }) => (
        value === currentMode || (value !== 'file_import' && (!provider || providers[provider]))
    ));
}

/**
 * Must agree with get_best_route_mode() in class-tour-routing-service.php.
 */
export function selectBestRouteMode(
    transitMode,
    { hasGoogle = false, hasStadia = false } = {}
) {
    if (['bus', 'taxi', 'car'].includes(transitMode)) {
        return hasGoogle ? 'google_drive' : (hasStadia ? 'stadia_auto' : 'straight');
    }
    if (transitMode === 'walk') {
        return hasGoogle ? 'google_walk' : (hasStadia ? 'stadia_pedestrian' : 'straight');
    }
    return ['train', 'subway', 'tram'].includes(transitMode) ? 'osm_rail' : 'straight';
}

export function parseCreatorJson(value, fallback = {}) {
    if (!value) return fallback;
    try {
        return typeof value === 'string' ? JSON.parse(value) : value;
    } catch {
        return fallback;
    }
}

/**
 * Route lines by leg key. PHP sends an empty list where there are none.
 */
export function readRouteLegs(value) {
    const legs = parseCreatorJson(value, {});
    return Array.isArray(legs) ? {} : { ...legs };
}

export const getLegKey = (from, to) => `${from.id}_${to.id}`;

export const needsGeneration = (leg) => isGeneratedRouteMode(leg?.mode) && !leg.geometry;

let draftIds = 0;

/**
 * An id for something that is not saved yet. It has no underscore, because those separate the two
 * stops of a leg key.
 */
export const createDraftId = () => `new${draftIds += 1}`;

export function getRouteLegsTotalDistance(
    routeLegsValue,
    stops = []
) {
    const legs = readRouteLegs(routeLegsValue);
    let total = 0;
    for (let index = 0; index < stops.length - 1; index += 1) {
        const first = stops[index];
        const second = stops[index + 1];
        const leg = legs[getLegKey(first, second)];
        const legDistance = leg ? parseFloat(leg.distance) : 0;
        if (legDistance > 0) total += legDistance;
        else if (first.coords && second.coords) {
            total += calculateDistance(first.coords, second.coords);
        }
    }
    return total;
}

export function flattenCreatorStops(days = []) {
    return days.flatMap((day, dayIndex) => {
        const stops = day.stops || [];
        return stops.map((stop, stopIndex) => ({
            ...stop,
            color: day.color || stop.color,
            dayId: day.id,
            dayNumber: dayIndex + 1,
            marker_label: stops.length > 1
                ? `${dayIndex + 1}.${stopIndex + 1}`
                : `${dayIndex + 1}`
        }));
    });
}

export function reorderCreatorDays(days = [], sourceId, targetId) {
    if (sourceId === targetId) return days;
    const next = [...days];
    const sourceIndex = next.findIndex(day => day.id === sourceId);
    const targetIndex = next.findIndex(day => day.id === targetId);
    if (sourceIndex < 0 || targetIndex < 0) return days;
    const [moved] = next.splice(sourceIndex, 1);
    next.splice(targetIndex, 0, moved);
    return next;
}

/**
 * Moves a stop to the place of another one, or to the start or end of a day.
 *
 * @param {string|number} target The id of a stop, 'start' or 'end'.
 */
export function moveCreatorStop(days, stopId, targetDayId, target) {
    const sourceDay = days.find(day => (day.stops || []).some(stop => stop.id === stopId));
    const targetDay = days.find(day => day.id === targetDayId);
    if (!sourceDay || !targetDay || stopId === target) return days;

    const sourceIndex = sourceDay.stops.findIndex(stop => stop.id === stopId);
    const targetStops = targetDay.stops || [];
    let position = target === 'end' ? targetStops.length : targetStops.findIndex(stop => stop.id === target);
    if (target === 'start') position = 0;
    if (position < 0) return days;
    // Taking the stop out first moves later ones up, so that it lands after a target further down.
    if (sourceDay === targetDay && target === 'end') position -= 1;
    if (sourceDay === targetDay && sourceIndex === position) return days;

    const moved = sourceDay.stops[sourceIndex];
    return days.map(day => {
        if (day !== sourceDay && day !== targetDay) return day;
        const stops = (day.stops || []).filter(stop => stop !== moved);
        if (day === targetDay) stops.splice(position, 0, moved);
        return { ...day, stops };
    });
}

/**
 * Moves a day one place earlier (-1) or later (1).
 */
export function stepCreatorDay(days, dayId, step) {
    const target = days[days.findIndex(day => day.id === dayId) + step];
    return target ? reorderCreatorDays(days, dayId, target.id) : days;
}

/**
 * Moves a stop one place earlier (-1) or later (1). At the edge of a day it goes into the next one.
 */
export function stepCreatorStop(days, stopId, step) {
    const dayIndex = days.findIndex(day => (day.stops || []).some(stop => stop.id === stopId));
    if (dayIndex < 0) return days;
    const { id: dayId, stops } = days[dayIndex];
    const neighbour = stops[stops.findIndex(stop => stop.id === stopId) + step];
    if (neighbour) return moveCreatorStop(days, stopId, dayId, neighbour.id);
    const nextDay = days[dayIndex + step];
    return nextDay ? moveCreatorStop(days, stopId, nextDay.id, step < 0 ? 'end' : 'start') : days;
}

/**
 * Where a new stop starts: at the one before it, or else in the area of the tour.
 */
export function getNewStopCoords(days, dayId, mapCenter) {
    const dayIndex = days.findIndex(day => day.id === dayId);
    const located = (someDays) => someDays.flatMap(day => day.stops || []).filter(stop => Array.isArray(stop.coords));
    const before = located(days.slice(0, dayIndex + 1)).at(-1);

    return [...((before || located(days)[0])?.coords || mapCenter || [0, 0])];
}

/**
 * A calculated line does not fit any more once a stop has moved. A drawn one may, so it is kept.
 */
export function clearLinesOfMovedStop(legs, stopId) {
    let keptDrawnLine = false;
    const next = Object.fromEntries(Object.entries(legs).map(([key, leg]) => {
        if (!leg.geometry || !key.split('_').includes(String(stopId))) return [key, leg];
        if (DRAWN_MODES.includes(leg.mode)) {
            keptDrawnLine = true;
            return [key, leg];
        }
        return [key, { ...leg, geometry: '', distance: 0 }];
    }));

    return { legs: next, keptDrawnLine };
}

export const isDrawnLine = (leg) => DRAWN_MODES.includes(leg?.mode) && Boolean(leg.geometry);

export const DEFAULT_STOP_TYPE_LABELS = {
    landmark: __('Landmark'),
    accommodation: __('Accommodation'),
    meal: __('Meal'),
    transit: __('Transit'),
    activity: __('Activity')
};

const isOn = (value, fallback = false) => (value === undefined || value === null ? fallback : Number(value) === 1);

export function readCreatorSettings(tour) {
    return {
        name: tour.name || '',
        slug: tour.slug || '',
        year: tour.year || '',
        description: tour.description || '',
        content_sections: tour.content_sections || [],
        custom_fields: tour.custom_fields || [],
        documents: tour.documents || [],
        bp_integration: isOn(tour.bp_integration),
        bp_activity_enabled: isOn(tour.bp_activity_enabled, true),
        bp_activity_main_feed_override: isOn(tour.bp_activity_main_feed_override),
        bp_group_id: Number(tour.bp_group_id) || 0,
        bp_group_name: tour.bp_group_name || '',
        visibility: tour.visibility || '',
        participant_mode: tour.participant_mode || 'select_users',
        interaction_mode: tour.interaction_mode || 'participants_only',
        token_links_enabled: isOn(tour.token_links_enabled, true),
        token_link_generation_scope: tour.token_link_generation_scope || 'admins',
        timezone: tour.timezone || 'UTC',
        map_tile_url: tour.map_tile_url || 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
        map_provider_config: tour.map_provider_config && typeof tour.map_provider_config !== 'string'
            ? JSON.stringify(tour.map_provider_config, null, 2)
            : tour.map_provider_config || '',
        map_hide_labels: isOn(tour.map_hide_labels),
        loading_bg_url: tour.loading_bg_url || '',
        loading_icon_url: tour.loading_icon_url || '',
        disable_loading_screen: isOn(tour.disable_loading_screen),
        loading_min_time: tour.loading_min_time || 1500,
        enabled_views: tour.enabled_views || 'timeline,stories,map-only,slideshow',
        default_view: tour.default_view || 'timeline',
        mobile_default_view: tour.mobile_default_view || 'map-only',
        default_items_view: tour.default_items_view || 'all',
        available_map_layers: tour.available_map_layers || '',
        show_connecting_lines: isOn(tour.show_connecting_lines, true),
        group_proximate_stops: isOn(tour.group_proximate_stops, true),
        pin_style: tour.pin_style || 'circle',
        stop_type_labels: { ...DEFAULT_STOP_TYPE_LABELS, ...tour.stop_type_labels },
        ack_enable: isOn(tour.ack_enable),
        ack_title: tour.ack_title || __('Please Note'),
        ack_message: tour.ack_message || '',
        ack_button_text: tour.ack_button_text || __('I Understand'),
        map_annotations: tour.map_annotations || '',
        editor_details: tour.editor_details || [],
        participant_details: tour.participant_details || [],
        // Changes when the person asks for a new link.
        regenerate_token: 0
    };
}

const peopleIds = (people = []) => people.map(person => person.id).join(',');

export function serializeCreatorTourSettings(settings) {
    const {
        bp_group_name: groupName,
        editor_details: editors,
        participant_details: participants,
        ...fields
    } = settings;

    return {
        ...Object.fromEntries(Object.entries(fields).map(
            ([key, value]) => [key, typeof value === 'boolean' ? Number(value) : value]
        )),
        allowed_editors: peopleIds(editors),
        allowed_participants: peopleIds(participants),
        bp_group_id: parseInt(settings.bp_group_id, 10) || 0
    };
}

/**
 * Only what the person changed, so that nothing somebody else changed is put back.
 */
function getChangedSettings(settings, savedSettings) {
    const saved = serializeCreatorTourSettings(savedSettings);
    const changed = Object.fromEntries(
        Object.entries(serializeCreatorTourSettings(settings))
            .filter(([key, value]) => JSON.stringify(value) !== JSON.stringify(saved[key]))
    );
    if ('regenerate_token' in changed) changed.regenerate_token = true;
    return changed;
}

const VISIBILITY_LABELS = {
    public: __('Visible to everyone on the internet'),
    public_no_stories: __('Visible to everyone on the internet (stories cannot be added)'),
    logged_in: __('Visible to logged-in members'),
    bp_group: __('Visible to members of the linked group'),
    participants_only: __('Visible to participants and organisers')
};

export const describeAudience = ({ visibility }) => VISIBILITY_LABELS[visibility] || __('Visible to organisers');

/*
 * The draft: everything edited in the creator and what of it is saved.
 *
 * Days and stops keep the id they had when they were opened or added, so nothing on the screen
 * changes when they are saved. `ids` leads from that id to the one on the server, where it differs.
 */

/** The words of many older stops repeat the two times. They would stay behind when these change. */
export function changeStop(stop, key, value) {
    const isTime = key === 'start_time' || key === 'end_time';
    const repeatsTime = isTime && stop.time_string && stop.time_string.trim() === formatStopTime(stop.start_time, stop.end_time);
    return { ...stop, [key]: value, ...(repeatsTime ? { time_string: '' } : {}) };
}

export function createCreatorDraft(tour, days, revision) {
    const settings = readCreatorSettings(tour);
    const legs = readRouteLegs(tour.route_legs);
    return {
        days,
        settings,
        legs,
        ids: {},
        revision,
        overwrite: false,
        saved: { days, settings, legs, serverLegs: legs, distance: getRouteLegsTotalDistance(legs, flattenCreatorStops(days)) }
    };
}

const hasUnsavedDays = ({ days, overwrite, saved }) => overwrite || days !== saved.days;

export const hasUnsavedChanges = (draft) => (
    hasUnsavedDays(draft) || draft.settings !== draft.saved.settings || draft.legs !== draft.saved.legs
);

const getServerId = (draft, id) => draft.ids[id] ?? (String(id).startsWith('new') ? undefined : id);

/**
 * How many published days and stops would be deleted, if none of them were kept.
 */
export function getEmptiedItinerary({ days, saved }) {
    const stops = flattenCreatorStops(days);
    const savedStops = flattenCreatorStops(saved.days);
    const keepsAny = (items, savedItems) => savedItems.some(savedItem => items.some(item => item.id === savedItem.id));
    const emptied = (saved.days.length && !keepsAny(days, saved.days))
        || (savedStops.length && !keepsAny(stops, savedStops));

    return emptied ? { days: saved.days.length, stops: savedStops.length } : null;
}

/**
 * The days to send, or null if they are saved already.
 */
export function getItineraryToSave(draft) {
    if (!hasUnsavedDays(draft)) return null;
    // A day without a cover shows that of its first stop, so an unchanged one is not sent:
    // the server would take it for the day's own.
    const savedCovers = new Map(draft.overwrite ? [] : draft.saved.days.map(day => [day.id, day.image_url]));
    const isCoverUnchanged = day => savedCovers.has(day.id) && savedCovers.get(day.id) === day.image_url;
    return draft.days.map(day => ({
        ...day,
        ...(isCoverUnchanged(day) ? { image_url: undefined } : {}),
        id: getServerId(draft, day.id),
        stops: (day.stops || []).map(({ pendingUploads, placeNotSet, ...stop }) => ({
            ...stop,
            id: getServerId(draft, stop.id),
            image: stop.image || '',
            image_url: stop.image || ''
        }))
    }));
}

/**
 * @param sent     The draft as it was when it was sent. It may have been edited since.
 * @param response The server's answer, with the ids in the order in which they were sent.
 */
export function markItinerarySaved(draft, sent, response) {
    const ids = { ...draft.ids };
    const remember = (id, serverId) => {
        if (String(id) !== String(serverId)) ids[id] = serverId;
        else delete ids[id];
    };
    response.days.forEach((savedDay, dayIndex) => {
        const sentDay = sent.days[dayIndex];
        remember(sentDay.id, savedDay.id);
        savedDay.stops.forEach((stopId, stopIndex) => remember(sentDay.stops[stopIndex].id, stopId));
    });

    return {
        ...draft,
        ids,
        overwrite: false,
        revision: response.revision,
        saved: {
            ...draft.saved,
            days: sent.days,
            // Lines may have been changed by the person whose version was replaced.
            serverLegs: sent.overwrite ? {} : draft.saved.serverLegs
        }
    };
}

/**
 * Lines by the ids their stops have on the server.
 */
function getServerLegs(draft) {
    const stopIds = new Set(flattenCreatorStops(draft.days).map(stop => String(stop.id)));
    return Object.fromEntries(Object.entries(draft.legs).flatMap(([key, leg]) => {
        const [from, to] = key.split('_');
        const serverKey = `${getServerId(draft, from)}_${getServerId(draft, to)}`;
        return stopIds.has(from) && stopIds.has(to) ? [[serverKey, leg]] : [];
    }));
}

/**
 * The changed settings and lines to send, or null if they are saved already.
 */
export function getSettingsToSave(draft) {
    const payload = getChangedSettings(draft.settings, draft.saved.settings);
    const changedLegs = Object.entries(getServerLegs(draft)).filter(([key, leg]) => draft.saved.serverLegs[key] !== leg);
    if (changedLegs.length) {
        // The viewer cannot show a line that still has to be calculated, but it can show a straight one.
        payload.route_legs = Object.fromEntries(changedLegs.map(([key, leg]) => [
            key,
            needsGeneration(leg) ? { ...leg, mode: 'straight' } : leg
        ]));
    }
    const distance = getRouteLegsTotalDistance(draft.legs, flattenCreatorStops(draft.days));
    if (distance !== draft.saved.distance) payload.route_distance = distance;

    return Object.keys(payload).length ? payload : null;
}

export function markSettingsSaved(draft, sent, response) {
    let { settings } = draft;
    let savedSettings = sent.settings;
    // The server may have changed the address, for example because another tour has it.
    if (response?.slug && response.slug !== sent.settings.slug) {
        savedSettings = { ...savedSettings, slug: response.slug };
        if (settings === sent.settings) settings = savedSettings;
        else if (settings.slug === sent.settings.slug) settings = { ...settings, slug: response.slug };
    }

    return {
        ...draft,
        settings,
        revision: response?.revision ?? draft.revision,
        saved: {
            ...draft.saved,
            settings: savedSettings,
            legs: sent.legs,
            serverLegs: getServerLegs(sent),
            distance: getRouteLegsTotalDistance(sent.legs, flattenCreatorStops(sent.days))
        }
    };
}

export function validateMapProviderConfigDraft(value) {
    if (value === null || value === undefined || String(value).trim() === '') {
        return null;
    }
    let parsed = value;
    if (typeof value === 'string') {
        try {
            parsed = JSON.parse(value);
        } catch {
            throw new Error(__('Advanced map provider configuration is not valid JSON.'));
        }
    }
    if (
        !parsed
        || typeof parsed !== 'object'
        || Array.isArray(parsed)
        || Number(parsed.version) !== 1
        || !Array.isArray(parsed.providers)
        || parsed.providers.length === 0
    ) {
        throw new Error(__('Advanced map provider configuration must be a version 1 document with at least one provider.'));
    }
    return parsed;
}
