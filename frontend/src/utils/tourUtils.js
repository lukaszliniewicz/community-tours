import { formatDayDate } from './dayDate.js';
import { __, sprintf } from '../i18n';

export const calculateDistance = (coord1, coord2) => {
    if (!coord1 || !coord2 || (coord1[0] === 0 && coord1[1] === 0) || (coord2[0] === 0 && coord2[1] === 0)) return 0;
    const R = 6371; // Earth radius in km
    const dLat = (coord2[0] - coord1[0]) * Math.PI / 180;
    const dLon = (coord2[1] - coord1[1]) * Math.PI / 180;
    const a = Math.sin(dLat/2) * Math.sin(dLat/2) + Math.cos(coord1[0] * Math.PI / 180) * Math.cos(coord2[0] * Math.PI / 180) * Math.sin(dLon/2) * Math.sin(dLon/2);
    return R * (2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a))); 
};

export const calculateFilteredStops = (baseStops, routeLegs, isUnfiltered) => {
    return baseStops.map((stop, i, arr) => {
        let dynamicDistanceFromPrev = 0;
        let dynamicDistanceToNext = 0;
        let isEstimate = true;

        if (i > 0) {
            const prevStop = arr[i - 1];
            const legKey = `${prevStop.id}_${stop.id}`;
            if (isUnfiltered && routeLegs[legKey] && routeLegs[legKey].distance) {
                dynamicDistanceFromPrev = parseFloat(routeLegs[legKey].distance) || 0;
                isEstimate = routeLegs[legKey].mode === 'straight';
            } else {
                dynamicDistanceFromPrev = calculateDistance(prevStop.coords, stop.coords);
            }
        }

        if (i < arr.length - 1) {
            const nextStop = arr[i + 1];
            const legKey = `${stop.id}_${nextStop.id}`;
            const legDist = routeLegs[legKey] ? parseFloat(routeLegs[legKey].distance) : 0;

            if (isUnfiltered && legDist > 0) {
                dynamicDistanceToNext = legDist;
                isEstimate = routeLegs[legKey].mode === 'straight';
            } else {
                dynamicDistanceToNext = calculateDistance(stop.coords, nextStop.coords);
                isEstimate = true;
            }
        }

        return { ...stop, dynamicDistanceFromPrev, dynamicDistanceToNext, isDistanceEstimate: isEstimate };
    });
};

export const formatDistance = (dist, isEstimate = false) => {
    if (!dist || dist === 0) return '';
    const prefix = isEstimate ? '~ ' : '';
    if (dist < 1) return prefix + sprintf(__('%s m'), Math.round(dist * 1000));
    return prefix + sprintf(__('%s km'), dist.toFixed(1));
};

export const TRANSIT_MODES = {
    walk: { label: __('Walk'), icon: 'person-walking' },
    taxi: { label: __('Taxi / Rideshare'), icon: 'taxi' },
    bus: { label: __('Bus / Coach'), icon: 'bus' },
    train: { label: __('Train'), icon: 'train' },
    subway: { label: __('Subway / Metro'), icon: 'train-subway' },
    tram: { label: __('Tram / Light Rail'), icon: 'train-tram' },
    ferry: { label: __('Ferry'), icon: 'ship' },
    flight: { label: __('Flight'), icon: 'plane' },
    car: { label: __('Private Car'), icon: 'car' },
    other: { label: __('Other'), icon: 'arrow-right-long' }
};

export const formatStopTime = (start, end, custom) => {
    let timeStr = '';
    if (start && end) {
        if (start === end) {
            timeStr = start;
        } else {
            timeStr = `${start} - ${end}`;
        }
    } else if (start) {
        timeStr = start;
    } else if (end) {
        timeStr = end;
    }

    // Many stops have the same time in the words again.
    if (custom && custom.trim() !== timeStr) {
        return timeStr ? `${timeStr} (${custom})` : custom;
    }
    return timeStr;
};

export const getStopCustomData = (stop = {}) => (
    stop && stop.custom_data && typeof stop.custom_data === 'object' && !Array.isArray(stop.custom_data)
        ? stop.custom_data
        : {}
);

