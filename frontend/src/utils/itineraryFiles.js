import { stripHtml } from './mediaUtils.js';
import { getLegLines } from './routeLines.js';
import { formatStopTime, getStopAddress, getStopLocationDetail, getTourNowParts, hasTimeZone, parseTimeToMinutes } from './tourUtils.js';
import { __, sprintf } from '../i18n.js';

// MySQL may answer 0000-00-00 for no date.
const ISO_DATE = /^[1-9]\d{3}-\d{2}-\d{2}$/;
const MINUTES_IN_A_DAY = 24 * 60;
const MAX_DESCRIPTION = 600;

const encoder = new TextEncoder();

/** Calendar programs expect lines of at most 75 bytes; the rest continues after a space. */
const foldLine = (line) => {
  const lines = [''];
  let length = 0;
  for (const character of line) {
    const size = encoder.encode(character).length;
    if (length + size > 75) {
      lines.push(' ');
      length = 1;
    }
    lines[lines.length - 1] += character;
    length += size;
  }
  return lines.join('\r\n');
};

/** Control characters are not allowed at all, and one of them can make an app refuse everything. */
const escapeText = (text) => String(text)
  // eslint-disable-next-line no-control-regex
  .replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g, '')
  .replace(/\\/g, '\\\\')
  .replace(/([,;])/g, '\\$1')
  .replace(/\r?\n/g, '\\n');

/** The time as if it were in UTC, in milliseconds. */
const toMilliseconds = (date, minutes = 0) => {
  const [year, month, day] = date.split('-').map(Number);
  return Date.UTC(year, month - 1, day, 0, minutes);
};
const writeTime = (milliseconds) => new Date(milliseconds).toISOString().replace(/[-:]|\.\d{3}/g, '');
const shiftDate = (date, days) => writeTime(toMilliseconds(date, days * MINUTES_IN_A_DAY)).slice(0, 8);

/** The moment at which clocks in the time zone show this time. */
const toMoment = (date, minutes, timeZone) => {
  const local = toMilliseconds(date, minutes);
  const offsetAt = (moment) => {
    const clock = getTourNowParts(timeZone, new Date(moment));
    return toMilliseconds(clock.date, clock.minutes) - moment;
  };
  return local - offsetAt(local - offsetAt(local));
};

const getPlace = (stop) => [getStopLocationDetail(stop), getStopAddress(stop)].filter(Boolean).join(', ');

const describeStop = (stop) => {
  const text = [...stripHtml(stop.desc || '')];
  return text.length > MAX_DESCRIPTION ? `${text.slice(0, MAX_DESCRIPTION - 1).join('').trimEnd()}…` : text.join('');
};

export const hasCalendarDates = (itinerary = []) => itinerary.some((day) => ISO_DATE.test(day?.actual_date || ''));

/**
 * The tour as a calendar file: every day as an all-day entry that lists its
 * stops, and every stop with a time as an entry of its own.
 *
 * class-calendar-service.php writes the same entries into the calendar that
 * updates itself.
 */
