import { __ } from '../../i18n';

/** The stories with a report about them or a reply, each with a word on which it is. */
export function getReportedStories({ replies, stories }) {
  const hasReport = (item) => item.reports?.length > 0;
  const answered = new Set(replies.filter(hasReport).map((reply) => Number(reply.parent_id)));
  return new Map(
    stories
      .filter((story) => hasReport(story) || answered.has(Number(story.id)))
      .map((story) => [Number(story.id), hasReport(story) ? __('Reported') : __('A reply was reported')]),
  );
}

export function filterAndSortTourStories({
  allStops = [],
  filterAuthor = 'all',
  filterDay = 'all',
  filterStop = 'all',
  itinerary = [],
  sortBy = 'date_desc',
  stories = [],
}) {
  let result = [...stories];

  if (filterDay !== 'all') {
    if (filterDay === 'custom') {
      result = result.filter((story) => !Number.parseInt(story.stop_id, 10));
    } else {
      const dayId = Number.parseInt(filterDay, 10);
      const day = itinerary.find((item) => Number(item.id) === dayId);
      if (day) {
        const dayStopIds = new Set(
          (day.stops || []).map((stop) => Number(stop.id)),
        );
        if (filterStop !== 'all') {
          const stopId = Number.parseInt(filterStop, 10);
          result = result.filter(
            (story) => Number.parseInt(story.stop_id, 10) === stopId,
          );
        } else {
          result = result.filter(
            (story) => dayStopIds.has(Number.parseInt(story.stop_id, 10)),
          );
        }
      }
    }
  } else if (filterStop !== 'all') {
    const stopId = Number.parseInt(filterStop, 10);
    result = result.filter(
      (story) => Number.parseInt(story.stop_id, 10) === stopId,
    );
  }

  if (filterAuthor !== 'all') {
    result = result.filter(
      (story) => story.author_name === filterAuthor,
    );
  }

  // Stops come in itinerary order; ids of days say nothing about their order.
  const stopPosition = new Map(
    allStops.map((stop, index) => [Number(stop.id), index]),
  );
  const getPosition = (story) => (
    stopPosition.get(Number.parseInt(story.stop_id, 10)) ?? allStops.length
  );
  result.sort((first, second) => {
    if (sortBy === 'tour_order') {
      const positionDelta = getPosition(first) - getPosition(second);
      if (positionDelta !== 0) return positionDelta;
    }

    const firstTime = new Date(first.created_at).getTime();
    const secondTime = new Date(second.created_at).getTime();
    return sortBy === 'date_asc'
      ? firstTime - secondTime
      : secondTime - firstTime;
  });

  return result;
}
