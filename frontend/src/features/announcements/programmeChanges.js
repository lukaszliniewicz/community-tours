import { readWrittenDate } from '../../utils/copyTour.js';
import { formatDate, formatDayDate } from '../../utils/dayDate.js';
import { formatStopTime, getStopAddress, getStopLocationDetail } from '../../utils/tourUtils.js';
import { MAX_LENGTH } from './announcements.js';
import { __, _n, sprintf } from '../../i18n.js';

const MAX_PART_LENGTH = 80;
const MAX_PLACE_LENGTH = 200;
const MAX_OLD_PLACE_LENGTH = 60;
const clean = (text) => String(text || '').replace(/\s+/g, ' ').trim();
const shorten = (text, length = MAX_PART_LENGTH) => (text.length > length ? `${text.slice(0, length - 1).trimEnd()}…` : text);
const join = (...parts) => parts.filter(Boolean).join(', ');

const readClock = (value) => clean(value).replace(/^(\d):/, '0$1:').replace(/^(\d\d:\d\d):\d\d$/, '$1');
// Exactly "14:00" or "14:00 - 15:00". Anything else, such as "2:00 - 3:30 pm", is quoted as it was written.
const CLOCK_WORDS = /^(\d\d:\d\d)(?: ?[-–—] ?(\d\d:\d\d))?$/;
/** The figures of a time, so that "9:00 - 10:00" and the two fields 09:00 and 10:00 are the same. */
const getFigures = (text) => (text.toLowerCase().match(/\d+|(?<![a-z])[ap]\.?m\b/g) || []).map((part) => part.replace(/^0(?=\d)|\./g, '')).join(' ');

const MERIDIEM = /\d ?[ap]\.?m\b/i;
/** Whether "2:00 - 3:30 pm" has only been moved into the two fields, 14:00 and 15:30. */
const isSameOnDial = (was, is) => {
  const read = ({ written }) => [...written.matchAll(/(\d{1,2})(?:[:.](\d\d))?/g)].map(([, hours, minutes = 0]) => `${hours % 12}:${Number(minutes)}`).join();
  return Boolean(was.start) !== Boolean(is.start) && [was, is].some(({ written }) => MERIDIEM.test(written)) && read(was) === read(is);
};

const readTime = (stop) => {
  let [start, end, words] = [readClock(stop.start_time), readClock(stop.end_time), clean(stop.time_string)];
  const written = clean(formatStopTime(start, end, words));
  const [, first, last = ''] = CLOCK_WORDS.exec(words) || [];
  if (first && !start && !end) [start, end, words] = [first, last, ''];
  else if (first && first === start && last === end) words = '';
  // The itinerary shows an end on its own just like a start.
  if (!start) [start, end] = [end, ''];
  if (end === start) end = '';
  const span = end ? sprintf(__('%1$s to %2$s'), start, end) : start;
  return { start, end, words, written, figures: getFigures(written), text: shorten(words ? written : span) };
};

/** Only the part that moved: people read this on the way to the coach. */
const describeTime = (was, is) => {
  if (!was.text || was.text === is.text) return '';
  if (((was.start || is.start) && was.figures === is.figures) || isSameOnDial(was, is)) return '';
  if (was.start && is.start && getFigures(was.words) === getFigures(is.words)) {
    if (was.start === is.start) return was.end && is.end ? sprintf(__('until %1$s, not %2$s'), is.end, was.end) : '';
    if (was.end === is.end) return sprintf(__('%1$s, not %2$s'), is.start, was.start);
  }
  return sprintf(__('%1$s, not %2$s'), is.text || __('time still open'), was.text);
};

const readPlace = (stop) => ({ address: clean(getStopAddress(stop)), detail: clean(getStopLocationDetail(stop)) });

/** The words of a place without accents and punctuation, so that "Risshō" is "Rissho". "2-11-1" stays one word. */
const getWords = (text) => text.normalize('NFKD').replace(/[\u0300-\u036f]/g, '').replace(/[‐-―−]/g, '-').toLowerCase()
  .match(/[\p{L}\p{M}\p{N}]+(?:[-/][\p{L}\p{M}\p{N}]+)*/gu) || [];
const hasSameWords = (text, other) => getWords(text).join(' ') === getWords(other).join(' ');