export const getStopAddress = (stop = {}) => {
    const safeStop = stop || {};
    return safeStop.address || safeStop.location || safeStop.location_name || '';
};

export const getStopLocationDetail = (stop = {}) => {
    const safeStop = stop || {};
    const customData = getStopCustomData(stop);
    return safeStop.location_detail || customData.location_detail || '';
};

export const getAccommodationDetails = (stop = {}) => {
    const safeStop = stop || {};
    const customData = getStopCustomData(stop);
    return {
        checkIn: safeStop.accommodation_check_in || customData.accommodation_check_in || '',
        checkOut: safeStop.accommodation_check_out || customData.accommodation_check_out || '',
        phone: safeStop.accommodation_phone || customData.accommodation_phone || '',
        email: safeStop.accommodation_email || customData.accommodation_email || ''
    };
};

const normalizeAccommodationKey = (value) => String(value || '').trim().toLowerCase().replace(/\s+/g, ' ');

const isIsoDate = (value) => /^\d{4}-\d{2}-\d{2}$/.test(String(value || ''));

const getDayDisplayLabel = (day = {}) => formatDayDate(day) || (day.day_number ? sprintf(__('Day %s'), day.day_number) : __('Tour day'));

const getRangeLabel = (startLabel, endLabel) => {
    if (!startLabel && !endLabel) return '';
    if (!endLabel || startLabel === endLabel) return startLabel;
    if (!startLabel) return endLabel;
    return `${startLabel} - ${endLabel}`;
};

const getFirstValue = (items, getter) => {
    for (const item of items) {
        const value = getter(item);
        if (value) return value;
    }
    return '';
};

const rangesOverlap = (aStart, aEnd, bStart, bEnd) => aStart <= bEnd && bStart <= aEnd;

export const buildAccommodationEntries = (itinerary = []) => {
    const dateToDayIndex = new Map();
    itinerary.forEach((day, dayIndex) => {
        if (day.actual_date) dateToDayIndex.set(day.actual_date, dayIndex);
    });

    const accommodationStops = [];
    itinerary.forEach((day, dayIndex) => {
        (day.stops || []).forEach((stop, stopIndex) => {
            if (stop.type === 'accommodation') {
                accommodationStops.push({ day, dayIndex, stop, stopIndex, details: getAccommodationDetails(stop) });
            }
        });
    });

    const createEntry = ({ source, dayIndex, stop, stops = [stop], startLabel, endLabel, startDate = '', endDate = '', startDayIndex = dayIndex, endDayIndex = dayIndex }) => {
        const details = stops.map(item => getAccommodationDetails(item));
        const address = getFirstValue(stops, item => getStopAddress(item));
        const addressKey = normalizeAccommodationKey(address || stop.title);
        return {
            id: `${source}-${stop.id || dayIndex}-${startDate || startDayIndex}-${endDate || endDayIndex}`,
            source,
            stop,
            stops,
            stopId: stop.id,
            title: stop.title,
            address,
            addressKey,
            locationDetail: getFirstValue(stops, item => getStopLocationDetail(item)),
            phone: getFirstValue(details, item => item.phone),
            email: getFirstValue(details, item => item.email),
            website: getFirstValue(stops, item => item.website),
            gmaps: getFirstValue(stops, item => item.gmaps),
            coords: getFirstValue(stops, item => item.coords && (item.coords[0] !== 0 || item.coords[1] !== 0) ? item.coords : null),
            dateLabel: getRangeLabel(startLabel, endLabel),
            startDate,
            endDate,
            startDayIndex,
            endDayIndex,
            sortKey: startDate || `${String(startDayIndex).padStart(4, '0')}-${String(stop.sort_order || 0).padStart(4, '0')}`
        };
    };

    const explicitEntries = accommodationStops
        .filter(item => item.details.checkIn || item.details.checkOut)
        .map(item => {
            const startDate = item.details.checkIn || item.day.actual_date || '';
            const endDate = item.details.checkOut || startDate;
            const mappedStartIndex = dateToDayIndex.has(startDate) ? dateToDayIndex.get(startDate) : item.dayIndex;
            const mappedEndIndex = dateToDayIndex.has(endDate) ? dateToDayIndex.get(endDate) : mappedStartIndex;
            return createEntry({
                source: 'explicit',
                dayIndex: item.dayIndex,
                stop: item.stop,
                startDate,
                endDate,
                startLabel: item.details.checkIn ? formatDayDate({ date_string: item.details.checkIn }) : getDayDisplayLabel(item.day),
                endLabel: item.details.checkOut ? formatDayDate({ date_string: item.details.checkOut }) : (item.details.checkIn ? formatDayDate({ date_string: item.details.checkIn }) : getDayDisplayLabel(item.day)),
                startDayIndex: mappedStartIndex,
                endDayIndex: mappedEndIndex
            });
        });

    const fallbackRuns = [];
    accommodationStops
        .filter(item => !item.details.checkIn && !item.details.checkOut)
        .forEach(({ day, dayIndex, stop }) => {
            const addressKey = normalizeAccommodationKey(getStopAddress(stop) || stop.title);
            // The same place today or the day before is one stay.
            const run = fallbackRuns.find(other => other.addressKey === addressKey && dayIndex <= other.endDayIndex + 1);
            if (run) {
                run.stops.push(stop);
                run.endDay = day;
                run.endDayIndex = dayIndex;
            } else {
                fallbackRuns.push({
                    addressKey,
                    stops: [stop],
                    startDay: day,
                    endDay: day,
                    startDayIndex: dayIndex,
                    endDayIndex: dayIndex
                });
            }
        });

    const fallbackEntries = fallbackRuns
        .filter(run => !explicitEntries.some(entry => entry.addressKey === run.addressKey && rangesOverlap(entry.startDayIndex, entry.endDayIndex, run.startDayIndex, run.endDayIndex)))
        .map(run => createEntry({
            source: 'inferred',
            dayIndex: run.startDayIndex,
            stop: run.stops[0],
            stops: run.stops,
            startDate: run.startDay.actual_date || '',
            endDate: run.endDay.actual_date || '',
            startLabel: getDayDisplayLabel(run.startDay),
            endLabel: getDayDisplayLabel(run.endDay),
            startDayIndex: run.startDayIndex,
            endDayIndex: run.endDayIndex
        }));

    return [...explicitEntries, ...fallbackEntries].sort((a, b) => a.sortKey.localeCompare(b.sortKey));
};

