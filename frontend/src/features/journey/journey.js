import { formatDateRange } from '../../utils/dayDate';

/** The stories come in order, so each date is one run of them. */
export function groupByDate(stories) {
  const groups = [];
  stories.forEach((story) => {
    if (groups.at(-1)?.date !== story.date) groups.push({ date: story.date, items: [] });
    groups.at(-1).items.push(story);
  });
  return groups;
}

/** "14 Sept 2027" or "14–20 Sept 2027". */
export const describePeriod = (stories) => formatDateRange(stories[0]?.date, stories.at(-1)?.date);

/** The address of the page with somebody's own stories. */
export const getJourneyAddress = (homeUrl, tourId, key) => `${homeUrl}?ct_journey=${tourId}-${key}`;