const BEFORE_STREET = /\s[-–—]\s/;
const POSTCODE = /^(?:\d{4,}|\d+-\d{3,})$/;
const isSamePart = (words, others) => {
  const sort = (list) => [...list].sort().join(' ');
  const isNoPostcode = (word) => !POSTCODE.test(word);
  const [figures, otherFigures] = [words, others].map((list) => list.filter((word) => /\d/.test(word) && isNoPostcode(word)).join(' '));
  // "Terminal 1 Gate 2" and "Terminal 2 Gate 1" have the same words.
  if (figures !== otherFigures) return false;
  return sort(words) === sort(others) || sort(words.filter(isNoPostcode)) === sort(others) || sort(words) === sort(others.filter(isNoPostcode));
};
/** "Mainz" and "Hafenstraße 5, 20359 Hamburg" are the same place, told more precisely. "Hotel Norge" and "Hotel Norge Annex" are two. */
const isSameAddress = (was, is) => {
  const [old, current] = [was, is].map((text) => text.split(BEFORE_STREET).join(',').split(/[,;()]/).map(getWords).filter((words) => words.length));
  const isWithin = (parts, others) => parts.every((part) => others.some((other) => isSamePart(part, other)));
  return hasSameWords(was, is) || isWithin(old, current) || isWithin(current, old);
};

/** People only have to recognise the old place: by its name, or without the town that both places share. */
const nameOldPlace = (was, is) => {
  const [oldName, newName] = [was, is].map((text) => text.split(BEFORE_STREET)[0]);
  if (oldName !== was && !hasSameWords(oldName, newName)) return oldName;
  const [parts, others] = [was, is].map((text) => text.split(/, */));
  // Of "5, rue de Rivoli, Paris" the number alone would say nothing.
  while (parts.length > 1 && others.length > 1 && hasSameWords(parts.at(-1), others.at(-1)) && /\p{L}{3}/u.test(parts.slice(0, -1).join())) {
    parts.pop();
    others.pop();
  }
  return parts.join(', ');
};

const describePlace = (was, is) => {
  const tell = ({ address, detail }) => (address && detail ? `${address} (${detail})` : address || detail);
  if ([was, is].some((place) => !getWords(tell(place)).length)) return '';
  // The address may be only a town, with the place itself in "Where exactly".
  if (!hasSameWords(was.address, is.address)) {
    if (isSameAddress(tell(was), tell(is))) return '';
    const isDetailKnown = was.detail && (!was.address || isSameAddress(was.address, is.address));
    const old = isDetailKnown ? was.detail : nameOldPlace(was.address, is.address || is.detail);
    // The new place is told in full, because people look it up on a map.
    return sprintf(__('%1$s instead of %2$s'), shorten(tell(is), MAX_PLACE_LENGTH), shorten(old, MAX_OLD_PLACE_LENGTH));
  }
  // "The entrance" and "the back entrance" are two places, so here every word counts.
  if (!was.detail || !is.detail || hasSameWords(was.detail, is.detail)) return '';
  return sprintf(__('%1$s instead of %2$s'), shorten(is.detail, MAX_PLACE_LENGTH), shorten(was.detail, MAX_OLD_PLACE_LENGTH));
};

/** Every stop by its name and day, because people may stay for other nights in the same hotel. */
const listStops = (stops) => {
  const [first, ...others] = stops;
  if (!others.length) return join(first.name, first.day.label, first.time.text);
  const days = new Map(stops.map(({ name }) => [name, new Set()]));
  stops.forEach(({ name, day }) => days.get(name).add(day.label));
  const list = [...days].map(([name, labels]) => join(name, ...labels)).join('; ');
  return list.length <= MAX_PLACE_LENGTH ? list : sprintf(
    _n('%1$s, and %2$d more stop (see the itinerary)', '%1$s, and %2$d more stops (see the itinerary)', others.length),
    join(first.name, first.day.label),
    others.length,
  );
};

const NAMES_A_DAY = /^(?=.*\b\d{1,2}(?:st|nd|rd|th)?\b).*\b(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)\b/i;
/** The date in words such as "Wed, 6th May", which are read in the year of the tour. */
const readLabel = (label, year) => {
  const text = label.replace(/(\d)(?:st|nd|rd|th)\b/gi, '$1');
  return readWrittenDate(text) || (year && NAMES_A_DAY.test(label) ? readWrittenDate(`${text} ${year}`) : '');
};

const readProgramme = (days, year) => {
  const programme = { days: new Map(), stops: new Map() };
  days.forEach((item, index) => {
    const [number, label, field] = [sprintf(__('Day %s'), index + 1), clean(formatDayDate(item)), readWrittenDate(item.actual_date || '')];
    // Travellers read the words, and the date only where there are none.
    const written = field && !clean(item.date_string) ? field : readLabel(label, year);
    const kind = ((written || field) && 'date') || (label && 'label') || 'number';
    const day = {
      id: item.id,
      name: shorten(clean(item.title)) || (kind === 'number' ? '' : number),
      kind,
      field,
      written,
      // Words without a year may belong to the next one.
      surely: field || readWrittenDate(label),
      label: shorten(label) || number,
    };
    programme.days.set(item.id, day);
    (item.stops || []).forEach((stop) => programme.stops.set(stop.id, { day, name: shorten(clean(stop.title) || __('A stop')), time: readTime(stop), place: readPlace(stop) }));
  });
  return programme;
};