const parseTimeMatchToMinutes = (hoursValue, minutesValue = '0', meridiemValue = '') => {
    let hours = Number(hoursValue);
    const minutes = Number(minutesValue || 0);
    const meridiem = String(meridiemValue || '').toLowerCase().replace(/\./g, '');

    if (Number.isNaN(hours) || Number.isNaN(minutes) || minutes < 0 || minutes > 59) return null;

    if (meridiem) {
        if (hours < 1 || hours > 12) return null;
        if (meridiem === 'pm' && hours !== 12) hours += 12;
        if (meridiem === 'am' && hours === 12) hours = 0;
    } else if (hours < 0 || hours > 23) {
        return null;
    }

    return hours * 60 + minutes;
};

export const parseTimeToMinutes = (time) => {
    if (!time || typeof time !== 'string') return null;
    const match = time.trim().match(/^(\d{1,2})(?::(\d{2}))?(?::\d{2})?\s*([ap]\.m\.|[ap]m)?/i);
    if (!match || (!match[2] && !match[3])) return null;
    return parseTimeMatchToMinutes(match[1], match[2], match[3]);
};

const extractTimesFromText = (value) => {
    if (!value || typeof value !== 'string') return [];
    const matches = value.matchAll(/\b(\d{1,2})(?::(\d{2}))?(?::\d{2})?\s*([ap]\.m\.|[ap]m)?\b/gi);
    const times = [];

    for (const match of matches) {
        if (!match[2] && !match[3]) continue;
        const minutes = parseTimeMatchToMinutes(match[1], match[2], match[3]);
        if (minutes !== null) times.push(minutes);
    }

    return times;
};

