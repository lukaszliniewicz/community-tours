import { formatDate } from '../../utils/dayDate.js';
import { __, sprintf } from '../../i18n';

export const MAX_LENGTH = 500;
const HIDDEN_KEY = 'ct_hidden_announcements';
const MAX_HIDDEN = 50;

/** Whether it still belongs at the top: until its time is over, or until somebody deletes it. */
export const isPinned = ({ pinned_until: until }, now = Date.now()) => !until || new Date(until).getTime() > now;

/** The end of a day on this device, which is where the organiser reads "tonight". */
const endOfDay = (now, daysLater) => new Date(now.getFullYear(), now.getMonth(), now.getDate() + daysLater, 23, 59, 59);

export const getPinChoices = (now = new Date()) => {
  const day = (daysLater) => formatDate(endOfDay(now, daysLater));
  return [
    { id: 'tonight', label: __('Tonight'), until: endOfDay(now, 0) },
    { id: 'tomorrow', label: sprintf(__('Tomorrow night, %s'), day(1)), until: endOfDay(now, 1) },
    { id: 'week', label: sprintf(__('The end of %s'), day(7)), until: endOfDay(now, 7) },
    { id: 'deleted', label: __('I delete it'), until: null },
  ];
};

/** Cuts a text into plain parts and web addresses. A full stop after an address is not part of it. */
export const splitLinks = (text) => String(text || '')
  .split(/(https?:\/\/[^\s<>"]*[^\s<>".,;:!?'’)\]])/)
  .map((part, index) => ({ text: part, isLink: index % 2 === 1 }))
  .filter((part) => part.text);

/** The announcements somebody has closed on this device. They stay in the list of the tour. */
export const readHidden = () => {
  try {
    const ids = JSON.parse(localStorage.getItem(HIDDEN_KEY));
    return Array.isArray(ids) ? ids : [];
  } catch {
    return [];
  }
};

export const hide = (id) => {
  const ids = [...readHidden().filter((hidden) => hidden !== id), id].slice(-MAX_HIDDEN);
  try {
    localStorage.setItem(HIDDEN_KEY, JSON.stringify(ids));
  } catch {
    // It then comes back with the next visit.
  }
  return ids;
};