/** The two days in words, or null if they are the same for a traveller. */
const compareDays = (was, is) => {
  if (was.kind !== 'date' || is.kind !== 'date') return was.label === is.label ? null : [was.label, is.label];
  const moved = [[was.written, is.written], [was.field, is.field], [was.written || was.field, is.written || is.field]]
    .find(([before, after]) => before && after && before !== after);
  if (!moved) return null;
  const isOnlyTheYear = moved[0].slice(5) === moved[1].slice(5);
  return moved.map((date) => (isOnlyTheYear ? formatDate(date) : formatDayDate({ actual_date: date })));
};

/**
 * What somebody who knows the programme would now get wrong: another time, day or place, or a stop that
 * is no longer there. A first time, a new stop and everything that is over are left out.
 *
 * @param {object[]} before The days as people know them.
 * @param {object[]} after The days as they are now.
 * @param {{ today: string, year?: string }} now The date where the tour is, and the year of the tour.
 * @returns {string[]} One sentence for each change.
 */
export function getProgrammeChanges(before, after, { today, year }) {
  const tourYear = /^\d{4}$/.test(year) ? String(year) : '';
  const old = readProgramme(before, tourYear);
  const current = readProgramme(after, tourYear);
  // A day without a date is over when the last day is, or else when the year is.
  const lastDate = [...current.days.values()].at(-1)?.surely || (tourYear ? `${tourYear}-12-31` : today);
  const isOver = (was, is = was) => [was, is].every((day) => (day.surely || lastDate) < today);

  const days = [...old.days].flatMap(([id, was]) => {
    const is = current.days.get(id);
    // A day that gets its first date has not moved.
    const moved = is && is.kind === was.kind && !isOver(was, is) && compareDays(was, is);
    return moved && is.name ? [sprintf(__('%1$s: %2$s, not %3$s.'), is.name, moved[1], moved[0])] : [];
  });

  // A stop that was deleted and made again is still the same one for a traveller.
  const added = [...current.stops].filter(([id]) => !old.stops.has(id)).map(([, stop]) => stop);
  const madeAgain = new Map();
  const findAgain = (isMatch) => old.stops.forEach((was, id) => {
    if (current.stops.has(id) || madeAgain.has(id)) return;
    const index = added.findIndex((is) => is.name.toLowerCase() === was.name.toLowerCase() && isMatch(was, is));
    if (index >= 0) madeAgain.set(id, added.splice(index, 1)[0]);
  });
  findAgain((was, is) => was.day.id === is.day.id);
  findAgain(() => true);
  // Stops where only the place is another one, by that place: a hotel for five nights is told once.
  const elsewhere = new Map();
  const stops = [...old.stops].flatMap(([id, was]) => {
    const is = current.stops.get(id) || madeAgain.get(id);
    if (isOver(was.day, is?.day)) return [];
    if (!is) return was.time.text ? [sprintf(__('%s: cancelled.'), join(was.name, was.day.label, was.time.text))] : [];
    const place = describePlace(was.place, is.place);
    const moved = was.day.id === is.day.id ? null : compareDays(was.day, is.day);
    const time = describeTime(was.time, is.time);
    const isElsewhere = place ? ` ${sprintf(__('New place: %s.'), place)}` : '';
    if (moved) return [sprintf(__('%1$s: %2$s instead of %3$s.'), is.name, join(moved[1], is.time.text), join(moved[0], was.time.text)) + isElsewhere];
    if (time) return [sprintf(__('%1$s: %2$s.'), join(is.name, is.day.label), time) + isElsewhere];
    if (!place) return [];
    const together = elsewhere.get(place) || [];
    together.push(is);
    elsewhere.set(place, together);
    return together.length === 1 ? [{ together, place }] : [];
  });
  return [...days, ...stops]
    .map((change) => (typeof change === 'string' ? change : sprintf(__('%1$s. New place: %2$s.'), listStops(change.together), change.place)).replaceAll('….', '…'));
}

/** The changes as an announcement. Those that do not fit are counted. */
export function writeAnnouncement(changes) {
  if (changes.length < 2 && (changes[0] || '').length <= MAX_LENGTH) return changes[0] || '';
  const write = (count) => [
    __('The programme has changed:'),
    ...changes.slice(0, count).map((change) => `• ${change}`),
    ...(count < changes.length ? [sprintf(_n('And %d more. Please look at the itinerary.', 'And %d more. Please look at the itinerary.', changes.length - count), changes.length - count)] : []),
  ].join('\n');
  let count = changes.length;
  while (count > 0 && write(count).length > MAX_LENGTH) count -= 1;
  return count > 0 ? write(count) : __('The programme has changed. Please look at the itinerary.');
}
