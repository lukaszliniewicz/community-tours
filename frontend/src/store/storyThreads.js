/** Stories arrive as whole conversations: a story followed by its replies. */
export const STORIES_PER_PAGE = 50;

const toId = (value) => Number.parseInt(value, 10) || 0;

export const isReply = (story) => toId(story?.parent_id) > 0;

const getThreadId = (story) => (isReply(story) ? toId(story.parent_id) : toId(story.id));

const newestFirst = (first, second) => (
  String(second.created_at || '').localeCompare(String(first.created_at || ''))
  || toId(second.id) - toId(first.id)
);

export const countThreads = (stories) => stories.filter((story) => !isReply(story)).length;

/** The page after the ones that are loaded, also when stories were deleted since. */
export const getNextPage = (loadedPages, threadCount) => (
  Math.min(loadedPages, Math.floor(threadCount / STORIES_PER_PAGE)) + 1
);

/** Put the given conversations in place of the copies that are loaded. */
export const replaceThreads = (stories, threads) => {
  const replaced = new Set(threads.map(getThreadId));
  return [
    ...stories.filter((story) => !replaced.has(getThreadId(story))),
    ...threads,
  ].sort(newestFirst);
};

/**
 * Bring the loaded feed up to date with a fresh first page. Conversations that
 * belong on that page but are not on it any more are gone; older ones stay.
 */
export const refreshFirstPage = (stories, firstPage, hasMore) => {
  const roots = firstPage.filter((story) => !isReply(story)).sort(newestFirst);
  const oldest = roots[roots.length - 1];
  if (!hasMore || !oldest) return firstPage.slice().sort(newestFirst);

  const older = new Set(
    stories
      .filter((story) => !isReply(story) && newestFirst(oldest, story) < 0)
      .map((story) => toId(story.id)),
  );
  return replaceThreads(stories.filter((story) => older.has(getThreadId(story))), firstPage);
};

/** A reply is listed with its story, wherever the reply itself was stored. */
export const groupByStop = (stories) => {
  const stopByThread = new Map(
    stories.filter((story) => !isReply(story)).map((story) => [toId(story.id), toId(story.stop_id)]),
  );
  const grouped = {};
  stories.forEach((story) => {
    const stopId = stopByThread.get(getThreadId(story)) ?? toId(story.stop_id);
    if (stopId > 0) (grouped[stopId] ??= []).push(story);
  });
  return grouped;
};