const getStopScheduleTimes = (stop = {}) => {
    const start = parseTimeToMinutes(stop.start_time);
    const end = parseTimeToMinutes(stop.end_time);

    if (start !== null || end !== null) return { start, end };

    const customTimes = extractTimesFromText(stop.time_string);
    return {
        start: customTimes[0] ?? null,
        end: customTimes[1] ?? null
    };
};

const getDateMinuteIndex = (date) => {
    if (!isIsoDate(date)) return null;
    const [year, month, day] = date.split('-').map(Number);
    return Date.UTC(year, month - 1, day) / 60000;
};

const getScheduleDistance = (dayStartIndex, schedule, nowIndex) => {
    let startIndex = schedule.start !== null ? dayStartIndex + schedule.start : null;
    let endIndex = schedule.end !== null ? dayStartIndex + schedule.end : null;

    if (startIndex !== null && endIndex !== null && endIndex < startIndex) {
        endIndex += 24 * 60;
    }

    if (startIndex !== null && endIndex !== null) {
        if (startIndex <= nowIndex && nowIndex <= endIndex) return 0;
        return Math.min(Math.abs(nowIndex - startIndex), Math.abs(nowIndex - endIndex));
    }

    const pointIndex = startIndex ?? endIndex;
    return pointIndex !== null ? Math.abs(nowIndex - pointIndex) : null;
};

const getScheduleReferenceIndex = (dayStartIndex, schedule, nowIndex) => {
    let startIndex = schedule.start !== null ? dayStartIndex + schedule.start : null;
    let endIndex = schedule.end !== null ? dayStartIndex + schedule.end : null;

    if (startIndex !== null && endIndex !== null && endIndex < startIndex) {
        endIndex += 24 * 60;
    }

    if (startIndex !== null && endIndex !== null) {
        if (startIndex <= nowIndex && nowIndex <= endIndex) return nowIndex;
        return nowIndex < startIndex ? startIndex : endIndex;
    }

    return startIndex ?? endIndex;
};

const parseOffsetTimeZone = (timeZone) => {
    const match = String(timeZone || '').match(/^([+-])(\d{2}):(\d{2})$/);
    if (!match) return null;
    const sign = match[1] === '+' ? 1 : -1;
    return sign * ((Number(match[2]) * 60) + Number(match[3]));
};

/** A new tour says UTC until its organiser chooses the zone it takes place in. */
export const hasTimeZone = ({ timezone } = {}) => {
    if (!timezone || timezone === 'UTC' || timezone === '+00:00') return false;
    if (parseOffsetTimeZone(timezone) !== null) return true;
    try {
        new Intl.DateTimeFormat('en-GB', { timeZone: timezone });
        return true;
    } catch {
        return false;
    }
};

export const getTourNowParts = (timeZone, now = new Date()) => {
    const offsetMinutes = parseOffsetTimeZone(timeZone);
    if (offsetMinutes !== null) {
        const shifted = new Date(now.getTime() + offsetMinutes * 60000);
        return {
            date: shifted.toISOString().slice(0, 10),
            minutes: shifted.getUTCHours() * 60 + shifted.getUTCMinutes(),
            hour: shifted.getUTCHours()
        };
    }

    try {
        const formatter = new Intl.DateTimeFormat('en-CA', {
            timeZone: timeZone || 'UTC',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23'
        });
        const parts = Object.fromEntries(formatter.formatToParts(now).map(part => [part.type, part.value]));
        const hour = Number(parts.hour === '24' ? '0' : parts.hour);
        const minute = Number(parts.minute || 0);
        return {
            date: `${parts.year}-${parts.month}-${parts.day}`,
            minutes: hour * 60 + minute,
            hour
        };
    } catch (e) {
        const fallback = new Date(now);
        return {
            date: fallback.toISOString().slice(0, 10),
            minutes: fallback.getUTCHours() * 60 + fallback.getUTCMinutes(),
            hour: fallback.getUTCHours()
        };
    }
};

