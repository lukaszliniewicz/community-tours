// MySQL may answer 0000-00-00 for no date.
const ISO_DATE = /^[1-9]\d{3}-\d{2}-\d{2}$/;
const DAY_MS = 24 * 60 * 60 * 1000;

const toDays = (isoDate) => Date.parse(`${isoDate}T00:00:00Z`) / DAY_MS;
const toIsoDate = (days) => new Date(days * DAY_MS).toISOString().slice(0, 10);
const shiftDate = (isoDate, days) => (ISO_DATE.test(isoDate || '') ? toIsoDate(toDays(isoDate) + days) : isoDate);

const MONTHS = ['jan(?:uary)?', 'feb(?:ruary)?', 'mar(?:ch)?', 'apr(?:il)?', 'may', 'june?', 'july?', 'aug(?:ust)?', 'sept?(?:ember)?', 'oct(?:ober)?', 'nov(?:ember)?', 'dec(?:ember)?'];
const MONTH_NAME = new RegExp(`\\b(?:${MONTHS.join('|')})\\b`, 'gi');

/**
 * A date somebody typed as words, such as "Tuesday, September 9, 2025": one year, one month and one day.
 * Anything else is only a name. The server reads them alike, in class-mcp-tour-copy.php.
 */
export const readWrittenDate = (text) => {
  if (ISO_DATE.test(text)) return text;
  let [, day, month, year] = /^(\d{1,2})\.\s?(\d{1,2})\.\s?([1-9]\d{3})$/.exec(text) || [];
  if (!year) {
    const [years, months, days] = [/\b[1-9]\d{3}\b/g, MONTH_NAME, /\b\d{1,2}(?=(?:st|nd|rd|th)?\b)/gi].map((pattern) => text.match(pattern) || []);
    if (years.length !== 1 || months.length !== 1 || days.length !== 1) return '';
    [year, day] = [years[0], days[0]];
    month = 1 + MONTHS.findIndex((name) => name.startsWith(months[0].slice(0, 3).toLowerCase()));
  }
  const isoDate = [year, month, day].map((part) => String(part).padStart(2, '0')).join('-');
  // "31 February" is no date, and becomes another one here.
  return Number.isNaN(toDays(isoDate)) || toIsoDate(toDays(isoDate)) !== isoDate ? '' : isoDate;
};

const readDate = (day) => (ISO_DATE.test(day.actual_date || '') ? day.actual_date : readWrittenDate(String(day.date_string || '').trim()));

const shiftStay = (stop, days) => {
  let custom = stop.custom_data;
  try {
    custom = typeof custom === 'string' ? JSON.parse(custom) : custom;
  } catch {
    return stop;
  }
  if (!custom?.accommodation_check_in && !custom?.accommodation_check_out) return stop;
  return {
    ...stop,
    custom_data: {
      ...custom,
      accommodation_check_in: shiftDate(custom.accommodation_check_in, days),
      accommodation_check_out: shiftDate(custom.accommodation_check_out, days),
    },
  };
};

/**
 * Turns the export of a tour into a new tour for another group: the same days
 * and stops from `firstDate` on, without the stories. No `firstDate` leaves the
 * dates alone. Days that never had a date get one only if no day had any.
 */
export function prepareTourCopy(exported, { firstDate = '', name }) {
  const copy = {
    ...exported,
    tour: { ...exported.tour, name, ...(firstDate ? { year: firstDate.slice(0, 4) } : {}) },
    media: [],
    stories: [],
    story_likes: [],
  };
  if (!firstDate) return copy;

  const dates = exported.days.map(readDate);
  const earliest = dates.filter(Boolean).sort()[0];
  const days = earliest ? toDays(firstDate) - toDays(earliest) : 0;
  copy.days = exported.days.map((day, index) => {
    const date = earliest ? dates[index] : firstDate;
    if (!date) return day;
    return {
      ...day,
      actual_date: shiftDate(date, earliest ? days : index),
      // The old date in words would hide the new one.
      date_string: readWrittenDate(String(day.date_string || '').trim()) ? '' : day.date_string,
    };
  });
  if (earliest) copy.stops = exported.stops.map((stop) => shiftStay(stop, days));
  return copy;
}
