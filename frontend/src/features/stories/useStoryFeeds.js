import { useEffect, useMemo } from 'react';

import { isReply } from '../../store/storyThreads';
import { useTourStore } from '../../store/tourStore';
import { findById } from '../../utils/idUtils';
import { toLightboxData } from './storyContent';

const EMPTY = [];

/** All stories of one stop, newest first, a page at a time. */
export function useStopStories(stopId) {
  const stories = useTourStore((state) => state.stories[stopId] || EMPTY);
  const status = useTourStore((state) => state.stopStories[stopId]);
  const loadStopStories = useTourStore((state) => state.loadStopStories);
  const hasStop = Number(stopId) > 0;

  useEffect(() => {
    if (hasStop) void loadStopStories(stopId);
  }, [hasStop, loadStopStories, stopId]);

  return {
    error: status?.error || '',
    hasMore: Boolean(status?.hasMore),
    isLoading: hasStop && (!status || status.loading),
    loadMore: () => loadStopStories(stopId, { more: status?.page > 0 }),
    replies: stories.filter(isReply),
    stories: stories.filter((story) => !isReply(story)),
  };
}

/** The feed of the whole tour, as far as it is loaded. */
export function useTourFeed() {
  const allTourStories = useTourStore((state) => state.allTourStories);
  const error = useTourStore((state) => state.storiesError);
  const hasMore = useTourStore((state) => state.hasMoreStories);
  const isLoading = useTourStore((state) => state.loadingStories || state.loadingMoreStories);
  const loadMoreStories = useTourStore((state) => state.loadMoreStories);
  const loadStories = useTourStore((state) => state.loadStories);
  const { replies, stories } = useMemo(() => ({
    replies: allTourStories.filter(isReply),
    stories: allTourStories.filter((story) => !isReply(story)),
  }), [allTourStories]);

  return {
    error,
    hasMore,
    isLoading,
    loadMore: hasMore ? loadMoreStories : loadStories,
    replies,
    stories,
  };
}

/** Opens the photo a link, a search result or "back to photo" asked for. */
export function useLinkedStoryPhoto(isActive, setLightboxData) {
  const target = useTourStore((state) => state.autoOpenLightbox);
  const setTarget = useTourStore((state) => state.setAutoOpenLightbox);
  const story = useTourStore((state) => findById(state.allTourStories, target?.storyId));

  useEffect(() => {
    if (!isActive || !target || target.isStopMedia || !story) return;
    setTarget(null);
    setLightboxData(toLightboxData(story, target.mediaIndex));
  }, [isActive, setLightboxData, setTarget, story, target]);
}
