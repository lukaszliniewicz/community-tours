export const normalizeDateString = (value = '') => {
    const match = String(value || '').match(/^(\d{4})[-:](\d{2})[-:](\d{2})/);
    return match ? `${match[1]}-${match[2]}-${match[3]}` : '';
};

export const getDateOrdinal = (dateString) => {
    const match = normalizeDateString(dateString).match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (!match) return null;
    return Math.floor(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])) / 86400000);
};

const parseOffsetMinutes = (value = '') => {
    const match = String(value || '').trim().match(/^([+-])(\d{2}):?(\d{2})$/);
    if (!match) return null;
    const sign = match[1] === '+' ? 1 : -1;
    return sign * ((Number(match[2]) * 60) + Number(match[3]));
};

const getExifDateParts = (value) => {
    if (!value) return null;

    if (value instanceof Date && !Number.isNaN(value.getTime())) {
        return {
            year: value.getFullYear(),
            month: value.getMonth() + 1,
            day: value.getDate(),
            hour: value.getHours(),
            minute: value.getMinutes(),
            second: value.getSeconds()
        };
    }

    const match = String(value).match(/(\d{4})[:-](\d{2})[:-](\d{2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?/);
    if (!match) return null;

    return {
        year: Number(match[1]),
        month: Number(match[2]),
        day: Number(match[3]),
        hour: Number(match[4] || 0),
        minute: Number(match[5] || 0),
        second: Number(match[6] || 0)
    };
};

const formatInstantInTimeZone = (ms, timeZone = 'UTC') => {
    try {
        const formatter = new Intl.DateTimeFormat('en-CA', {
            timeZone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            hour12: false
        });
        const parts = Object.fromEntries(formatter.formatToParts(new Date(ms)).map(part => [part.type, part.value]));
        const hour = Number(parts.hour === '24' ? 0 : parts.hour);
        return {
            date: `${parts.year}-${parts.month}-${parts.day}`,
            minutes: hour * 60 + Number(parts.minute),
            source: 'utc'
        };
    } catch (e) {
        const fallback = new Date(ms);
        return {
            date: fallback.toISOString().slice(0, 10),
            minutes: fallback.getUTCHours() * 60 + fallback.getUTCMinutes(),
            source: 'utc'
        };
    }
};

const getDatePartsFromValue = (value) => {
    if (!value) return null;

    if (value instanceof Date && !Number.isNaN(value.getTime())) {
        return {
            date: `${value.getFullYear()}-${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`,
            minutes: value.getHours() * 60 + value.getMinutes()
        };
    }

    if (typeof value === 'string') {
        const exifMatch = value.match(/^(\d{4})[:-](\d{2})[:-](\d{2})[ T](\d{1,2}):(\d{2})/);
        if (exifMatch) {
            return {
                date: `${exifMatch[1]}-${exifMatch[2]}-${exifMatch[3]}`,
                minutes: Number(exifMatch[4]) * 60 + Number(exifMatch[5])
            };
        }

        const parsed = new Date(value);
        if (!Number.isNaN(parsed.getTime())) return getDatePartsFromValue(parsed);
    }

    return null;
};

const getGpsTimeParts = (value) => {
    if (!value) return null;
    if (Array.isArray(value)) {
        const [hour, minute, second] = value.map(Number);
        if ([hour, minute, second].some(Number.isNaN)) return null;
        return { hour, minute, second: Math.floor(second || 0) };
    }

    const match = String(value).match(/(\d{1,2})(?::|,\s*)(\d{1,2})(?::|,\s*)?(\d+(?:\.\d+)?)?/);
    if (!match) return null;
    return { hour: Number(match[1]), minute: Number(match[2]), second: Math.floor(Number(match[3] || 0)) };
};

const uniqueCaptureCandidates = (candidates = []) => {
    const seen = new Set();
    return candidates.filter(candidate => {
        if (!candidate?.date) return false;
        const key = `${candidate.date}-${candidate.minutes ?? ''}`;
        if (seen.has(key)) return false;
        seen.add(key);
        return true;
    });
};

export const getCaptureCandidates = (metadata = {}, tourTimeZone = 'UTC') => {
    const candidates = [];
    // When a photo was edited says nothing about where it was taken.
    const hasCaptureTime = Boolean(metadata.DateTimeOriginal || metadata.CreateDate || metadata.MediaCreateDate || metadata.TrackCreateDate);
    const offsetCandidates = [
        ['DateTimeOriginal', 'OffsetTimeOriginal'],
        ['CreateDate', 'OffsetTimeDigitized'],
        ...(hasCaptureTime ? [] : [['ModifyDate', 'OffsetTime']])
    ];

    offsetCandidates.forEach(([dateKey, offsetKey]) => {
        const dateParts = getExifDateParts(metadata[dateKey]);
        const offsetMinutes = parseOffsetMinutes(metadata[offsetKey] || metadata.OffsetTimeOriginal || metadata.OffsetTime);
        if (!dateParts || offsetMinutes === null) return;
        const utcMs = Date.UTC(dateParts.year, dateParts.month - 1, dateParts.day, dateParts.hour, dateParts.minute, dateParts.second || 0) - (offsetMinutes * 60000);
        candidates.push({ ...formatInstantInTimeZone(utcMs, tourTimeZone), source: offsetKey });
    });

    const gpsDateParts = getExifDateParts(metadata.GPSDateStamp);
    const gpsTimeParts = getGpsTimeParts(metadata.GPSTimeStamp);
    if (gpsDateParts && gpsTimeParts) {
        const utcMs = Date.UTC(gpsDateParts.year, gpsDateParts.month - 1, gpsDateParts.day, gpsTimeParts.hour, gpsTimeParts.minute, gpsTimeParts.second || 0);
        candidates.push({ ...formatInstantInTimeZone(utcMs, tourTimeZone), source: 'gps' });
    }

    const localCandidates = [
        metadata.DateTimeOriginal,
        metadata.CreateDate,
        metadata.MediaCreateDate,
        metadata.TrackCreateDate,
        hasCaptureTime ? null : metadata.ModifyDate
    ];

    for (const candidate of localCandidates) {
        const parts = getDatePartsFromValue(candidate);
        if (parts?.date) candidates.push({ ...parts, source: 'local' });
    }

    return uniqueCaptureCandidates(candidates);
};

export const getTemporalDistanceMinutes = (capture, schedule = {}) => {
    const captureDateOrdinal = getDateOrdinal(capture?.date);
    if (captureDateOrdinal === null || schedule.dateOrdinal === null || schedule.dateOrdinal === undefined) return null;

    const dayDistance = Math.abs(captureDateOrdinal - schedule.dateOrdinal) * 1440;
    if (capture.minutes === null || capture.minutes === undefined) return dayDistance;
    if (schedule.startMinutes === null && schedule.endMinutes === null) return dayDistance;

    const captureAbs = captureDateOrdinal * 1440 + capture.minutes;
    const startAbs = schedule.startMinutes !== null ? schedule.dateOrdinal * 1440 + schedule.startMinutes : null;
    let endAbs = schedule.endMinutes !== null ? schedule.dateOrdinal * 1440 + schedule.endMinutes : null;
    if (startAbs !== null && endAbs !== null && endAbs < startAbs) endAbs += 1440;

    if (startAbs !== null && endAbs !== null) {
        if (captureAbs >= startAbs && captureAbs <= endAbs) return 0;
        return Math.min(Math.abs(captureAbs - startAbs), Math.abs(captureAbs - endAbs));
    }

    const targetAbs = startAbs ?? endAbs;
    return targetAbs === null ? dayDistance : Math.abs(captureAbs - targetAbs);
};

export const getBestTemporalDistanceMinutes = (captureCandidates = [], schedule = {}) => {
    let best = null;
    captureCandidates.forEach(candidate => {
        const distanceMinutes = getTemporalDistanceMinutes(candidate, schedule);
        if (distanceMinutes === null) return;
        if (best === null || distanceMinutes < best) best = distanceMinutes;
    });
    return best;
};

const normalizeExifOrientation = (value) => {
    const orientation = Number(value);
    return Number.isInteger(orientation) && orientation >= 1 && orientation <= 8 ? orientation : null;
};

export const extractMediaMetadata = async (file, tourTimeZone = 'UTC') => {
    const result = {
        lat: null,
        lng: null,
        capturedDate: '',
        capturedMinutes: null,
        captureCandidates: [],
        orientation: null
    };

    if (!file) return result;

    try {
        const exifr = await import('exifr');
        try {
            const gps = await exifr.gps(file);
            if (gps && Number.isFinite(Number(gps.latitude)) && Number.isFinite(Number(gps.longitude))) {
                result.lat = Number(gps.latitude);
                result.lng = Number(gps.longitude);
            }
        } catch (e) {}

        try {
            const metadata = await exifr.parse(file, {
                pick: ['DateTimeOriginal', 'CreateDate', 'ModifyDate', 'MediaCreateDate', 'TrackCreateDate', 'OffsetTimeOriginal', 'OffsetTimeDigitized', 'OffsetTime', 'GPSDateStamp', 'GPSTimeStamp', 'Orientation']
            });
            result.captureCandidates = getCaptureCandidates(metadata || {}, tourTimeZone);
            if (result.captureCandidates.length > 0) {
                result.capturedDate = result.captureCandidates[0].date;
                result.capturedMinutes = result.captureCandidates[0].minutes;
            }
            result.orientation = normalizeExifOrientation(metadata?.Orientation);
        } catch (e) {}
    } catch (e) {}

    return result;
};
