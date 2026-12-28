import { LANGUAGE } from '../i18n';

const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})$/;

const DAY = { day: 'numeric', month: 'short' };

const formatIsoDate = (value, options = DAY) => {
    const match = ISO_DATE.exec(value);
    if (!match) return '';
    const [, year, month, day] = match.map(Number);
    const date = new Date(Date.UTC(year, month - 1, day));
    if (date.getUTCMonth() !== month - 1) return '';
    // Formatted in UTC so that no time zone can move it to another day.
    return date.toLocaleDateString(LANGUAGE, { ...options, timeZone: 'UTC' });
};

/**
 * Every date outside the tour's own days reads "24 Dec 2026", in the language of the
 * website whatever that of the browser is. Takes a calendar date or a moment; anything else is
 * returned as it was written.
 */
export function formatDate(value) {
    if (!value) return '';
    const options = { ...DAY, year: 'numeric' };
    const calendarDate = formatIsoDate(String(value).trim(), options);
    if (calendarDate) return calendarDate;
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleDateString(LANGUAGE, options);
}

/** "14–20 Sept 2027", for two calendar dates. */
export function formatDateRange(first, last) {
    if (!formatIsoDate(first) || !formatIsoDate(last)) return formatDate(first || last);
    return new Intl.DateTimeFormat(LANGUAGE, { ...DAY, year: 'numeric', timeZone: 'UTC' }).formatRange(new Date(first), new Date(last));
}

/** "24 Dec 2026, 14:05" */
export function formatDateTime(value) {
    const date = new Date(value);
    if (!value || Number.isNaN(date.getTime())) return formatDate(value);
    return `${formatDate(date)}, ${date.toLocaleTimeString(LANGUAGE, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })}`;
}

/**
 * The date shown for a day: the organiser's own label as written, otherwise the
 * calendar date. A label such as "Day 1" is never read as a date, and one that
 * only repeats the heading beside it is left out.
 */
export function formatDayDate(day, heading = '') {
    const label = String(day?.date_string || '').trim();
    if (label && label === heading) return formatIsoDate(String(day?.actual_date || '').trim());
    if (label) return formatIsoDate(label) || label;
    return formatIsoDate(String(day?.actual_date || '').trim());
}