export function buildCalendarFile({ itinerary, now = new Date(), pageUrl, tour }) {
  const url = new URL(pageUrl);
  const stamp = writeTime(now);
  const isZoned = hasTimeZone(tour);
  // Without the time zone of the tour, 09:00 is 09:00 wherever the phone is.
  const writeStopTime = (date, minutes) => (isZoned
    ? writeTime(toMoment(date, minutes, tour.timezone))
    : writeTime(toMilliseconds(date, minutes)).replace('Z', ''));
  // The same names in every download, so that a later one replaces the entries.
  const uid = (name) => `${name}-tour-${tour.id}@${url.hostname}`;
  const linkTo = (stop) => {
    const link = new URL(url);
    link.searchParams.set('stop', stop.id);
    return link.href;
  };
  const describe = (...parts) => escapeText(parts.filter(Boolean).join('\n\n'));
  const addEvent = (properties) => ['BEGIN:VEVENT', ...properties.filter(Boolean), `DTSTAMP:${stamp}`, 'END:VEVENT'];

  const events = itinerary.flatMap((day, index) => {
    const date = day.actual_date || '';
    if (!ISO_DATE.test(date)) return [];
    const stops = day.stops || [];
    const number = sprintf(__('Day %s'), day.day_number || index + 1);
    const title = day.title && day.title !== number ? `${number}: ${day.title}` : number;
    const overview = stops.map((stop) => {
      const time = formatStopTime(stop.start_time, stop.end_time, stop.time_string);
      return `${time ? `${time}  ` : ''}${stop.title}`;
    }).join('\n');

    return [
      ...addEvent([
        `UID:${uid(`day-${day.id}`)}`,
        `DTSTART;VALUE=DATE:${shiftDate(date, 0)}`,
        `DTEND;VALUE=DATE:${shiftDate(date, 1)}`,
        `SUMMARY:${escapeText(`${tour.name}, ${title}`)}`,
        `DESCRIPTION:${describe(overview, sprintf(__('In the tour: %s'), url.href))}`,
        `URL:${url.href}`,
        // It must not mark the whole day as busy.
        'TRANSP:TRANSPARENT',
      ]),
      ...stops.flatMap((stop) => {
        const start = parseTimeToMinutes(stop.start_time);
        if (start === null) return [];
        const end = parseTimeToMinutes(stop.end_time);
        const place = getPlace(stop);
        const localTime = isZoned && sprintf(__('Local time: %s'), formatStopTime(stop.start_time, stop.end_time, stop.time_string));
        return addEvent([
          `UID:${uid(`stop-${stop.id}`)}`,
          `DTSTART:${writeStopTime(date, start)}`,
          end !== null && end !== start && `DTEND:${writeStopTime(date, end < start ? end + MINUTES_IN_A_DAY : end)}`,
          `SUMMARY:${escapeText(stop.title)}`,
          place && `LOCATION:${escapeText(place)}`,
          `DESCRIPTION:${describe(localTime, describeStop(stop), sprintf(__('In the tour: %s'), linkTo(stop)))}`,
          `URL:${linkTo(stop)}`,
        ]);
      }),
    ];
  });

  return [
    'BEGIN:VCALENDAR',
    'VERSION:2.0',
    'PRODID:-//Community Tours//Itinerary//EN',
    'CALSCALE:GREGORIAN',
    `X-WR-CALNAME:${escapeText(tour.name)}`,
    ...events,
    'END:VCALENDAR',
    '',
  ].map(foldLine).join('\r\n');
}

const escapeXml = (text) => String(text)
  // Characters that XML does not allow at all, even escaped.
  // eslint-disable-next-line no-control-regex
  .replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/g, '')
  .replace(/[&<>"]/g, (character) => `&#${character.charCodeAt(0)};`);

const isPlace = (coords) => (
  Array.isArray(coords) && coords.slice(0, 2).every((number) => Number.isFinite(Number(number)))
  && !(Number(coords[0]) === 0 && Number(coords[1]) === 0)
);

/** The stops as places, and the lines between them where the organiser's route has any, for map and hiking apps. */
export function buildGpxFile({ now = new Date(), stops, tour }) {
  const places = stops.filter((stop) => isPlace(stop.coords)).map((stop) => {
    const text = [getPlace(stop), describeStop(stop)].filter(Boolean).join('\n');
    return [
      `  <wpt lat="${Number(stop.coords[0])}" lon="${Number(stop.coords[1])}">`,
      `    <name>${escapeXml([stop.marker_label, stop.title].filter(Boolean).join(' '))}</name>`,
      ...(text ? [`    <desc>${escapeXml(text)}</desc>`] : []),
      '  </wpt>',
    ].join('\n');
  });

  const lines = Object.values(tour.parsed_route_legs || {}).flatMap(getLegLines).filter((line) => line.length > 1);
  const track = lines.length === 0 ? [] : [
    '  <trk>',
    `    <name>${escapeXml(tour.name)}</name>`,
    ...lines.map((line) => `    <trkseg>${line.map(([lng, lat]) => `<trkpt lat="${lat}" lon="${lng}"/>`).join('')}</trkseg>`),
    '  </trk>',
  ];

  return [
    '<?xml version="1.0" encoding="UTF-8"?>',
    '<gpx version="1.1" creator="Community Tours" xmlns="http://www.topografix.com/GPX/1/1">',
    `  <metadata><name>${escapeXml(tour.name)}</name><time>${now.toISOString()}</time></metadata>`,
    ...places,
    ...track,
    '</gpx>',
    '',
  ].join('\n');
}