export const getCurrentStopForTour = (itinerary = [], tourDetails = {}, now = new Date()) => {
    const datedDays = itinerary
        .filter(day => /^\d{4}-\d{2}-\d{2}$/.test(day?.actual_date || ''))
        .sort((a, b) => a.actual_date.localeCompare(b.actual_date));

    if (!datedDays.length) return null;

    const tourNow = getTourNowParts(tourDetails?.timezone || 'UTC', now);
    const nowDateIndex = getDateMinuteIndex(tourNow.date);
    if (nowDateIndex === null) return null;

    const nowIndex = nowDateIndex + tourNow.minutes;
    const firstDate = datedDays[0].actual_date;
    const lastDate = datedDays[datedDays.length - 1].actual_date;

    if (tourNow.date < firstDate || tourNow.date > lastDate) return null;

    const getTimedStops = (days) => days.flatMap(({ day, dayIndex }) => {
        const dayStartIndex = getDateMinuteIndex(day.actual_date);
        if (dayStartIndex === null) return [];

        return (day.stops || []).map((stop, stopIndex) => {
            const schedule = getStopScheduleTimes(stop);
            const distance = getScheduleDistance(dayStartIndex, schedule, nowIndex);
            const referenceIndex = getScheduleReferenceIndex(dayStartIndex, schedule, nowIndex);

            return distance === null ? null : {
                stop,
                dayIndex,
                stopIndex,
                distance,
                referenceIndex
            };
        }).filter(Boolean);
    });

    const getClosestTimedStop = (timedStops) => {
        if (!timedStops.length) return null;

        return [...timedStops].sort((a, b) => {
            if (a.distance !== b.distance) return a.distance - b.distance;

            const aIsFuture = a.referenceIndex >= nowIndex;
            const bIsFuture = b.referenceIndex >= nowIndex;
            if (aIsFuture !== bIsFuture) return aIsFuture ? -1 : 1;

            if (a.dayIndex !== b.dayIndex) return a.dayIndex - b.dayIndex;
            return a.stopIndex - b.stopIndex;
        })[0].stop;
    };

    const todayIndex = datedDays.findIndex(day => day.actual_date === tourNow.date);
    const today = todayIndex >= 0 ? datedDays[todayIndex] : null;
    const stops = today?.stops || [];

    if (stops.length) {
        const currentDayStop = getClosestTimedStop(getTimedStops([{ day: today, dayIndex: todayIndex }]));
        return currentDayStop || (tourNow.hour >= 21 ? stops[stops.length - 1] : stops[0]);
    }

    const timedStops = getTimedStops(datedDays.map((day, dayIndex) => ({ day, dayIndex })));
    const closestTimedStop = getClosestTimedStop(timedStops);
    if (closestTimedStop) return closestTimedStop;

    const nearestDay = datedDays
        .filter(day => (day.stops || []).length > 0)
        .map(day => ({ day, distance: Math.abs(getDateMinuteIndex(day.actual_date) - nowDateIndex) }))
        .sort((a, b) => a.distance - b.distance)[0]?.day;

    return nearestDay?.stops?.[0] || null;
};

export const isTourDateActive = (itinerary = [], tourDetails = {}, now = new Date()) => {
    const datedDays = itinerary
        .filter(day => /^\d{4}-\d{2}-\d{2}$/.test(day?.actual_date || ''))
        .sort((a, b) => a.actual_date.localeCompare(b.actual_date));

    if (!datedDays.length) return false;

    const tourNow = getTourNowParts(tourDetails?.timezone || 'UTC', now);
    const firstDate = datedDays[0].actual_date;
    const lastDate = datedDays[datedDays.length - 1].actual_date;

    return tourNow.date >= firstDate && tourNow.date <= lastDate;
};

export const STOP_ARCHETYPES = {
    landmark: { defaultLabel: __('Landmark'), icon: 'camera', color: 'bg-purple-100 text-purple-700 border-purple-200' },
    activity: { defaultLabel: __('Activity'), icon: 'star', color: 'bg-emerald-100 text-emerald-700 border-emerald-200' },
    accommodation: { defaultLabel: __('Accommodation'), icon: 'bed', color: 'bg-blue-100 text-blue-700 border-blue-200' },
    meal: { defaultLabel: __('Meal'), icon: 'utensils', color: 'bg-orange-100 text-orange-700 border-orange-200' },
    transit: { defaultLabel: __('Transit'), icon: 'train', color: 'bg-slate-100 text-slate-700 border-slate-200' }
};
