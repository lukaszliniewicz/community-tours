import { getTourNowParts, hasTimeZone, parseTimeToMinutes } from '../../utils/tourUtils.js';

// MySQL may answer 0000-00-00 for no date.
const ISO_DATE = /^[1-9]\d{3}-\d{2}-\d{2}$/;

/**
 * Whether a calendar that updates itself makes sense for this tour: 'ready', '' for not at all, or
 * 'needs-time-zone', which only organisers get to see, because they can do something about it.
 */
export function getCalendarOffer({ canEdit, itinerary, savedAt, tourDetails }, now = new Date()) {
  const days = itinerary.filter((day) => ISO_DATE.test(day.actual_date || ''));
  const today = getTourNowParts(tourDetails?.timezone, now).date;
  if (savedAt || days.every((day) => day.actual_date < today)) return '';

  const hasTimes = days.some((day) => (day.stops || []).some((stop) => parseTimeToMinutes(stop.start_time) !== null));
  if (!hasTimes || hasTimeZone(tourDetails)) return 'ready';
  return canEdit ? 'needs-time-zone' : '';
}

/** What a calendar app reads. A public tour needs no key. */
export const getCalendarAddress = (homeUrl, tourId, key = '') => `${homeUrl}?ct_calendar=${tourId}${key && `-${key}`}.ics`;

/** Opens the calendar app of an iPhone, iPad or Mac, which then asks whether to subscribe. */
export const getAppleLink = (address) => address.replace(/^https?:/, 'webcal:');

/** Google asks whether to add the calendar, in a browser on a computer only. */
export const getGoogleLink = (address) => `https://calendar.google.com/calendar/r?cid=${encodeURIComponent(getAppleLink(address))}`;

/** An iPad says that it is a Mac, and can do what a Mac can. */
export const readDevice = (userAgent) => ({
  hasAppleCalendar: /iPhone|iPad|iPod|Macintosh/.test(userAgent),
  isAndroid: /Android/.test(userAgent),
  isPhone: /iPhone|iPad|iPod|Android/.test(userAgent),
});
